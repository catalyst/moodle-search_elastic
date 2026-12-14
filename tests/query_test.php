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
 * Elastic search engine query unit tests.
 *
 * @package    search_elastic
 * @copyright  Matt Porritt <mattp@catalyst-au.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace search_elastic;

defined('MOODLE_INTERNAL') || die();

global $CFG;

/**
 * Elasticsearch engine.
 *
 * @package     search_elastic
 * @copyright   Matt Porritt <mattp@catalyst-au.net>
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers      \search_elastic\query
 */
final class query_test extends \advanced_testcase {
    /**
     * Test getting areas that have been boosted in plugin config
     */
    public function test_get_boosted_areas(): void {
        $this->resetAfterTest();
        set_config('boost_mod_assign_activity', 20, 'search_elastic');
        set_config('boost_mod_feedback_activity', 10, 'search_elastic');

        $query = new \search_elastic\query();

        $bosstedareas = $query->get_boosted_areas();

        $this->assertEquals(2, $bosstedareas['mod_assign-activity']); // Check the results.
        $this->assertEquals(1, count($bosstedareas));
    }

    /**
     * Test getting areas return empty area when there is no boosting.
     */
    public function test_get_boosted_areas_empty(): void {
        $this->resetAfterTest();

        $query = new \search_elastic\query();

        $bosstedareas = $query->get_boosted_areas();

        $this->assertEquals(true, empty($bosstedareas)); // Check the results.
        $this->assertEquals(0, count($bosstedareas));
    }

    /**
     * Test query boosting construction.
     */
    public function test_construct_boosting(): void {
        $boostedareas = ['boost_mod_assign-activity' => 2];

        // We're testing a private method, so we need to setup reflector magic.
        $method = new \ReflectionMethod('\search_elastic\query', 'consruct_boosting');
        $method->setAccessible(true); // Allow accessing of private method.
        $proxy = $method->invoke(new \search_elastic\query(), $boostedareas); // Get result of invoked method.

        $expected = ['match' => ['areaid' => ['query' => 'boost_mod_assign-activity', 'boost' => 2]]];

        $this->assertEquals($expected, $proxy[0]);
    }

    /**
     * Test query boosting construction empty.
     */
    public function test_construct_boosting_empty(): void {
        $boostedareas = [];

        // We're testing a private method, so we need to setup reflector magic.
        $method = new \ReflectionMethod('\search_elastic\query', 'consruct_boosting');
        $method->setAccessible(true); // Allow accessing of private method.
        $proxy = $method->invoke(new \search_elastic\query(), $boostedareas); // Get result of invoked method.

        $expected = [];

        $this->assertEquals($expected, $proxy);
    }

    /**
     * Test query response highlighting.
     */
    public function test_set_highlightingg(): void {
        $this->resetAfterTest();

        $query = new \search_elastic\query();
        $queryarray = ['query' => [
                'bool' => [
                        'must' => [],
                        'should' => [],
                        'filter' => ['bool' => ['must' => []]],
                ]],
                'size' => 100,
                '_source' => ['excludes' => ['filetext']],
        ];

        $hightlighting = $query->set_highlighting($queryarray);
        $jsonresult = json_encode($hightlighting);

        $jsonexpected = '{"query":{"bool":{"must":[],"should":[],"filter":{"bool":{"must":[]}}}},"size":100,' .
                        '"_source":{"excludes":["filetext"]},"highlight":{"pre_tags":["@@HI_S@@"],' .
                        '"post_tags":["@@HI_E@@"],"fragment_size":510,"encoder":"html","fields":{"title":{},' .
                        '"content":{},"description1":{},"description2":{}}}}';

        $this->assertEquals($jsonexpected, $jsonresult);
    }

    /**
     * Test query location boosting construction.
     */
    public function test_consruct_location_boosting(): void {
        // We're testing a private method, so we need to setup reflector magic.
        $method = new \ReflectionMethod('\search_elastic\query', 'consruct_location_boosting');
        $method->setAccessible(true); // Allow accessing of private method.
        $proxy = $method->invoke(new \search_elastic\query(), 'courseid', '4', 2); // Get result of invoked method.

        $expected = ['match' => ['courseid' => ['query' => 4, 'boost' => 2]]];

        $this->assertEquals($expected, $proxy[0]);
    }

