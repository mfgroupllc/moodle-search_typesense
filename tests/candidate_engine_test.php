<?php
// This file is part of Moodle - https://moodle.org/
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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

/**
 * Tests for candidate search backend filters.
 *
 * @package    search_typesense
 * @copyright  2026 Christopher Murad <chrismurad@mfgrpllc.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace search_typesense;

/**
 * Unit tests for the course restriction clause and the site course split.
 *
 * @package    search_typesense
 * @copyright  2026 Christopher Murad <chrismurad@mfgrpllc.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \search_typesense\candidate_engine
 */
final class candidate_engine_test extends \advanced_testcase {
    /**
     * Call a protected candidate_engine method.
     *
     * @param string $method Method name.
     * @param array $args Arguments.
     * @return mixed
     */
    protected function call(string $method, array $args) {
        $engine = new candidate_engine();
        $reflection = new \ReflectionMethod($engine, $method);
        $reflection->setAccessible(true);
        return $reflection->invokeArgs($engine, $args);
    }

    /**
     * The scope and the accessible courses are sent as one sorted, intersected list.
     *
     * @return void
     */
    public function test_course_clause(): void {
        $this->resetAfterTest();
        $this->assertSame('', $this->call('course_clause', [null, (object)[]]));
        $this->assertSame('courseid:[3,7,9]', $this->call('course_clause', [[9, 3, 7, 3], (object)[]]));
        $this->assertSame('courseid:[2,5]', $this->call('course_clause', [null, (object)['candidatecourseids' => [5, 2]]]));
        $this->assertSame(
            'courseid:[3,9]',
            $this->call('course_clause', [[1, 3, 7, 9], (object)['candidatecourseids' => [9, 3, 12]]])
        );
        $this->assertSame('courseid:[-1]', $this->call('course_clause', [[1, 3], (object)['candidatecourseids' => [4]]]));
    }

    /**
     * A list holding most of the site's courses is sent as the courses left out, which Typesense applies far faster.
     *
     * @return void
     */
    public function test_courseid_filter(): void {
        $this->resetAfterTest();
        access_manager::reset_caches();
        $generator = $this->getDataGenerator();
        $ids = [];
        for ($i = 0; $i < 5; $i++) {
            $ids[] = (int)$generator->create_course()->id;
        }
        $site = (int)SITEID;
        // Short lists, and lists no longer than the courses they leave out, stay lists.
        $this->assertSame('courseid:[' . implode(',', $ids) . ']', access_manager::courseid_filter($ids));
        $this->assertSame('courseid:[' . $ids[0] . ',' . $ids[1] . ']', access_manager::courseid_filter([$ids[1], $ids[0]], 1));
        $this->assertSame('courseid:[-1]', access_manager::courseid_filter([]));
        // Every course but two: the two are named instead, with the site course in a condition of its own.
        $this->assertSame(
            'courseid:!=[' . $ids[0] . '] && courseid:!=' . $site,
            access_manager::courseid_filter(array_slice($ids, 1), 1)
        );
        // The site course is in the list, so only the other course is left out.
        $this->assertSame(
            'courseid:!=[' . $ids[0] . ']',
            access_manager::courseid_filter(array_merge([$site], array_slice($ids, 1)), 1)
        );
        // Only the site course is left out.
        $this->assertSame('courseid:!=' . $site, access_manager::courseid_filter($ids, 1));
        // Every course on the site.
        $this->assertSame('courseid:!=[0]', access_manager::courseid_filter(array_merge([$site], $ids), 1));
        // The site course split only applies to lists.
        $excluded = 'courseid:!=[' . $ids[0] . '] && courseid:!=' . $site;
        $this->assertSame([], $this->call('split_site_course', [['filter_by' => $excluded]]));
    }

    /**
     * A course list mixing the site course with other courses is split into two searches without paging.
     *
     * @return void
     */
    public function test_split_site_course(): void {
        $this->resetAfterTest();
        $site = (int)SITEID;
        $params = [
            'q' => 'forum',
            'page' => 2,
            'per_page' => 50,
            'filter_by' => 'owneruserid:0 && courseid:[' . $site . ',4,8] && modified:>=10',
        ];
        $searches = $this->call('split_site_course', [$params]);
        $this->assertCount(2, $searches);
        $this->assertSame('owneruserid:0 && courseid:[4,8] && modified:>=10', $searches[0]['filter_by']);
        $this->assertSame('owneruserid:0 && courseid:' . $site . ' && modified:>=10', $searches[1]['filter_by']);
        $this->assertArrayNotHasKey('page', $searches[0]);
        $this->assertArrayNotHasKey('per_page', $searches[1]);
        $this->assertSame('forum', $searches[1]['q']);

        $this->assertSame([], $this->call('split_site_course', [['filter_by' => 'courseid:[4,8]']]));
        $this->assertSame([], $this->call('split_site_course', [['filter_by' => 'courseid:[' . $site . ']']]));
        $this->assertSame([], $this->call('split_site_course', [['filter_by' => 'owneruserid:0']]));
    }

