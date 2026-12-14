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
 * Filters applied to documents and files before they are sent to the search index.
 *
 * @package    search_elastic
 * @copyright  Catalyst
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class document_filter {
    /** @var string Area id of the forum post search area. */
    public const FORUM_POST_AREAID = 'mod_forum-post';

    /** @var string[] Document fields that may contain embedded images. */
    protected const TEXT_FIELDS = ['title', 'content', 'description1', 'description2', 'filetext'];

    /**
     * Removes embedded Base64 images (data:image/...;base64,...) from the text.
     *
     * @param string $text
     * @return string
     */
    public static function strip_base64_images(string $text): string {
        if (stripos($text, 'data:image/') === false) {
            return $text;
        }
        $cleaned = preg_replace('~data:image/[a-z0-9.+-]+;base64,[a-z0-9+/=]*~i', '', $text);
        return $cleaned ?? $text;
    }

    /**
     * Removes embedded Base64 images from every text field of the document data.
     *
     * @param array $docdata Document data as exported for the engine.
     * @return array
     */
    public static function clean_docdata(array $docdata): array {
        foreach (self::TEXT_FIELDS as $field) {
            if (isset($docdata[$field]) && is_string($docdata[$field])) {
                $docdata[$field] = self::strip_base64_images($docdata[$field]);
            }
        }
        return $docdata;
    }

    /**
     * Whether the document should be sent for indexing.
     *
     * Forum posts are only indexed when they belong to an Announcements (news) forum and are
     * neither deleted nor private replies.
     *
     * @param \core_search\document $document
     * @return bool
     */
    public static function should_index_document(\core_search\document $document): bool {
        global $DB;

        if ($document->get('areaid') !== self::FORUM_POST_AREAID) {
            return true;
        }

        $sql = "SELECT 1
                  FROM {forum_posts} fp
                  JOIN {forum_discussions} fd ON fd.id = fp.discussion
                  JOIN {forum} f ON f.id = fd.forum
                 WHERE fp.id = :postid
                   AND f.type = :type
                   AND fp.deleted = 0
                   AND (fp.privatereplyto IS NULL OR fp.privatereplyto = 0)";

        return $DB->record_exists_sql($sql, ['postid' => $document->get('itemid'), 'type' => 'news']);
    }
}