    /**
     * Test date based sorting asc.
     */
    public function test_get_query_date_sort_asc(): void {
        // This is a mock of the search form submission.
        $querydata = new \stdClass();
        $querydata->q = '*';
        $querydata->timestart = 0;
        $querydata->timeend = 0;
        $querydata->order = 'asc';

        $query = new \search_elastic\query();

        $result = $query->get_query($querydata, true);
        $this->assertEquals('asc', $result['sort']['modified']['order']);
    }

    /**
     * Test the context boost and the configured area boosts are all kept in a location ordered search.
     */
    public function test_get_query_location_order_keeps_all_boosts(): void {
        $this->resetAfterTest();
        set_config('boost_mod_forum_post', 50, 'search_elastic');

        $course = $this->getDataGenerator()->create_course();
        $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $context = \context_module::instance($page->cmid);

        $querydata = new \stdClass();
        $querydata->q = '*';
        $querydata->timestart = 0;
        $querydata->timeend = 0;
        $querydata->order = 'location';
        $querydata->context = $context;

        $result = (new \search_elastic\query())->get_query($querydata, true);
        $should = $result['query']['bool']['should'];

        $this->assertCount(3, $should);
        $this->assertEquals($course->id, $should[0]['match']['courseid']['query']);
        $this->assertEquals($context->id, $should[1]['match']['contextid']['query']);
        $this->assertEquals('mod_forum-post', $should[2]['match']['areaid']['query']);
        $this->assertEquals(50, $should[2]['match']['areaid']['boost']);
    }

    /**
     * Test date based sorting desc.
     */
    public function test_get_query_date_sort_desc(): void {
        // This is a mock of the search form submission.
        $querydata = new \stdClass();
        $querydata->q = '*';
        $querydata->timestart = 0;
        $querydata->timeend = 0;
        $querydata->order = 'desc';

        $query = new \search_elastic\query();

        $result = $query->get_query($querydata, true);
        $this->assertEquals('desc', $result['sort']['modified']['order']);
    }

    /**
     * Test query timerange construction timestart only.
     */
    public function test_construct_time_range_timestart(): void {
        $filters = new \stdClass();
        $filters->timestart = 123456;
        $filters->timeend = 0;

        // We're testing a private method, so we need to setup reflector magic.
        $method = new \ReflectionMethod('\search_elastic\query', 'construct_time_range');
        $method->setAccessible(true); // Allow accessing of private method.
        $proxy = $method->invoke(new \search_elastic\query(), $filters); // Get result of invoked method.

        $expected = ['range' => ['modified' => ['gte' => $filters->timestart]]];

        $this->assertEquals($expected, $proxy);
    }

    /**
     * Test query timerange construction timeend only.
     */
    public function test_construct_time_range_timeend(): void {
        $filters = new \stdClass();
        $filters->timestart = 0;
        $filters->timeend = 123456;

        // We're testing a private method, so we need to setup reflector magic.
        $method = new \ReflectionMethod('\search_elastic\query', 'construct_time_range');
        $method->setAccessible(true); // Allow accessing of private method.
        $proxy = $method->invoke(new \search_elastic\query(), $filters); // Get result of invoked method.

        $expected = ['range' => ['modified' => ['lte' => $filters->timeend]]];

        $this->assertEquals($expected, $proxy);
    }

    /**
     * Test query timerange construction.
     */
    public function test_construct_time_range_timestart_timeend(): void {
        $filters = new \stdClass();
        $filters->timestart = 123456;
        $filters->timeend = 567890;

        // We're testing a private method, so we need to setup reflector magic.
        $method = new \ReflectionMethod('\search_elastic\query', 'construct_time_range');
        $method->setAccessible(true); // Allow accessing of private method.
        $proxy = $method->invoke(new \search_elastic\query(), $filters); // Get result of invoked method.

        $expected = ['range' => ['modified' => ['lte' => $filters->timeend, 'gte' => $filters->timestart]]];

        $this->assertEquals($expected, $proxy);
    }