    /**
     * Numeric queries are detected accurately so ID lookups stay strictly exact.
     *
     * @return void
     */
    public function test_is_numeric_query(): void {
        $this->resetAfterTest();
        $this->assertTrue($this->call('is_numeric_query', ['9999']));
        $this->assertTrue($this->call('is_numeric_query', [' 12345678 ']));
        $this->assertFalse($this->call('is_numeric_query', ['CU101']));
        $this->assertFalse($this->call('is_numeric_query', ['week 1']));
        $this->assertFalse($this->call('is_numeric_query', ['module']));
        $this->assertFalse($this->call('is_numeric_query', ['']));
    }

    /**
     * Strict candidate_params() keeps drop_tokens_threshold=0, sets typo defaults, bounds max_candidates,
     * disables typos on numeric/alphanumeric tokens, and forces exact matching for numeric ID queries.
     *
     * @return void
     */
    public function test_candidate_params_defaults_and_numeric_exactness(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        // Multi-word query: drop_tokens_threshold=0, strict typo_tokens_threshold=1, no max_candidates=200 explosion.
        $multi = $this->call('candidate_params', [(object)['q' => 'connected accounts'], null, ['mod_page-activity']]);
        $this->assertSame(0, $multi['drop_tokens_threshold']);
        $this->assertSame(2, $multi['num_typos']);
        $this->assertSame(4, $multi['min_len_1typo']);
        $this->assertSame(7, $multi['min_len_2typo']);
        $this->assertSame(1, $multi['typo_tokens_threshold']);
        $this->assertSame(2500, $multi['search_cutoff_ms']);
        $this->assertFalse($multi['enable_typos_for_numerical_tokens']);
        $this->assertFalse($multi['enable_typos_for_alpha_numerical_tokens']);
        $this->assertArrayNotHasKey('max_candidates', $multi);

        // Course-code + term query disables numerical/alphanumeric typos so ce130 2611 stays exact.
        $coursecode = $this->call('candidate_params', [(object)['q' => 'ce130 2611'], null, ['core_course-course']]);
        $this->assertFalse($coursecode['enable_typos_for_numerical_tokens']);
        $this->assertFalse($coursecode['enable_typos_for_alpha_numerical_tokens']);
        $this->assertSame(1, $coursecode['typo_tokens_threshold']);

        // Single-word query keeps a small max_candidates=16 for short course-code prefix matching.
        $single = $this->call('candidate_params', [(object)['q' => 'CU10'], null, ['mod_page-activity']]);
        $this->assertSame(16, $single['max_candidates']);
        $this->assertSame(2, $single['num_typos']);

        // Numeric query forces exact matching (num_typos=0, typo_tokens_threshold=0) and high prefix candidates.
        $numeric = $this->call('candidate_params', [(object)['q' => '9999'], null, ['core_user-user']]);
        $this->assertSame(0, $numeric['num_typos']);
        $this->assertSame(0, $numeric['typo_tokens_threshold']);
        $this->assertSame(200, $numeric['max_candidates']);

        // Admin overrides are respected.
        set_config('numtypos', 1, 'search_typesense');
        set_config('minlen1typo', 5, 'search_typesense');
        set_config('minlen2typo', 8, 'search_typesense');
        set_config('typotokensthreshold', 25, 'search_typesense');
        $custom = $this->call('candidate_params', [(object)['q' => 'assignment'], null, ['mod_assign-activity']]);
        $this->assertSame(1, $custom['num_typos']);
        $this->assertSame(5, $custom['min_len_1typo']);
        $this->assertSame(8, $custom['min_len_2typo']);
        $this->assertSame(25, $custom['typo_tokens_threshold']);
    }

