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

namespace core_mocksearch\search;

/**
 * Component implementing search for testing purposes.
 *
 * @package   search_elastic
 * @category  test
 * @copyright David Monllao {@link http://www.davidmonllao.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class mock_boost_area extends \core_mocksearch\search\mock_search_area {
    /** @var float If set, waits when doing the indexing query (seconds) */
    protected $indexingdelay = 0;

    /**
     * Multiple context level so we can test get_areas_user_accesses.
     * @var int[]
     */
    protected static $levels = [CONTEXT_COURSE, CONTEXT_USER];

    /**
     * To make things easier, base class required config stuff.
     *
     * @return bool
     */
    public function is_enabled() {
        return true;
    }

    /**
     * Mock get_recordset_by_timestamp.
     *
     * @param int $modifiedfrom Timestamp to fetch records modified from.
     * @return \moodle_recordset
     */
    public function get_recordset_by_timestamp($modifiedfrom = 0) {
        global $DB;

        if ($this->indexingdelay) {
            \testable_core_search::fake_current_time(
                \core_search\manager::get_current_time() + $this->indexingdelay
            );
        }

        $sql = "SELECT * FROM {temp_mock_search_area} WHERE timemodified >= ? ORDER BY timemodified ASC";
        return $DB->get_recordset_sql($sql, [$modifiedfrom]);
    }


    /**
     * A helper function that will turn a record into 'data array', for use with document building.
     * @param \stdClass $record Mock record.
     * @return array
     */
    public function convert_record_to_doc_array($record) {
        // phpcs:ignore moodle.PHP.ForbiddenFunctions.Found
        $docdata = (array)unserialize($record->info);
        $docdata['areaid'] = $this->get_area_id();
        $docdata['itemid'] = $record->id;
        $docdata['modified'] = $record->timemodified;

        return $docdata;
    }

    /**
     * Mock get_document.
     *
     * @param \stdClass $record Mock record.
     * @param array $options Document options.
     * @return \core_search\document
     */
    public function get_document($record, $options = []) {
        global $USER;

        // phpcs:ignore moodle.PHP.ForbiddenFunctions.Found
        $info = unserialize($record->info);

        // Prepare associative array with data from DB.
        $doc = \core_search\document_factory::instance($record->id, $this->componentname, $this->areaname);
        $doc->set('title', $info->title);
        $doc->set('content', $info->content);
        $doc->set('description1', $info->description1);
        $doc->set('description2', $info->description2);
        $doc->set('contextid', $info->contextid);
        $doc->set('courseid', $info->courseid);
        $doc->set('userid', $info->userid);
        $doc->set('owneruserid', $info->owneruserid);
        $doc->set('modified', $record->timemodified);

        return $doc;
    }

    /**
     * Mock attach_files.
     *
     * @param \core_search\document $document Document to attach files to.
     */
    public function attach_files($document) {
        global $DB;

        if (!$record = $DB->get_record('temp_mock_search_area', ['id' => $document->get('itemid')])) {
            return;
        }

        // phpcs:ignore moodle.PHP.ForbiddenFunctions.Found
        $info = unserialize($record->info);
        foreach ($info->attachfileids as $fileid) {
            $document->add_stored_file($fileid);
        }
    }

    /**
     * Mock uses_file_indexing.
     */
    public function uses_file_indexing() {
        return true;
    }

    /**
     * Mock check_access.
     *
     * @param int $id Item id.
     * @return int Access constant.
     */
    public function check_access($id) {
        global $DB, $USER;

        if ($record = $DB->get_record('temp_mock_search_area', ['id' => $id])) {
            // phpcs:ignore moodle.PHP.ForbiddenFunctions.Found
            $info = unserialize($record->info);

            if (in_array($USER->id, $info->denyuserids)) {
                return \core_search\manager::ACCESS_DENIED;
            }
            return \core_search\manager::ACCESS_GRANTED;
        }
        return \core_search\manager::ACCESS_DELETED;
    }

    /**
     * Mock get_doc_url.
     *
     * @param \core_search\document $doc Document.
     * @return \moodle_url
     */
    public function get_doc_url(\core_search\document $doc) {
        return new \moodle_url('/index.php');
    }

    /**
     * Mock get_context_url.
     *
     * @param \core_search\document $doc Document.
     * @return \moodle_url
     */
    public function get_context_url(\core_search\document $doc) {
        return new \moodle_url('/index.php');
    }

    /**
     * Mock get_visible_name.
     *
     * @param bool $lazyload Whether to return a lazy-loaded string.
     * @return string
     */
    public function get_visible_name($lazyload = false) {
        return 'Mock search area';
    }

    /**
     * Sets a fake delay to simulate time taken doing the indexing query.
     *
     * @param float $seconds Delay in seconds for each time indexing query is called
     */
    public function set_indexing_delay($seconds) {
        $this->indexingdelay = $seconds;
    }
}
