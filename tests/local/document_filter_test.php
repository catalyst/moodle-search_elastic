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

namespace search_elastic\local;

/**
 * Tests for the document filter.
 *
 * @package    search_elastic
 * @copyright  Catalyst
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \search_elastic\local\document_filter
 */
final class document_filter_test extends \advanced_testcase {
    /**
     * Base64 images are removed and the surrounding text is kept.
     */
    public function test_strip_base64_images(): void {
        $b64 = str_repeat('iVBORw0KGgoAAAANSUhEUg+/=', 500);
        $html = '<p>Before</p><img src="data:image/png;base64,' . $b64 . '" alt="x"><p>After</p>';
        $result = document_filter::strip_base64_images($html);
        $this->assertSame('<p>Before</p><img src="" alt="x"><p>After</p>', $result);

        $multi = "a data:image/jpeg;base64,AAAA b data:image/svg+xml;base64,BBBB c";
        $this->assertSame('a  b  c', document_filter::strip_base64_images($multi));
    }

    /**
     * Text without embedded images, or with other data URIs, is untouched.
     */
    public function test_strip_base64_images_leaves_other_text(): void {
        $this->assertSame('plain text', document_filter::strip_base64_images('plain text'));
        $text = '<a href="data:text/plain;base64,QUJD">link</a> <img src="https://example.com/a.png">';
        $this->assertSame($text, document_filter::strip_base64_images($text));
    }

    /**
     * All text fields are cleaned, other fields are untouched.
     */
    public function test_clean_docdata(): void {
        $docdata = [
            'id' => 'x~1',
            'content' => 'a <img src="data:image/gif;base64,R0lGOD"> b',
            'filetext' => 'data:image/png;base64,AAAA text',
            'itemid' => 5,
        ];
        $clean = document_filter::clean_docdata($docdata);
        $this->assertSame('a <img src=""> b', $clean['content']);
        $this->assertSame(' text', $clean['filetext']);
        $this->assertSame(5, $clean['itemid']);
        $this->assertSame('x~1', $clean['id']);
    }

    /**
     * Only public, non-deleted posts of Announcements forums are indexed; other areas are unaffected.
     */
    public function test_should_index_document_forum(): void {
        global $DB;
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $student = $gen->create_and_enrol($course, 'student');
        $teacher = $gen->create_and_enrol($course, 'teacher');
        $fgen = $gen->get_plugin_generator('mod_forum');

        $news = $gen->create_module('forum', ['course' => $course->id, 'type' => 'news']);
        $general = $gen->create_module('forum', ['course' => $course->id, 'type' => 'general']);

        $newsd = $fgen->create_discussion(['course' => $course->id, 'forum' => $news->id, 'userid' => $teacher->id]);
        $generald = $fgen->create_discussion(['course' => $course->id, 'forum' => $general->id, 'userid' => $teacher->id]);

        $newspost = $DB->get_record('forum_posts', ['discussion' => $newsd->id, 'parent' => 0]);
        $generalpost = $DB->get_record('forum_posts', ['discussion' => $generald->id, 'parent' => 0]);
        $private = $fgen->create_post([
            'discussion' => $newsd->id, 'parent' => $newspost->id, 'userid' => $teacher->id,
            'privatereplyto' => $student->id,
        ]);
        $deleted = $fgen->create_post(['discussion' => $newsd->id, 'parent' => $newspost->id, 'userid' => $teacher->id]);
        $DB->set_field('forum_posts', 'deleted', 1, ['id' => $deleted->id]);
        $public = $fgen->create_post(['discussion' => $newsd->id, 'parent' => $newspost->id, 'userid' => $teacher->id]);

        $make = function (string $areaid, int $itemid): \core_search\document {
            $doc = new \core_search\document($itemid, 'mod_forum', 'post');
            $doc->set('areaid', $areaid);
            return $doc;
        };

        $this->assertTrue(document_filter::should_index_document($make('mod_forum-post', $newspost->id)));
        $this->assertTrue(document_filter::should_index_document($make('mod_forum-post', $public->id)));
        $this->assertFalse(document_filter::should_index_document($make('mod_forum-post', $generalpost->id)));
        $this->assertFalse(document_filter::should_index_document($make('mod_forum-post', $private->id)));
        $this->assertFalse(document_filter::should_index_document($make('mod_forum-post', $deleted->id)));
        $this->assertTrue(document_filter::should_index_document($make('mod_forum-activity', $general->id)));
        $this->assertTrue(document_filter::should_index_document($make('mod_page-activity', 1)));
    }
}