    /**
     * Relaxed fallback parameters, eligibility gates, and long-query minimum token-coverage rules.
     *
     * @return void
     */
    public function test_relaxed_params_and_fallback_eligibility(): void {
        $this->resetAfterTest();
        $started = microtime(true);

        $base = ['q' => 'connected accounts', 'drop_tokens_threshold' => 0, 'typo_tokens_threshold' => 1, 'page' => 2];
        $relaxed = $this->call('relaxed_params', [$base, $started]);
        $this->assertSame(1, $relaxed['drop_tokens_threshold']);
        $this->assertSame('both_sides:3', $relaxed['drop_tokens_mode']);
        $this->assertSame(100, $relaxed['typo_tokens_threshold']);
        $this->assertFalse($relaxed['enable_typos_for_numerical_tokens']);
        $this->assertFalse($relaxed['enable_typos_for_alpha_numerical_tokens']);
        $this->assertArrayNotHasKey('page', $relaxed);
        $this->assertGreaterThanOrEqual(250, $relaxed['search_cutoff_ms']);
        $this->assertLessThanOrEqual(2000, $relaxed['search_cutoff_ms']);

        // Only multi-word, non-numeric, relevance-sorted queries run relaxed fallback; single-word and numeric skip.
        $this->assertTrue($this->call('should_run_relaxed_fallback', [['q' => 'connected accounts'], false, $started]));
        $this->assertFalse($this->call('should_run_relaxed_fallback', [['q' => 'assignment'], false, $started]));
        $this->assertFalse($this->call('should_run_relaxed_fallback', [['q' => '9999'], false, $started]));
        $this->assertFalse($this->call('should_run_relaxed_fallback', [['q' => 'ce130 2611'], false, $started]));
        $this->assertFalse($this->call('should_run_relaxed_fallback', [['q' => 'ce 130 2611'], false, $started]));
        $this->assertTrue($this->call('should_run_relaxed_fallback', [['q' => 'week 3 lecture'], false, $started]));
        $this->assertFalse($this->call('should_run_relaxed_fallback', [['q' => 'where do i find my'], false, $started]));
        $this->assertFalse($this->call('should_run_relaxed_fallback', [['q' => '*'], false, $started]));
        $this->assertFalse($this->call('should_run_relaxed_fallback', [['q' => 'connected accounts'], true, $started]));
        $this->assertFalse($this->call(
            'should_run_relaxed_fallback',
            [['q' => 'connected accounts', 'sort_by' => 'modified:desc'], false, $started]
        ));

        $engine = new candidate_engine();
        $this->assertTrue($engine->can_relax_query((object)['q' => 'connected accounts']));
        $this->assertFalse($engine->can_relax_query((object)['q' => 'assignment']));
        $this->assertFalse($engine->can_relax_query((object)['q' => '9999']));
        $this->assertFalse($engine->can_relax_query((object)['q' => 'ce130 2611']));
        $this->assertFalse($engine->can_relax_query((object)['q' => 'ce 130 2611']));
        $this->assertTrue($engine->can_relax_query((object)['q' => 'week 3 lecture']));
        $this->assertFalse($engine->can_relax_query((object)['q' => 'where do i find my']));
        $this->assertFalse($engine->can_relax_query((object)['q' => 'connected accounts', 'order' => 'datedesc']));

        // Relaxed coverage gates: 2-4 word queries accept 1 match; 5+ word questions require >= half non-stopwords.
        $this->assertSame(1, $this->call('relaxed_min_tokens_matched', ['connected accounts']));
        $this->assertSame(1, $this->call('relaxed_min_tokens_matched', ['resource collection alpha']));
        $this->assertSame(2, $this->call('relaxed_min_tokens_matched', ['where do i find my grades for week 3']));
        $this->assertSame(3, $this->call('relaxed_min_tokens_matched', ['submit written assignment grades week module']));
        $this->assertSame('grades week 3', $this->call('strip_relaxed_stopwords', ['where do i find my grades for week 3']));
        $this->assertSame(2, $this->call('relaxed_min_tokens_matched', ['where do i find my grades for week 3']));
        $this->assertSame(0, $this->call('count_meaningful_tokens', ['where do i']));

        set_config('relaxedfallback', 0, 'search_typesense');
        $this->assertFalse($this->call('should_run_relaxed_fallback', [['q' => 'connected accounts'], false, $started]));
        $this->assertFalse($engine->can_relax_query((object)['q' => 'connected accounts']));
    }

