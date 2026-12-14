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
     * Persona: site admin. A page is searchable by keyword and by meaning, and disappears everywhere when deleted.
     *
     * Flow:
     * 1. A course has a page about pineapples (a sweet tropical fruit).
     * 2. The page is indexed into the keyword index and, through the semantic sync, into the semantic index.
     * 3. Both indexes hold the document; a keyword search, a semantic search and hybrid searches (30%, 70% and 100%
     *    keyword weight) all find the page.
     * 4. The page is deleted the way the course_delete_modules task does it.
     * 5. Both indexes no longer hold the document and neither search finds anything, because the module context was
     *    deleted and the search index is cleaned up with it.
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
     * Persona: site admin. Semantic search only covers the search areas selected for it.
     *
     * Flow:
     * 1. A page about pineapples is indexed into the keyword index; custom semantic areas are turned on.
     * 2. With no area selected, the sync run indexes nothing semantically: semantic search finds nothing, keyword
     *    search still finds the page.
     * 3. After selecting a different area (forum posts) and syncing, semantic search still finds nothing.
     * 4. After selecting the page area and syncing, semantic search finds the page.
     * 5. After deselecting the page area and syncing, the page is removed from the semantic index and is not found.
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
     * Persona: student (enrolled) and teacher. Hiding an activity removes it from the student's semantic results.
     *
     * Flow:
     * 1. A course has an enrolled student and an editing teacher, and a page about pineapples that is indexed into
     *    both indexes.
     * 2. The student searches by meaning and finds the page.
     * 3. The teacher hides the activity. The index is not changed; access is checked when results are returned.
     * 4. The teacher can still find the page, because teachers may view hidden activities.
     * 5. The student repeats the search and finds nothing, by semantic and by keyword search, because the student
     *    may no longer see the activity.
     */
    public function test_hidden_activity_not_found_by_student(): void {
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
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

        set_config('semanticcustomareas', 1, 'search_elastic');
        area_scope::set_enabled('mod_page-activity', true);
        (new sync(new esrequest(), $this->engine->get_url(), get_config('search_elastic', 'index'),
            $this->engine->get_semantic_indexer(), fn(array $doc) => $this->engine->get_semantic_documents($doc)))
            ->run(time() + 120);
        sleep(2);

        $semanticfind = fn() => $this->get_cmids(
            $this->search->search($this->query('a sweet tropical fruit', $course->id, true))
        );

        $this->setUser($student);
        $this->assertContains((int) $cm->id, $semanticfind());

        // The index is untouched by hiding; access is checked when results are returned.
        $this->setUser($teacher);
        set_coursemodule_visible($cm->id, 0);
        $this->assertContains((int) $cm->id, $semanticfind());

        $this->setUser($student);
        $this->assertSame([], $semanticfind());
        $this->assertSame([], $this->get_cmids($this->search->search($this->query('pineapple', $course->id))));
    }

    /**
     * Persona: student (enrolled) and teacher. Editing a page replaces what can be found with the new wording.
     *
     * Flow:
     * 1. A course has an enrolled student, a teacher and a page about pineapples, indexed into both indexes.
     * 2. The student finds the page by searching for the old wording.
     * 3. The teacher rewrites the page to be about the Treaty of Westphalia (a different subject).
     * 4. The page is indexed again (keyword re-index and the semantic sync run).
     * 5. The student finds the page by searching for the new wording, a keyword search for the old word finds
     *    nothing, and the semantic index no longer holds the old text for the document, because the re-index
     *    replaced the old document.
     */
    public function test_edited_content_is_reindexed(): void {
        global $DB;

        [$course, $student, $teacher] = $this->create_course_with_users();
        $page = $this->create_page($course, 'Tropical fruit guide',
            'The pineapple is a sweet tropical fruit that grows in warm climates.');
        $cm = get_coursemodule_from_instance('page', $page->id);
        $docid = 'mod_page-activity-' . $page->id;
        $this->index_page($cm);
        $this->run_sync();

        $this->setUser($student);
        $this->assertContains((int) $cm->id, $this->semantic_find('a sweet tropical fruit', $course));

        $this->setUser($teacher);
        $DB->update_record('page', (object) [
            'id' => $page->id,
            'content' => '<p>The Treaty of Westphalia ended the Thirty Years War in Europe in 1648.</p>',
            'timemodified' => time(),
        ]);
        $this->index_page($cm);
        $this->run_sync();

        $this->setUser($student);
        $this->assertContains((int) $cm->id, $this->semantic_find('the end of the Thirty Years War', $course));
        $this->assertSame([(int) $cm->id], $this->get_cmids($this->search->search($this->query('Westphalia', $course->id))));
        $this->assertSame([], $this->get_cmids($this->search->search($this->query('pineapple', $course->id))));

        $semanticindex = schema::get_index_name(get_config('search_elastic', 'index'));
        $this->assertSame(0, $this->count_documents_with_text($semanticindex, $docid, 'pineapple'));
        $this->assertSame(1, $this->count_documents_with_text($semanticindex, $docid, 'Westphalia'));
    }

    /**
     * Persona: student (enrolled) and teacher. Showing a hidden activity again makes it searchable for the student.
     *
     * Flow:
     * 1. A course has an enrolled student, a teacher and a page about pineapples, indexed into both indexes.
     * 2. The teacher hides the activity; the student's semantic search finds nothing.
     * 3. The teacher makes the activity visible again.
     * 4. The student repeats the semantic search and finds the page again, because the student may see it and the
     *    document was never removed from the index.
     */
    public function test_unhidden_activity_found_again_by_student(): void {
        [$course, $student, $teacher] = $this->create_course_with_users();
        $page = $this->create_page($course, 'Tropical fruit guide',
            'The pineapple is a sweet tropical fruit that grows in warm climates.');
        $cm = get_coursemodule_from_instance('page', $page->id);
        $this->index_page($cm);
        $this->run_sync();

        $this->setUser($teacher);
        set_coursemodule_visible($cm->id, 0);
        $this->setUser($student);
        $this->assertSame([], $this->semantic_find('a sweet tropical fruit', $course));

        $this->setUser($teacher);
        set_coursemodule_visible($cm->id, 1);
        $this->setUser($student);
        $this->assertContains((int) $cm->id, $this->semantic_find('a sweet tropical fruit', $course));
    }

    /**
     * Persona: student. A student who is unenrolled from the course can no longer find its content.
     *
     * Flow:
     * 1. A course has an enrolled student and a page about pineapples, indexed into both indexes.
     * 2. The student finds the page by semantic search.
     * 3. The student is unenrolled from the course.
     * 4. The student repeats the search and finds nothing, because the student no longer has access to the course.
     */
    public function test_unenrolled_student_cannot_find_content(): void {
        global $DB;

        [$course, $student] = $this->create_course_with_users();
        $page = $this->create_page($course, 'Tropical fruit guide',
            'The pineapple is a sweet tropical fruit that grows in warm climates.');
        $cm = get_coursemodule_from_instance('page', $page->id);
        $this->index_page($cm);
        $this->run_sync();

        $this->setUser($student);
        $this->assertContains((int) $cm->id, $this->semantic_find('a sweet tropical fruit', $course));

        $this->setAdminUser();
        $instance = $DB->get_record('enrol', ['courseid' => $course->id, 'enrol' => 'manual'], '*', MUST_EXIST);
        enrol_get_plugin('manual')->unenrol_user($instance, $student->id);
        $this->setUser($student);
        $this->assertSame([], $this->semantic_find('a sweet tropical fruit', $course));
    }

    /**
     * Persona: two students, one in a group and one outside it. An activity restricted to a group is only found by
     * members of that group.
     *
     * Flow:
     * 1. A course has a group, a student in the group, a student outside it and a page about pineapples, indexed
     *    into both indexes.
     * 2. The activity is restricted to the group and hidden entirely from everyone else.
     * 3. The student in the group finds the page by semantic search.
     * 4. The student outside the group finds nothing, because the access restriction hides the activity from them.
     */
    public function test_group_restricted_activity_only_found_by_group_member(): void {
        global $DB;

        [$course, $member] = $this->create_course_with_users();
        $outsider = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $group = $this->getDataGenerator()->create_group(['courseid' => $course->id]);
        $this->getDataGenerator()->create_group_member(['groupid' => $group->id, 'userid' => $member->id]);
        $page = $this->create_page($course, 'Tropical fruit guide',
            'The pineapple is a sweet tropical fruit that grows in warm climates.');
        $cm = get_coursemodule_from_instance('page', $page->id);
        $this->index_page($cm);
        $this->run_sync();

        $DB->set_field('course_modules', 'availability',
            json_encode(\core_availability\tree::get_root_json([\availability_group\condition::get_json($group->id)],
                \core_availability\tree::OP_AND, false)), ['id' => $cm->id]);
        rebuild_course_cache($course->id, true);

        $this->setUser($member);
        $this->assertContains((int) $cm->id, $this->semantic_find('a sweet tropical fruit', $course));
        $this->setUser($outsider);
        $this->assertSame([], $this->semantic_find('a sweet tropical fruit', $course));
    }

    /**
     * Persona: student (enrolled) and teacher. Hiding a whole course section hides every activity in it.
     *
     * Flow:
     * 1. A course has an enrolled student, a teacher and a page about pineapples in section 1, indexed into both
     *    indexes.
     * 2. The student finds the page by semantic search.
     * 3. The teacher hides section 1.
     * 4. The teacher can still find the page.
     * 5. The student repeats the search and finds nothing, because the section and its activities are hidden.
     */
    public function test_hidden_section_hides_activity_from_student(): void {
        [$course, $student, $teacher] = $this->create_course_with_users();
        $page = $this->create_page($course, 'Tropical fruit guide',
            'The pineapple is a sweet tropical fruit that grows in warm climates.', ['section' => 1]);
        $cm = get_coursemodule_from_instance('page', $page->id);
        $this->index_page($cm);
        $this->run_sync();

        $this->setUser($student);
        $this->assertContains((int) $cm->id, $this->semantic_find('a sweet tropical fruit', $course));

        $this->setUser($teacher);
        set_section_visible($course->id, 1, 0);
        $this->assertContains((int) $cm->id, $this->semantic_find('a sweet tropical fruit', $course));

        $this->setUser($student);
        $this->assertSame([], $this->semantic_find('a sweet tropical fruit', $course));
    }

    /**
     * Persona: student (enrolled) and teacher. Hiding a whole course hides its content from students.
     *
     * Flow:
     * 1. A course has an enrolled student, a teacher and a page about pineapples, indexed into both indexes.
     * 2. The student finds the page by semantic search.
     * 3. The course is hidden.
     * 4. The teacher can still find the page.
     * 5. The student repeats the search and finds nothing, because students cannot access a hidden course.
     */
    public function test_hidden_course_hides_content_from_student(): void {
        [$course, $student, $teacher] = $this->create_course_with_users();
        $page = $this->create_page($course, 'Tropical fruit guide',
            'The pineapple is a sweet tropical fruit that grows in warm climates.');
        $cm = get_coursemodule_from_instance('page', $page->id);
        $this->index_page($cm);
        $this->run_sync();

        $this->setUser($student);
        $this->assertContains((int) $cm->id, $this->semantic_find('a sweet tropical fruit', $course));

        $this->setAdminUser();
        course_change_visibility($course->id, false);
        $this->setUser($teacher);
        $this->assertContains((int) $cm->id, $this->semantic_find('a sweet tropical fruit', $course));

        $this->setUser($student);
        $this->assertSame([], $this->semantic_find('a sweet tropical fruit', $course));
    }

    /**
     * Persona: student (enrolled), with the semantic scope limited by a course custom field. A course that leaves the
     * scope is removed from the semantic index but stays searchable by keyword.
     *
     * Flow:
     * 1. The semantic scope is limited to courses whose custom field "semantic" is 1.
     * 2. A course with that value has an enrolled student and a page about pineapples, indexed into both indexes.
     * 3. The student finds the page by semantic search.
     * 4. The course custom field is changed to 0 and the sync runs.
     * 5. The semantic index holds nothing for the course and the student's semantic search finds nothing, but a
     *    keyword search still finds the page, because only the semantic index is scoped.
     */
    public function test_course_leaving_semantic_scope_is_removed_from_semantic_index(): void {
        global $DB;

        $generator = $this->getDataGenerator();
        $category = $generator->create_custom_field_category(['name' => 'Semantic']);
        $generator->create_custom_field(['categoryid' => $category->get('id'), 'shortname' => 'semantic', 'type' => 'text']);
        set_config('semanticscopemode', course_scope::MODE_CUSTOMFIELD, 'search_elastic');
        set_config('semanticcoursefilter', 'semantic=1', 'search_elastic');

        $course = $generator->create_course(['customfield_semantic' => '1']);
        $student = $generator->create_and_enrol($course, 'student');
        $page = $this->create_page($course, 'Tropical fruit guide',
            'The pineapple is a sweet tropical fruit that grows in warm climates.');
        $cm = get_coursemodule_from_instance('page', $page->id);
        $docid = 'mod_page-activity-' . $page->id;
        $this->index_page($cm);
        $this->run_sync();

        $semanticindex = schema::get_index_name(get_config('search_elastic', 'index'));
        $this->setUser($student);
        $this->assertSame(1, $this->count_documents($semanticindex, $docid));
        $this->assertContains((int) $cm->id, $this->semantic_find('a sweet tropical fruit', $course));

        $DB->set_field('customfield_data', 'value', '0', ['instanceid' => $course->id]);
        $this->run_sync();

        $this->assertSame(0, $this->count_documents($semanticindex, $docid));
        $this->assertSame([], $this->semantic_find('a sweet tropical fruit', $course));
        $this->assertSame([(int) $cm->id], $this->get_cmids($this->search->search($this->query('pineapple', $course->id))));
    }

    /**
     * Create a course with an enrolled student and an editing teacher.
     *
     * @return array [course, student, teacher]
     */
    private function create_course_with_users(): array {
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        return [$course, $student, $teacher];
    }

    /**
     * Create a page.
     *
     * @param \stdClass $course
     * @param string $name
     * @param string $text Plain text content.
     * @param array $extra Extra generator data, such as the section.
     * @return \stdClass
     */
    private function create_page(\stdClass $course, string $name, string $text, array $extra = []): \stdClass {
        return $this->getDataGenerator()->create_module('page', [
            'course' => $course->id,
            'name' => $name,
            'content' => '<p>' . $text . '</p>',
        ] + $extra);
    }

    /**
     * Index a page into the keyword index the way the global search cron does.
     *
     * @param \stdClass $cm
     */
    private function index_page(\stdClass $cm): void {
        $area = \core_search\manager::get_search_area('mod_page-activity');
        $recordset = $area->get_document_recordset(0, \context_module::instance($cm->id));
        $options = ['indexfiles' => false, 'lastindexedtime' => 0];
        $this->engine->add_documents(new \core\dml\recordset_walk($recordset, [$area, 'get_document'], $options), $area, $options);
        $recordset->close();
    }

    /**
     * Select the page area for semantic search and run the semantic sync.
     */
    private function run_sync(): void {
        set_config('semanticcustomareas', 1, 'search_elastic');
        area_scope::set_enabled('mod_page-activity', true);
        // The engine caches one indexer, which caches the course scope. Each cron run builds a new one, so do the same.
        $indexer = new indexer(new esrequest(), $this->engine->get_url(), get_config('search_elastic', 'index'),
            (int) (get_config('search_elastic', 'sendsize') ?: 9000000));
        (new sync(new esrequest(), $this->engine->get_url(), get_config('search_elastic', 'index'),
            $indexer, fn(array $doc) => $this->engine->get_semantic_documents($doc)))
            ->run(time() + 120);
        sleep(2);
    }

    /**
     * Course module ids found by a semantic search as the current user.
     *
     * @param string $q
     * @param \stdClass $course
     * @return int[]
     */
    private function semantic_find(string $q, \stdClass $course): array {
        return $this->get_cmids($this->search->search($this->query($q, $course->id, true)));
    }

    /**
     * Count the documents with an id (or chunks of it) in an index whose content has a word.
     *
     * @param string $index
     * @param string $docid
     * @param string $word
     * @return int
     */
    private function count_documents_with_text(string $index, string $docid, string $word): int {
        $query = ['query' => ['bool' => [
            'filter' => [['bool' => ['should' => [
                ['term' => ['id' => $docid]],
                ['term' => ['original_id' => $docid]],
            ]]]],
            'must' => [['match' => ['content' => $word]]],
        ]]];
        $response = (new esrequest())->post($this->engine->get_url() . '/' . $index . '/_count', json_encode($query));
        return (int) (json_decode($response->getBody())->count ?? -1);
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