    /**
     * Test we can extract usercontexts from access info data.
     */
    public function test_extract_usercontexts(): void {
        $method = new \ReflectionMethod('\search_elastic\query', 'extract_usercontexts');
        $method->setAccessible(true); // Allow accessing of private method.

        $actual = $method->invoke(new \search_elastic\query(), false);
        $this->assertEquals(null, $actual);

        $actual = $method->invoke(new \search_elastic\query(), true);
        $this->assertEquals(null, $actual);

        $actual = $method->invoke(new \search_elastic\query(), null);
        $this->assertEquals(null, $actual);

        $actual = $method->invoke(new \search_elastic\query(), 'Test');
        $this->assertEquals(null, $actual);

        $actual = $method->invoke(new \search_elastic\query(), ['Test']);
        $this->assertEquals(['Test'], $actual);

        $accessinfo = new \stdClass();
        $accessinfo->usercontexts = ['Test'];
        $actual = $method->invoke(new \search_elastic\query(), $accessinfo);
        $this->assertEquals(['Test'], $actual);

        $accessinfo = new \stdClass();
        $accessinfo->usercontexts = ['Test'];
        $accessinfo->everything = true;
        $actual = $method->invoke(new \search_elastic\query(), $accessinfo);
        $this->assertEquals(null, $actual);

        $accessinfo = new \stdClass();
        $accessinfo->everything = false;
        $actual = $method->invoke(new \search_elastic\query(), $accessinfo);
        $this->assertEquals(null, $actual);

        $accessinfo = new \stdClass();
        $accessinfo->usercontexts = ['Test'];
        $accessinfo->everything = false;
        $actual = $method->invoke(new \search_elastic\query(), $accessinfo);
        $this->assertEquals(['Test'], $actual);
    }

    /**
     * Test that query gets populated by filters depending on the data in accessinfo.
     */
    public function test_get_query_add_filters_based_on_accessinfo(): void {
        $query = new \search_elastic\query();

        $querydata = new \stdClass();
        $querydata->q = '*';
        $querydata->timestart = 0;
        $querydata->timeend = 0;
        $querydata->order = 'asc';

        // Assesinfo as bool.
        $accessinfo = true;
        $result = $query->get_query($querydata, $accessinfo);
        $this->assertFalse(isset($result['query']['bool']['filter']['bool']['must'][0]['terms']['contextid']));

        // Assesinfo as bool.
        $accessinfo = false;
        $result = $query->get_query($querydata, $accessinfo);
        $this->assertFalse(isset($result['query']['bool']['filter']['bool']['must'][0]['terms']['contextid']));

        // Assesinfo as array.
        $accessinfo = [];
        $accessinfo['test-area'] = [];
        $expected = [];
        $result = $query->get_query($querydata, $accessinfo);
        $this->assertEquals($expected, $result['query']['bool']['filter']['bool']['must'][0]['terms']['contextid']);

        // Assesinfo as array.
        $accessinfo = [];
        $accessinfo['test-area'] = [1, 2, 3];
        $expected = [1, 2, 3];
        $result = $query->get_query($querydata, $accessinfo);
        $this->assertEquals($expected, $result['query']['bool']['filter']['bool']['must'][0]['terms']['contextid']);

        // Assesinfo as array.
        $accessinfo = [];
        $accessinfo['test-area'] = [1, 2, 3];
        $accessinfo['test-area-2'] = [1, 2, 4];
        $expected = [1, 2, 3, 4];
        $result = $query->get_query($querydata, $accessinfo);
        $this->assertEquals($expected, $result['query']['bool']['filter']['bool']['must'][0]['terms']['contextid']);

        // Assesinfo as object.
        $accessinfo = new \stdClass();
        $accessinfo->everything = true;
        $accessinfo->usercontexts = [
            'test-area' => [1, 2, 3],
        ];
        $result = $query->get_query($querydata, $accessinfo);
        $this->assertFalse(isset($result['query']['bool']['filter']['bool']['must'][0]['terms']['contextid']));

        // Assesinfo as object.
        $accessinfo = new \stdClass();
        $accessinfo->everything = false;
        $result = $query->get_query($querydata, $accessinfo);
        $this->assertFalse(isset($result['query']['bool']['filter']['bool']['must'][0]['terms']['contextid']));

        // Assesinfo as object.
        $accessinfo = new \stdClass();
        $accessinfo->usercontexts = [
            'test-area' => [],
        ];
        $expected = [];
        $result = $query->get_query($querydata, $accessinfo);
        $this->assertEquals($expected, $result['query']['bool']['filter']['bool']['must'][0]['terms']['contextid']);

        // Assesinfo as object.
        $accessinfo = new \stdClass();
        $accessinfo->usercontexts = [
            'test-area' => [1, 2, 3],
        ];
        $expected = [1, 2, 3];
        $result = $query->get_query($querydata, $accessinfo);
        $this->assertEquals($expected, $result['query']['bool']['filter']['bool']['must'][0]['terms']['contextid']);

        // Assesinfo as object.
        $accessinfo = new \stdClass();
        $accessinfo->everything = false;
        $accessinfo->usercontexts = [
            'test-area' => [1, 2, 3],
        ];
        $expected = [1, 2, 3];
        $result = $query->get_query($querydata, $accessinfo);
        $this->assertEquals($expected, $result['query']['bool']['filter']['bool']['must'][0]['terms']['contextid']);

        // Assesinfo as object.
        $accessinfo = new \stdClass();
        $accessinfo->everything = false;
        $accessinfo->usercontexts = [
            'test-area' => [1, 2, 3],
            'test-area-2' => [1, 2, 4],

        ];
        $expected = [1, 2, 3, 4];
        $result = $query->get_query($querydata, $accessinfo);
        $this->assertEquals($expected, $result['query']['bool']['filter']['bool']['must'][0]['terms']['contextid']);
    }

