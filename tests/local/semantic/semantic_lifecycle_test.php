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

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/search/tests/fixtures/testable_core_search.php');
require_once($CFG->dirroot . '/search/engine/elastic/tests/fixtures/testable_engine.php');
require_once($CFG->dirroot . '/course/lib.php');

use search_elastic\esrequest;
use search_elastic\testable_engine;
use testable_core_search;

/**
 * Lifecycle of a course module across the keyword and the semantic index, against a real OpenSearch domain.
 *
 * Skipped when the domain, the AWS signing settings or the Bedrock settings are not available.
 *
 * @package     search_elastic
 * @copyright   2026 Catalyst IT
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers      \search_elastic\engine
 * @covers      \search_elastic\local\semantic\indexer
 */
final class semantic_lifecycle_test extends \advanced_testcase {
    /** @var testable_engine */
    private ?testable_engine $engine = null;

    /** @var testable_core_search */
    private $search;

    /** @var int */
    private int $luceneversion;

    public function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();

        $settings = [
            'hostname' => $this->get_test_setting('HOSTNAME'),
            'port' => $this->get_test_setting('PORT'),
            'index' => $this->get_test_setting('INDEX'),
        ];
        if (!$settings['hostname'] || !$settings['port'] || !$settings['index']) {
            $this->markTestSkipped('Elastic extension test server not set.');
        }
        foreach ($settings as $name => $value) {
            set_config($name, $value, 'search_elastic');
        }
        $signing = [
            'signingkeyid' => $this->get_test_setting('SIGNING_KEYID'),
            'signingsecretkey' => $this->get_test_setting('SIGNING_SECRET'),
            'region' => $this->get_test_setting('REGION'),
        ];
        if (!in_array(false, $signing, true) && !in_array('', $signing, true)) {
            set_config('signing', 1, 'search_elastic');
            foreach ($signing as $name => $value) {
                set_config($name, $value, 'search_elastic');
            }
        }
        set_config('enableglobalsearch', true);
        set_config('enablechunking', 0, 'search_elastic');
        set_config('semanticsearchenabled', 1, 'search_elastic');
        set_config('semanticscopemode', course_scope::MODE_NONE, 'search_elastic');

        // Phpunit does not see forced_plugin_settings, so the Bedrock settings come the same way as the domain ones.
        set_config('bedrockmodelid', 'amazon.titan-embed-text-v2:0', 'search_elastic');
        set_config('bedrockdimension', 1024, 'search_elastic');
        set_config('bedrockrolearn', $this->get_test_setting('BEDROCK_ROLEARN') ?: '', 'search_elastic');
        set_config('bedrockregion', $this->get_test_setting('BEDROCK_REGION') ?: '', 'search_elastic');
        if (!get_config('search_elastic', 'bedrockrolearn') || !get_config('search_elastic', 'bedrockregion')) {
            $this->markTestSkipped('Bedrock settings are not configured.');
        }

        try {
            $this->engine = new testable_engine();
            $this->luceneversion = $this->engine->get_es_lucene_version();
            $steps = provisioner::from_config()->setup();
        } catch (\Throwable $e) {
            $this->engine = null;
            $this->markTestSkipped('Real OpenSearch connection is not available: ' . $e->getMessage());
        }
        foreach ($steps as $name => $step) {
            if ($step['state'] !== provisioner::STATE_OK) {
                $this->engine = null;
                $this->markTestSkipped("Semantic setup step '{$name}' is not ok: " . $step['detail']);
            }
        }

