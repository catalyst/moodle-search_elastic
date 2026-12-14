<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace search_elastic\local\semantic;

use Closure;
use search_elastic\esrequest;

/**
 * Writes the semantic index. It is independent of the keyword index and of the search areas enabled globally.
 *
 * Each run:
 * - removes areas that are no longer wanted and courses that left the course scope;
 * - indexes the whole content of courses that came into scope since the last run;
 * - indexes every wanted area from the time it was last indexed up to.
 *
 * Writing is idempotent (documents are replaced by id), so anything that failed or was cut short is simply done again.
 *
 * @package     search_elastic
 * @copyright   2026 Catalyst IT
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class sync {
    /** @var int Largest number of areas or courses read from the index. */
    private const MAX_INDEXED = 10000;

    /** @var int More new courses than this are covered by indexing every area again from the start. */
    private const MAX_NEW_COURSES = 25;

    /** @var client */
    private client $http;

    /** @var string */
    private string $semanticindex;

    /**
     * Constructor.
     *
     * @param esrequest $client HTTP client for the OpenSearch domain.
     * @param string $baseurl Domain URL, without trailing slash.
     * @param string $keywordindex Keyword index name.
     * @param indexer $indexer
     * @param Closure $builddocs Turns the data of a document into the documents to write, one per chunk.
     */
    public function __construct(
        esrequest $client,
        string $baseurl,
        string $keywordindex,
        private indexer $indexer,
        private Closure $builddocs
    ) {
        $this->http = new client($client, $baseurl);
        $this->semanticindex = schema::get_index_name($keywordindex);
    }

    /**
     * Bring the semantic index up to date.
     *
     * @param int $stopat Unix time after which no new document is started. The next run carries on.
     * @return array ['removedareas' => string[], 'removedcourses' => int[], 'indexed' => int]
     */
    public function run(int $stopat): array {
        $state = sync_state::get();
        $areaids = area_scope::get_areaids();
        $courseids = course_scope::get_courseids();

        $removedareas = array_values(array_diff($this->get_indexed_values('areaid'), $areaids));
        foreach ($removedareas as $areaid) {
            $this->indexer->delete_by_area($areaid);
        }
        $removedcourses = array_values(array_diff(array_map('intval', $this->get_indexed_values('courseid')), $courseids));
        foreach ($removedcourses as $courseid) {
            $this->indexer->delete_by_course($courseid);
        }
        $state['areas'] = array_intersect_key($state['areas'], array_flip($areaids));

        // Courses that left the scope are forgotten so that they are covered again if they return.
        $newcourses = array_values(array_diff($courseids, $state['courses']));
        $state['courses'] = array_values(array_intersect($state['courses'], $courseids));
        if (count($newcourses) > self::MAX_NEW_COURSES) {
            // Cheaper to index every area again from the start than course by course.
            $state['areas'] = [];
            $state['courses'] = $courseids;
            $newcourses = [];
        }

        $indexed = 0;
        foreach ($newcourses as $courseid) {
            $context = \context_course::instance($courseid, IGNORE_MISSING);
            $complete = $context !== false;
            foreach ($context ? $areaids : [] as $areaid) {
                $result = $this->index_area($areaid, 0, $context, $stopat);
                $indexed += $result['count'];
                $complete = $complete && $result['complete'] && !$result['failed'];
            }
            if ($complete) {
                $state['courses'][] = $courseid;
            }
        }

        foreach ($areaids as $areaid) {
            if (time() >= $stopat) {
                break;
            }
            $from = (int) ($state['areas'][$areaid] ?? 0);
            // Leave a margin for records that were still being written when this run started.
            $started = time() - \core_search\manager::INDEXING_DELAY;
            $result = $this->index_area($areaid, $from, null, $stopat);
            $indexed += $result['count'];
            if (!$result['failed']) {
                $state['areas'][$areaid] = max($from, $result['complete'] ? $started : $result['last']);
            }
        }
        sync_state::save($state);

        return ['removedareas' => $removedareas, 'removedcourses' => $removedcourses, 'indexed' => $indexed];
    }

    /**
     * Write the documents of one area that were modified since a time.
     *
     * @param string $areaid
     * @param int $from Unix time.
     * @param \context|null $context Limit to this context and the ones below it.
     * @param int $stopat Unix time after which no new document is started.
     * @return array ['complete' => bool, 'failed' => bool, 'last' => time modified of the last document, 'count' => int]
     */
    private function index_area(string $areaid, int $from, ?\context $context, int $stopat): array {
        $result = ['complete' => true, 'failed' => false, 'last' => $from, 'count' => 0];
        $area = \core_search\manager::get_search_area($areaid);
        $recordset = $area ? $area->get_document_recordset($from, $context) : null;
        if (!$recordset) {
            return $result;
        }

        $failures = $this->indexer->get_failure_count();
        foreach ($recordset as $record) {
            if (time() >= $stopat) {
                $result['complete'] = false;
                break;
            }
            $document = $area->get_document($record, ['lastindexedtime' => $from]);
            if (!$document instanceof \core_search\document) {
                continue;
            }
            $this->indexer->add(($this->builddocs)($document->export_for_engine()));
            $result['last'] = (int) $document->get('modified');
            $result['count']++;
        }
        $recordset->close();
        $this->indexer->flush();
        $result['failed'] = $this->indexer->get_failure_count() > $failures;

        return $result;
    }

    /**
     * The values of a field that the semantic index holds documents for.
     *
     * @param string $field
     * @return array
     */
    private function get_indexed_values(string $field): array {
        [$code, $body] = $this->http->request('POST', "/{$this->semanticindex}/_search", [
            'size' => 0,
            'aggs' => ['values' => ['terms' => ['field' => $field, 'size' => self::MAX_INDEXED]]],
        ]);

        return $code === 200 ? array_column($body['aggregations']['values']['buckets'] ?? [], 'key') : [];
    }
}