    /**
     * A data provider for test_construct_wildcard.
     * @return array
     */
    public static function construct_wildcard_data_provider(): array {
        return [
            ['test', null, null, 'test'],

            ['test', false, false, 'test'],
            ['test', true, false, '*test'],
            ['test', false, true, 'test*'],
            ['test', true, true, '*test*'],

            [' test ', false, false, 'test'],
            [' test ', true, false, '*test'],
            [' test ', false, true, 'test*'],
            [' test ', true, true, '*test*'],

            ['test* ', false, false, 'test*'],
            ['test* ', true, false, '*test*'],
            ['test* ', false, true, 'test*'],
            ['test* ', true, true, '*test*'],

            ['test* *', false, false, 'test* *'],
            ['test* *', true, false, '*test* *'],
            ['test* *', false, true, 'test* *'],
            ['test* *', true, true, '*test* *'],

            ['test**', false, false, 'test**'],
            ['test**', true, false, '*test**'],
            ['test**', false, true, 'test*'],
            ['test**', true, true, '*test*'],

            ['*test*', false, false, '*test*'],
            ['*test*', true, false, '*test*'],
            ['*test*', false, true, '*test*'],
            ['*test*', true, true, '*test*'],

            ['lazy brown dog', false, false, 'lazy brown dog'],
            ['lazy brown dog', true, false, '*lazy *brown *dog'],
            ['lazy brown dog', false, true, 'lazy* brown* dog*'],
            ['lazy brown dog', true, true, '*lazy* *brown* *dog*'],

            ['lazy   brown  dog', false, false, 'lazy brown dog'],
            ['lazy   brown  dog', true, false, '*lazy *brown *dog'],
            ['lazy   brown  dog', false, true, 'lazy* brown* dog*'],
            ['lazy   brown  dog', true, true, '*lazy* *brown* *dog*'],

            ['this and that', false, false, 'this and that'],
            ['this and that', true, false, '*this and *that'],
            ['this and that', false, true, 'this* and that*'],
            ['this and that', true, true, '*this* and *that*'],

            ['this AND that', false, false, 'this AND that'],
            ['this AND that', true, false, '*this AND *that'],
            ['this AND that', false, true, 'this* AND that*'],
            ['this AND that', true, true, '*this* AND *that*'],

            ['this or that', false, false, 'this or that'],
            ['this or that', true, false, '*this or *that'],
            ['this or that', false, true, 'this* or that*'],
            ['this or that', true, true, '*this* or *that*'],

            ['this Or that', false, false, 'this Or that'],
            ['this Or that', true, false, '*this Or *that'],
            ['this Or that', false, true, 'this* Or that*'],
            ['this Or that', true, true, '*this* Or *that*'],
        ];
    }

    /**
     * Test query add wildcards construction.
     * @dataProvider construct_wildcard_data_provider
     *
     * @param string $q The query string.
     * @param bool $start Add a wildcard at the start?
     * @param bool $end Add a wildcard at the end?
     * @param string $expected Expected result.
     */
    public function test_construct_wildcard($q, $start, $end, $expected): void {
        // We're testing a private method, so we need to setup reflector magic.
        $method = new \ReflectionMethod('\search_elastic\query', 'add_wildcards');
        $method->setAccessible(true); // Allow accessing of private method.

        $proxy = $method->invoke(new \search_elastic\query(), $q, $start, $end);
        $this->assertEquals($expected, $proxy);
    }
}