    /**
     * Collection schema enables Snowball stemming on content text fields by default and detects server support.
     *
     * @return void
     */
    public function test_schema_fields_stemming(): void {
        $this->resetAfterTest();
        $fields = $this->call('get_schema_fields', []);
        $by = array_column($fields, null, 'name');

        foreach (['title', 'content', 'description1', 'description2'] as $name) {
            $this->assertTrue(!empty($by[$name]['stem']), "Expected stem=true on {$name}");
        }
        $this->assertArrayNotHasKey('stem', $by['useridentity']);
        $this->assertArrayNotHasKey('stem', $by['id']);
        $this->assertArrayNotHasKey('stem', $by['docdata']);

        $this->assertTrue(engine::schema_has_stemming(['fields' => $fields]));
        $this->assertFalse(engine::schema_has_stemming(['fields' => [
            ['name' => 'title', 'type' => 'string', 'stem' => false],
            ['name' => 'content', 'type' => 'string'],
        ]]));
        $this->assertTrue(engine::server_supports_stemming('30.2'));
        $this->assertTrue(engine::server_supports_stemming('28.0'));
        $this->assertFalse(engine::server_supports_stemming('27.1'));

        set_config('stemming', 0, 'search_typesense');
        $nostem = array_column($this->call('get_schema_fields', []), null, 'name');
        $this->assertArrayNotHasKey('stem', $nostem['title']);
    }

