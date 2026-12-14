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

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use search_elastic\esrequest;

/**
 * Tests for writing the semantic index and keeping it in step with the course scope.
 *
 * @package     search_elastic
 * @copyright   2026 Catalyst IT
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers      \search_elastic\local\semantic\indexer
 * @covers      \search_elastic\local\semantic\sync
 */
final class indexer_test extends \advanced_testcase {
    /** @var MockHandler */
    private MockHandler $mock;

    /** @var array Requests the mock received. */
    private array $history = [];

    /**
     * Create an esrequest answering from the queued responses.
     *
     * @param Response[] $responses
     * @return esrequest
     */
    private function get_client(array $responses): esrequest {
        $this->mock = new MockHandler($responses);
        $stack = HandlerStack::create($this->mock);
        $stack->push(\GuzzleHttp\Middleware::history($this->history));
        return new esrequest($stack);
    }

    /**
     * Build a JSON response.
     *
     * @param array $body
     * @param int $status
     * @return Response
     */
    private function json(array $body, int $status = 200): Response {
        return new Response($status, ['Content-Type' => 'application/json'], json_encode($body));
    }

    /**
     * Only course documents with text, from courses in scope, are accepted.
     */
    public function test_accepts_only_in_scope_course_text(): void {
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $category = $generator->create_custom_field_category(['name' => 'Semantic']);
        $generator->create_custom_field(['categoryid' => $category->get('id'), 'shortname' => 'optin', 'type' => 'text']);
        $in = $generator->create_course(['customfield_optin' => '1']);
        $out = $generator->create_course();
        set_config('semanticscopemode', 'customfield', 'search_elastic');
        set_config('semanticcoursefilter', 'optin=1', 'search_elastic');

        $indexer = new indexer($this->get_client([]), 'https://domain.example', 'moodle');
        $doc = ['id' => 'a', 'courseid' => $in->id, 'content' => 'text', 'type' => 1];

        $this->assertTrue($indexer->accepts($doc));
        $this->assertFalse($indexer->accepts(['courseid' => $out->id] + $doc));
        $this->assertFalse($indexer->accepts(['courseid' => SITEID] + $doc));
        $this->assertFalse($indexer->accepts(['content' => ' '] + $doc));
        $this->assertFalse($indexer->accepts(['type' => 2] + $doc));
    }

    /**
     * A failed bulk write is recorded for retry, not thrown.
     */
    public function test_failed_write_is_recorded(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();

        $indexer = new indexer($this->get_client([$this->json(['error' => ['reason' => 'boom']], 500)]), 'https://d.example', 'moodle');
        $indexer->add([['id' => 'a', 'courseid' => $course->id, 'content' => 'text', 'type' => 1, 'filetext' => 'x']]);
        $indexer->flush();

        $this->assertDebuggingCalled();
        $this->assertSame(1, $DB->count_records('search_elastic_errors'));
        $this->assertStringContainsString('/semantic_moodle/_bulk', (string) $this->history[0]['request']->getUri());
        $this->assertStringNotContainsString('filetext', (string) $this->history[0]['request']->getBody());
    }

    /**
     * Sync removes areas and courses that are no longer wanted and indexes the selected areas, even when they are not
     * enabled globally.
     */
    public function test_sync_uses_custom_areas(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id, 'content' => 'Semantic text']);
        set_config('semanticcustomareas', 1, 'search_elastic');
        area_scope::set_enabled('mod_page-activity', true);
        sync_state::save(['areas' => [], 'courses' => [(int) $course->id]]);

        $client = $this->get_client([
            $this->json(['aggregations' => ['values' => ['buckets' => [['key' => 'mod_forum-post'], ['key' => 'mod_page-activity']]]]]),
            $this->json(['deleted' => 3]),
            $this->json(['aggregations' => ['values' => ['buckets' => [['key' => 999]]]]]),
            $this->json(['deleted' => 1]),
            $this->json(['errors' => false]),
        ]);
        $indexer = new indexer($client, 'https://d.example', 'moodle');
        $sync = new sync($client, 'https://d.example', 'moodle', $indexer, fn(array $doc) => [$doc]);

        $result = $sync->run(time() + 60);

        $this->assertSame(['mod_forum-post'], $result['removedareas']);
        $this->assertSame([999], $result['removedcourses']);
        $this->assertSame(1, $result['indexed']);
        $bulk = (string) end($this->history)['request']->getBody();
        $this->assertStringContainsString('"_id":"mod_page-activity-' . $page->id . '"', $bulk);
        $this->assertArrayHasKey('mod_page-activity', sync_state::get()['areas']);
    }

    /**
     * Custom areas are off by default, and then the globally enabled areas apply.
     */
    public function test_area_scope(): void {
        $this->resetAfterTest();
        $this->assertFalse(area_scope::is_custom());
        $this->assertSame(array_keys(\core_search\manager::get_search_areas_list(true)), area_scope::get_areaids());

        set_config('semanticcustomareas', 1, 'search_elastic');
        $this->assertSame([], area_scope::get_areaids());
        area_scope::set_enabled('mod_page-activity', true);
        area_scope::set_enabled('nonexistent-area', true);
        $this->assertSame(['mod_page-activity'], area_scope::get_areaids());
        area_scope::set_enabled('mod_page-activity', false);
        $this->assertSame([], area_scope::get_areaids());
    }
}
