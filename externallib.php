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

/**
 * Elasticsearch Web Service
 *
 * @package    search_elastic
 * @copyright  2017 Matt Porritt <mattp@catalyst-au.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;

/**
 * Elasticsearch Web Service
 *
 * @package    search_elastic
 * @copyright  2017 Matt Porritt <mattp@catalyst-au.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class search_elastic_external extends external_api {
    /**
     * Returns description of method parameters
     * @return external_function_parameters
     */
    public static function search_parameters() {
        return new external_function_parameters([
                'q' => new external_value(PARAM_TEXT, 'The search query', VALUE_DEFAULT, '*'),
                'timestart' => new external_value(
                    PARAM_INT,
                    'Return results newer than this. Value in seconds since Epoch',
                    VALUE_DEFAULT,
                    0
                ),
                'timeend' => new external_value(
                    PARAM_INT,
                    'Return results older than this. Value in seconds since Epoch',
                    VALUE_DEFAULT,
                    0
                ),
                'title' => new external_value(PARAM_TEXT, 'Show results that match this title', VALUE_DEFAULT, ''),
                'limit' => new external_value(PARAM_INT, 'Limit results to this number', VALUE_DEFAULT, '100'),
                'courseids' => new external_multiple_structure(
                    new external_value(PARAM_INT, 'Course ids'),
                    'List of course ids. If empty return all courses.',
                    VALUE_OPTIONAL
                ),
                'areaids' => new external_multiple_structure(
                    new external_value(PARAM_TEXT, 'Area ids'),
                    'List of area ids. If empty return all areas.',
                    VALUE_OPTIONAL
                ),
                'semantic' => new external_value(
                    PARAM_BOOL,
                    'Search by meaning instead of keywords. Only searches within the given courses, and only courses in the'
                    . ' semantic search scope. Returns nothing if semantic search is disabled or unavailable.',
                    VALUE_DEFAULT,
                    false
                ),
        ]);
    }

    /**
     * Returns search results
     *
     * @param string $q The search string.
     * @param integer $timestart Return results newer than this.
     * @param integer $timeend Return results older than this.
     * @param string $title Show results that match this title.
     * @param integer $limit Limit results to this number.
     * @param array $courseids Course ids.
     * @param array $areaids Searcharea ids.
     * @param bool $semantic Search the semantic index only (true), or the keyword index only (false).
     * @throws moodle_exception
     * @return array $docs The search results
     */
    public static function search($q, $timestart, $timeend, $title, $limit, $courseids = [], $areaids = [], $semantic = false) {
        global $USER;

        // Parameter validation.
        // This feels dumb and the docs are vague, buy it is required.
        $params = self::validate_parameters(
            self::search_parameters(),
            ['q' => $q,
                       'timestart' => $timestart,
                       'timeend' => $timeend,
                       'title' => $title,
                       'limit' => $limit,
                       'courseids' => $courseids,
                       'areaids' => $areaids,
                       'semantic' => $semantic,

            ]
        );

        // Context validation.
        $context = \core\context\system::instance();
        self::validate_context($context);

        // Capability checking.
        if (!has_capability('moodle/search:query', $context)) {
            throw new moodle_exception('cannot_search');
        }

        // Execute search.
        $search = \core_search\manager::instance();
        $results = $search->search((object)$params, $params['limit']);

        // Process the results.
        $docs = [];
        foreach ($results as $result) {
            $docs[] = $result->export_for_webservice();
        }

        return $docs;
    }

    /**
     * Returns description of method result value
     * @return external_description
     */
    public static function search_returns() {
        return new external_multiple_structure(
            new external_single_structure(
                [
                        'componentname' => new external_value(PARAM_TEXT, 'The name of the document'),
                        'areaname' => new external_value(PARAM_TEXT, 'the search area the document is associated with'),
                        'courseurl' => new external_value(PARAM_RAW, 'URL of course associated with result'),
                        'coursefullname' => new external_value(PARAM_TEXT, 'Full name of course associated with result'),
                        'modified' => new external_value(PARAM_TEXT, 'Time document was last modified'),
                        'title' => new external_value(PARAM_TEXT, 'The tile of the result document'),
                        'docurl' => new external_value(PARAM_RAW, 'The direct link to the document resource'),
                        'content' => new external_value(PARAM_RAW, 'The content of the result'),
                        'contexturl' => new external_value(PARAM_RAW, 'URL of the result context'),
                        'score' => new external_value(PARAM_FLOAT, 'Relevance score, higher is better', VALUE_OPTIONAL),
                        'description1' => new external_value(PARAM_TEXT, 'Extra data fields for result'),
                        'description2' => new external_value(PARAM_TEXT, 'Extra data fields for result'),
                    ]
            )
        );
    }

    /**
     * Returns description of method parameters
     * @return external_function_parameters
     */
    public static function search_areas_parameters() {
        return new external_function_parameters([
                'enabled' => new external_value(PARAM_BOOL, 'Return only enabled search areas', VALUE_DEFAULT, false),
        ]);
    }

    /**
     * Returns search area ids.
     *
     * @param bool $enabled return only enabled search areas
     * @throws moodle_exception
     * @return \core_search\base[] $results The search area ids
     */
    public static function search_areas($enabled) {
        global $USER;

        // Parameter validation.
        // This feels dumb and the docs are vague, buy it is required.
        $params = self::validate_parameters(
            self::search_areas_parameters(),
            ['enabled' => $enabled]
        );

        // Context validation.
        $context = context_user::instance($USER->id);
        self::validate_context($context);

        // Capability checking.
        if (!has_capability('moodle/search:query', $context)) {
            throw new moodle_exception('cannot_search');
        }

        // Execute search.
        $search = \core_search\manager::instance();
        $results = $search->get_search_areas_list($params['enabled']);

        return $results;
    }

    /**
     * Returns description of method result value
     * @return external_description
     */
    public static function search_areas_returns() {
        return new external_multiple_structure(
            new external_single_structure(
                ['areaid' => new external_value(PARAM_TEXT, 'The search area ID')]
            )
        );
    }
}