    /**
     * search_page() keeps strict matching when hits exist, supports relaxed-only mode without re-running strict,
     * honors shared deadlines, skips numeric/single-word fallback, and filters low-coverage relaxed hits.
     *
     * @return void
     */
    public function test_search_page_relaxed_fallback_behavior(): void {
        global $CFG;
        require_once($CFG->dirroot . '/search/engine/typesense/tests/fixtures/mock_search_area.php');
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('host', 'typesense.test', 'search_typesense');
        set_config('port', '8108', 'search_typesense');
        set_config('apikey', 'test-key', 'search_typesense');

        $course = $this->getDataGenerator()->create_course();
        $coursecontext = \context_course::instance($course->id);

        $makerecord = static function (string $id, string $title, ?int $tokensmatched = null) use ($course, $coursecontext): array {
            $docdata = [
                'id' => $id,
                'areaid' => 'mod_page-activity',
                'itemid' => 101,
                'courseid' => (int)$course->id,
                'contextid' => (int)$coursecontext->id,
                'owneruserid' => 0,
                'title' => $title,
                'content' => 'Sample content',
                'modified' => 1700000000,
                'type' => \core_search\manager::TYPE_TEXT,
            ];
            $hit = [
                'document' => [
                    'id' => $id,
                    'areaid' => 'mod_page-activity',
                    'courseid' => (int)$course->id,
                    'contextid' => (int)$coursecontext->id,
                    'owneruserid' => 0,
                    'modified' => 1700000000,
                    'title' => $title,
                    'docdata' => json_encode($docdata),
                ],
            ];
            if ($tokensmatched !== null) {
                $hit['text_match_info'] = ['tokens_matched' => $tokensmatched];
            }
            return $hit;
        };

        $stubclient = new class ('typesense.test', 8108, 'http', 'test-key', true) extends client {
            /** @var array[] Recorded search parameter payloads. */
            public array $calls = [];

            /** @var array Canned responses indexed by drop_tokens_threshold (0 or 1). */
            public array $responsesbydrop = [];

            /**
             * Return canned response and record query parameters.
             *
             * @param string $collection Collection name.
             * @param array $params Search parameters.
             * @return array
             */
            public function search($collection, array $params) {
                $this->calls[] = $params;
                $drop = (int)($params['drop_tokens_threshold'] ?? 1);
                return $this->responsesbydrop[$drop] ?? ['hits' => [], 'found' => 0];
            }
        };

        $stubarea = new \search_typesense\search\mock_search_area();

        $engine = new class ($stubclient, $stubarea) extends candidate_engine {
            /** @var client */
            private client $stubclient;

            /** @var \core_search\base */
            private \core_search\base $stubarea;

            /** @var \stdClass[] Parameter filters observed by the test. */
            public array $paramfilters = [];

            /**
             * Constructor.
             *
             * @param client $stubclient Mock client.
             * @param \core_search\base $stubarea Mock search area.
             */
            public function __construct(client $stubclient, \core_search\base $stubarea) {
                parent::__construct();
                $this->stubclient = $stubclient;
                $this->stubarea = $stubarea;
            }

            /**
             * Return mock client.
             *
             * @return client
             */
            protected function get_client() {
                return $this->stubclient;
            }

            /**
             * Record parameter filters to verify relaxed pagination skips Pro extensions.
             *
             * @param \stdClass $filters Search filters.
             * @param array|null $scope Resolved course restriction.
             * @param string[] $areas Enabled/requested areas.
             * @return array
             */
            protected function candidate_params(\stdClass $filters, ?array $scope, array $areas): array {
                $this->paramfilters[] = $filters;
                return parent::candidate_params($filters, $scope, $areas);
            }

            /**
             * Return mock area for mod_page-activity.
             *
             * @param string $areaid Area ID.
             * @param bool $enabledonly Enabled only.
             * @return \core_search\base|false
             */
            protected function get_search_area($areaid, $enabledonly = false) {
                return $areaid === 'mod_page-activity' ? $this->stubarea : false;
            }

            /**
             * Skip Video Time priority lookup in isolated unit test.
             *
             * @param array $areas Areas.
             * @return array
             */
            protected function priority_videotime_areas(array $areas): array {
                return [];
            }
        };

        $filters = (object)[
            'q' => 'connected accounts',
            'areaids' => ['mod_page-activity'],
            'scope' => 'all',
            'scopecourseids' => null,
        ];

        // Case 1: Strict pass returns results -> fallback is NOT invoked.
        $stubclient->calls = [];
        $stubclient->responsesbydrop = [
            0 => ['hits' => [$makerecord('mod_page-activity-101', 'Connected Accounts')], 'found' => 1],
            1 => ['hits' => [$makerecord('mod_page-activity-102', 'Fallback Doc')], 'found' => 1],
        ];
        $res1 = $engine->search_page($filters, 0);
        $this->assertCount(1, $res1->results);
        $this->assertFalse($res1->relaxed);
        $this->assertCount(1, $stubclient->calls);
        $this->assertSame(0, $stubclient->calls[0]['drop_tokens_threshold']);

        // Case 2: Strict pass returns 0 hits -> relaxed fallback runs once and returns hits with relaxed=true.
        $stubclient->calls = [];
        $engine->paramfilters = [];
        $stubclient->responsesbydrop = [
            0 => ['hits' => [], 'found' => 0],
            1 => ['hits' => [$makerecord('mod_page-activity-103', 'Connecting Accounts', 1)], 'found' => 1],
        ];
        $res2 = $engine->search_page($filters, 0);
        $this->assertCount(1, $res2->results);
        $this->assertTrue($res2->relaxed);
        $this->assertCount(2, $stubclient->calls);
        $this->assertSame(0, $stubclient->calls[0]['drop_tokens_threshold']);
        $this->assertSame(1, $stubclient->calls[1]['drop_tokens_threshold']);
        $this->assertSame('both_sides:3', $stubclient->calls[1]['drop_tokens_mode']);
        $this->assertTrue(!empty($engine->paramfilters[1]->skipproextend));
        $this->assertArrayNotHasKey('vector_query', $stubclient->calls[1]);

        // Case 3: Relaxed-only mode runs ONLY the single relaxed call without repeating strict pass.
        $stubclient->calls = [];
        $res3 = $engine->search_page($filters, 0, true, null, true);
        $this->assertCount(1, $res3->results);
        $this->assertTrue($res3->relaxed);
        $this->assertCount(1, $stubclient->calls);
        $this->assertSame(1, $stubclient->calls[0]['drop_tokens_threshold']);

        // Case 4: Expired shared deadline prevents backend calls and marks limited=true.
        $stubclient->calls = [];
        $res4 = $engine->search_page($filters, 0, true, microtime(true) - 1.0, false);
        $this->assertCount(0, $res4->results);
        $this->assertTrue($res4->limited);
        $this->assertCount(0, $stubclient->calls);

        // Case 5: Numeric and single-word misses stay strictly exact (1 call only, no fallback).
        $stubclient->calls = [];
        $stubclient->responsesbydrop = [0 => ['hits' => [], 'found' => 0], 1 => ['hits' => [], 'found' => 0]];
        $numfilters = clone $filters;
        $numfilters->q = '9999';
        $res5 = $engine->search_page($numfilters, 0);
        $this->assertCount(0, $res5->results);
        $this->assertFalse($res5->relaxed);
        $this->assertCount(1, $stubclient->calls);
        $this->assertSame(0, $stubclient->calls[0]['num_typos']);

        $stubclient->calls = [];
        $singlefilters = clone $filters;
        $singlefilters->q = 'singlewordmiss';
        $res6 = $engine->search_page($singlefilters, 0);
        $this->assertCount(0, $res6->results);
        $this->assertCount(1, $stubclient->calls);

        $stubclient->calls = [];
        $codefilters = clone $filters;
        $codefilters->q = 'ce130 2611';
        $stubclient->responsesbydrop = [
            0 => ['hits' => [], 'found' => 0],
            1 => ['hits' => [$makerecord('mod_page-activity-106', 'Unrelated Course', 1)], 'found' => 1],
        ];
        $rescode = $engine->search_page($codefilters, 0);
        $this->assertCount(0, $rescode->results);
        $this->assertCount(1, $stubclient->calls);

        $stubclient->calls = [];
        $longnumericfilters = clone $filters;
        $longnumericfilters->q = 'ce 130 2611';
        $stubclient->responsesbydrop = [
            0 => ['hits' => [], 'found' => 0],
            1 => ['hits' => [$makerecord('mod_page-activity-109', 'Term 2611', 1)], 'found' => 1],
        ];
        $reslongnumeric = $engine->search_page($longnumericfilters, 0);
        $this->assertCount(0, $reslongnumeric->results);
        $this->assertCount(1, $stubclient->calls);

        // Case 6: Long 5+ word relaxed query filters out low tokens_matched noise hits.
        $stubclient->calls = [];
        $longfilters = clone $filters;
        $longfilters->q = 'where do i find my grades for week 3';
        $stubclient->responsesbydrop = [
            0 => ['hits' => [], 'found' => 0],
            1 => [
                'hits' => [
                    $makerecord('mod_page-activity-107', 'Missing Match Data'),
                    $makerecord('mod_page-activity-104', 'Week 3 Only', 1),
                    $makerecord('mod_page-activity-105', 'Week 3 Grades Guide', 3),
                ],
                'found' => 2,
            ],
        ];
        $res7 = $engine->search_page($longfilters, 0);
        $this->assertCount(1, $res7->results);
        $this->assertSame('Week 3 Grades Guide', $res7->results[0]->get('title'));
        $this->assertSame('grades week 3', $stubclient->calls[1]['q']);

        $stubclient->calls = [];
        $engine->paramfilters = [];
        $stubclient->responsesbydrop = [
            0 => ['hits' => [], 'found' => 0],
            1 => ['hits' => [$makerecord('mod_page-activity-108', 'Connecting Accounts', 1)], 'found' => 1],
        ];
        $engine->search_page($filters, 1);
        $this->assertCount(2, $stubclient->calls);
        $this->assertTrue(!empty($engine->paramfilters[1]->skipproextend));
        $this->assertArrayNotHasKey('vector_query', $stubclient->calls[1]);
    }