        $this->search = testable_core_search::instance($this->engine);
        $this->setAdminUser();
        $this->engine->delete();
        sleep(1);
    }

    public function tearDown(): void {
        // Only clean up when setUp got as far as connecting.
        if ($this->engine) {
            $this->engine->delete();
            sleep(1);
        }
        parent::tearDown();
    }

    /**
     * Test setting from an environment variable or a TEST_SEARCH_ELASTIC_* constant.
     *
     * @param string $name Suffix of the setting.
     * @return string|false
     */
    private function get_test_setting(string $name) {
        $full = 'TEST_SEARCH_ELASTIC_' . $name;
        $value = getenv($full);
        if (!$value && defined($full)) {
            $value = constant($full);
        }
        return $value;
    }

    /**
     * A module is indexed into both indexes, found by both searches, and removed from both once it is deleted.
     */
    public function test_module_lifecycle(): void {
        global $DB;

        $course = $this->getDataGenerator()->create_course();
        $page = $this->getDataGenerator()->create_module('page', [
            'course' => $course->id,
            'name' => 'Tropical fruit guide',
            'content' => '<p>The pineapple is a sweet tropical fruit that grows in warm climates.</p>',
        ]);
        $cm = get_coursemodule_from_instance('page', $page->id);
        $docid = 'mod_page-activity-' . $page->id;

        // Index it the way the global search cron does.
        $area = \core_search\manager::get_search_area('mod_page-activity');
        $recordset = $area->get_document_recordset(0, \context_module::instance($cm->id));
        $options = ['indexfiles' => false, 'lastindexedtime' => 0];
        $iterator = new \core\dml\recordset_walk($recordset, [$area, 'get_document'], $options);
        $this->engine->add_documents($iterator, $area, $options);
        $recordset->close();

        // The semantic sync task writes the semantic index, from the areas selected for it.
        set_config('semanticcustomareas', 1, 'search_elastic');
        area_scope::set_enabled('mod_page-activity', true);
        $indexer = $this->engine->get_semantic_indexer();
        (new sync(new esrequest(), $this->engine->get_url(), get_config('search_elastic', 'index'), $indexer,
            fn(array $doc) => $this->engine->get_semantic_documents($doc)))->run(time() + 120);
        sleep(2);

        // Both indexes hold the document.
        $keywordindex = get_config('search_elastic', 'index');
        $semanticindex = schema::get_index_name($keywordindex);
        $this->assertSame(1, $this->count_documents($keywordindex, $docid));
        $this->assertSame(1, $this->count_documents($semanticindex, $docid));

        // Both searches find it.
        $keyword = $this->search->search($this->query('pineapple', $course->id));
        $this->assertSame([(int) $cm->id], $this->get_cmids($keyword));
        $semantic = $this->search->search(
            $this->query('a sweet tropical fruit', $course->id, true)
        );
        $this->assertContains((int) $cm->id, $this->get_cmids($semantic));

        // A hybrid ranking finds it too, including a keyword that the meaning alone would not single out.
        foreach ([30, 70, 100] as $percent) {
            set_config('semanticvskeyword', $percent, 'search_elastic');
            $hybrid = $this->search->search($this->query('pineapple', $course->id, true));
            $this->assertContains((int) $cm->id, $this->get_cmids($hybrid), "Found at {$percent}% keyword");
        }
        set_config('semanticvskeyword', 0, 'search_elastic');

        // Delete the module the way the course_delete_modules task does.
        course_delete_module($cm->id);
        $this->assertFalse($DB->record_exists('course_modules', ['id' => $cm->id]));

        // Deleting the module context removes the document from both indexes.
        sleep(2);

        $this->assertSame(0, $this->count_documents($keywordindex, $docid));
        $this->assertSame(0, $this->count_documents($semanticindex, $docid));
        $this->assertSame([], $this->search->search($this->query('pineapple', $course->id)));
        $semantic = $this->search->search($this->query('a sweet tropical fruit', $course->id, true));
        $this->assertSame([], $this->get_cmids($semantic));
    }

    /**
     * Semantic search only finds content of the areas selected for it, and drops an area once it is deselected.
     */
    public function test_custom_areas_control_semantic_results(): void {
        $course = $this->getDataGenerator()->create_course();
        $page = $this->getDataGenerator()->create_module('page', [
            'course' => $course->id,
            'name' => 'Tropical fruit guide',
            'content' => '<p>The pineapple is a sweet tropical fruit that grows in warm climates.</p>',
        ]);
        $cm = get_coursemodule_from_instance('page', $page->id);
        $area = \core_search\manager::get_search_area('mod_page-activity');
        $recordset = $area->get_document_recordset(0, \context_module::instance($cm->id));
        $options = ['indexfiles' => false, 'lastindexedtime' => 0];
        $this->engine->add_documents(new \core\dml\recordset_walk($recordset, [$area, 'get_document'], $options), $area, $options);
        $recordset->close();

        $sync = fn() => (new sync(new esrequest(), $this->engine->get_url(), get_config('search_elastic', 'index'),
            $this->engine->get_semantic_indexer(), fn(array $doc) => $this->engine->get_semantic_documents($doc)))
            ->run(time() + 120);
        $semanticfind = fn() => $this->get_cmids(
            $this->search->search($this->query('a sweet tropical fruit', $course->id, true))
        );
        set_config('semanticcustomareas', 1, 'search_elastic');

        // No area selected: nothing is indexed semantically, but keyword search still works.
        $sync();
        sleep(2);
        $this->assertSame([], $semanticfind());
        $this->assertSame([(int) $cm->id], $this->get_cmids($this->search->search($this->query('pineapple', $course->id))));

        // Another area selected: still not found.
        area_scope::set_enabled('mod_forum-post', true);
        $sync();
        sleep(2);
        $this->assertSame([], $semanticfind());

        // The page area selected: found.
        area_scope::set_enabled('mod_page-activity', true);
        $sync();
        sleep(2);
        $this->assertContains((int) $cm->id, $semanticfind());

        // Deselected: removed again.
        area_scope::set_enabled('mod_page-activity', false);
        $sync();
        sleep(2);
        $this->assertSame([], $semanticfind());
    }

    /**
     * Search form data.
     *
     * @param string $q
     * @param int $courseid
     * @param bool $semantic
     * @return \stdClass
     */
    private function query(string $q, int $courseid, bool $semantic = false): \stdClass {
        return (object) [
            'q' => $q,
            'timestart' => 0,
            'timeend' => 0,
            'courseids' => [$courseid],
            'semantic' => $semantic,
        ];
    }

    /**
     * Count the documents with an id (or chunks of it) in an index.
     *
     * @param string $index
     * @param string $docid
     * @return int
     */
    private function count_documents(string $index, string $docid): int {
        $query = ['query' => ['bool' => ['should' => [
            ['term' => ['id' => $docid]],
            ['term' => ['original_id' => $docid]],
        ]]]];
        $response = (new esrequest())->post($this->engine->get_url() . '/' . $index . '/_count', json_encode($query));
        return (int) (json_decode($response->getBody())->count ?? -1);
    }

    /**
     * Course module ids of search results.
     *
     * @param \core_search\document[] $results
     * @return int[]
     */
    private function get_cmids(array $results): array {
        return array_values(array_map(
            fn($doc) => (int) \context::instance_by_id($doc->get('contextid'))->instanceid,
            $results
        ));
    }
}