    /**
     * Keep candidate_params() strictly 3-parameter so released local_typesensepro subclasses stay compatible.
     *
     * Released local_typesensepro v1.1.15 overrides candidate_params(\stdClass $filters, ?array $scope, array $areas)
     * with three parameters; expanding the parent signature causes a PHP fatal declaration error on sites that
     * upgrade search_typesense before local_typesensepro.
     *
     * @return void
     */
    public function test_candidate_params_signature_backwards_compatibility(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $method = new \ReflectionMethod(candidate_engine::class, 'candidate_params');
        $this->assertSame(3, $method->getNumberOfParameters());
        $this->assertSame(3, $method->getNumberOfRequiredParameters());

        // Mimic released local_typesensepro subclass overriding the 3-parameter signature.
        $subclass = new class extends candidate_engine {
            /**
             * Delegate with the 3-parameter signature used by Pro subclasses.
             *
             * @param \stdClass $filters Search filters.
             * @param array|null $scope Course restriction.
             * @param array $areas Search areas.
             * @return array
             */
            protected function candidate_params(\stdClass $filters, ?array $scope, array $areas): array {
                $localfilters = clone $filters;
                $localfilters->skipproextend = true;
                return parent::candidate_params($localfilters, $scope, $areas);
            }
        };
        $ref = new \ReflectionMethod($subclass, 'candidate_params');
        $ref->setAccessible(true);
        $params = $ref->invoke(
            $subclass,
            (object)['q' => 'connected accounts'],
            null,
            ['mod_page-activity']
        );
        $this->assertSame('connected accounts', $params['q']);
        $this->assertSame(0, $params['drop_tokens_threshold']);
    }
}
