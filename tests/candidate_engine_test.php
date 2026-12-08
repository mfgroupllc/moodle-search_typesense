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
     * and forces exact matching for numeric ID queries.
     *
     * @return void
     */
    public function test_candidate_params_defaults_and_numeric_exactness(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        // Multi-word query: drop_tokens_threshold=0, typo defaults, no max_candidates=200 explosion.
        $multi = $this->call('candidate_params', [(object)['q' => 'clarified guidelines'], null, ['mod_page-activity']]);
        $this->assertSame(0, $multi['drop_tokens_threshold']);
        $this->assertSame(2, $multi['num_typos']);
        $this->assertSame(4, $multi['min_len_1typo']);
        $this->assertSame(7, $multi['min_len_2typo']);
        $this->assertSame(10, $multi['typo_tokens_threshold']);
        $this->assertSame(2500, $multi['search_cutoff_ms']);
        $this->assertArrayNotHasKey('max_candidates', $multi);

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
     * Relaxed fallback parameters and eligibility gates respect settings, numeric queries, and budgets.
     *
     * @return void
     */
    public function test_relaxed_params_and_fallback_eligibility(): void {
        $this->resetAfterTest();
        $started = microtime(true);

        $base = ['q' => 'clarified guidelines', 'drop_tokens_threshold' => 0, 'typo_tokens_threshold' => 10, 'page' => 2];
        $relaxed = $this->call('relaxed_params', [$base, $started]);
        $this->assertSame(1, $relaxed['drop_tokens_threshold']);
        $this->assertSame('both_sides:3', $relaxed['drop_tokens_mode']);
        $this->assertSame(100, $relaxed['typo_tokens_threshold']);
        $this->assertArrayNotHasKey('page', $relaxed);
        $this->assertGreaterThanOrEqual(250, $relaxed['search_cutoff_ms']);
        $this->assertLessThanOrEqual(2000, $relaxed['search_cutoff_ms']);

        // Eligibility checks.
        $this->assertTrue($this->call('should_run_relaxed_fallback', [['q' => 'clarified guidelines'], false, $started]));
        $this->assertTrue($this->call('should_run_relaxed_fallback', [['q' => 'assignment'], false, $started]));
        $this->assertFalse($this->call('should_run_relaxed_fallback', [['q' => '9999'], false, $started]));
        $this->assertFalse($this->call('should_run_relaxed_fallback', [['q' => '*'], false, $started]));
        $this->assertFalse($this->call('should_run_relaxed_fallback', [['q' => 'clarified guidelines'], true, $started]));

        set_config('relaxedfallback', 0, 'search_typesense');
        $this->assertFalse($this->call('should_run_relaxed_fallback', [['q' => 'clarified guidelines'], false, $started]));
    }

    /**
     * Collection schema enables Snowball stemming on content text fields by default and detects it on live schemas.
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

        set_config('stemming', 0, 'search_typesense');
        $nostem = array_column($this->call('get_schema_fields', []), null, 'name');
        $this->assertArrayNotHasKey('stem', $nostem['title']);
    }

    /**
     * search_page() keeps strict all-words matching when hits exist and runs relaxed fallback only on zero results.
     *
     * @return void
     */
    public function test_search_page_relaxed_fallback_behavior(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('host', 'typesense.test', 'search_typesense');
        set_config('port', '8108', 'search_typesense');
        set_config('apikey', 'test-key', 'search_typesense');

        $course = $this->getDataGenerator()->create_course();
        $coursecontext = \context_course::instance($course->id);

        $makerecord = static function (string $id, string $title) use ($course, $coursecontext): array {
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
            return [
                'document' => [
                    'id' => $id,
                    'areaid' => 'mod_page-activity',
                    'courseid' => (int)$course->id,
                    'contextid' => (int)$coursecontext->id,
                    'owneruserid' => 0,
                    'title' => $title,
                    'docdata' => json_encode($docdata),
                ],
            ];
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

        $stubarea = new class extends \core_search\base {
            /** @var string Component name. */
            protected $componentname = 'mod_page';

            /** @var string Area name. */
            protected $areaname = 'activity';

            /**
             * Grant access to test items.
             *
             * @param int $id Item ID.
             * @return int
             */
            public function check_access($id) {
                return \core_search\manager::ACCESS_GRANTED;
            }

            /**
             * Return dummy document URL.
             *
             * @param \core_search\document $doc Document.
             * @return \moodle_url
             */
            public function get_doc_url(\core_search\document $doc) {
                return new \moodle_url('/mod/page/view.php', ['id' => 1]);
            }

            /**
             * Return dummy context URL.
             *
             * @param \core_search\document $doc Document.
             * @return \moodle_url
             */
            public function get_context_url(\core_search\document $doc) {
                return new \moodle_url('/mod/page/view.php', ['id' => 1]);
            }

            /**
             * Unused stub for recordset.
             *
             * @param int $modifiedfrom Timestamp.
             * @param \context|null $context Optional context.
             * @return \moodle_recordset|null
             */
            public function get_document_recordset($modifiedfrom = 0, ?\context $context = null) {
                return null;
            }

            /**
             * Unused stub for document building.
             *
             * @param \stdClass $record Record.
             * @param array $options Options.
             * @return \core_search\document|false
             */
            public function get_document($record, $options = []) {
                return false;
            }
        };

        $engine = new class ($stubclient, $stubarea) extends candidate_engine {
            /** @var client */
            private client $stubclient;

            /** @var \core_search\base */
            private \core_search\base $stubarea;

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
            'q' => 'clarified guidelines',
            'areaids' => ['mod_page-activity'],
            'scope' => 'all',
            'scopecourseids' => null,
        ];

        // Case 1: Strict pass returns results -> fallback is NOT invoked.
        $stubclient->calls = [];
        $stubclient->responsesbydrop = [
            0 => ['hits' => [$makerecord('mod_page-activity-101', 'Clarified Guidelines')], 'found' => 1],
            1 => ['hits' => [$makerecord('mod_page-activity-102', 'Fallback Doc')], 'found' => 1],
        ];
        $res1 = $engine->search_page($filters, 0);
        $this->assertCount(1, $res1->results);
        $this->assertFalse($res1->relaxed);
        $this->assertCount(1, $stubclient->calls);
        $this->assertSame(0, $stubclient->calls[0]['drop_tokens_threshold']);

        // Case 2: Strict pass returns 0 hits -> relaxed fallback runs once and returns hits with relaxed=true.
        $stubclient->calls = [];
        $stubclient->responsesbydrop = [
            0 => ['hits' => [], 'found' => 0],
            1 => ['hits' => [$makerecord('mod_page-activity-103', 'Clarifying Guidelines')], 'found' => 1],
        ];
        $res2 = $engine->search_page($filters, 0);
        $this->assertCount(1, $res2->results);
        $this->assertTrue($res2->relaxed);
        $this->assertCount(2, $stubclient->calls);
        $this->assertSame(0, $stubclient->calls[0]['drop_tokens_threshold']);
        $this->assertSame(1, $stubclient->calls[1]['drop_tokens_threshold']);
        $this->assertSame('both_sides:3', $stubclient->calls[1]['drop_tokens_mode']);

        // Case 3: Deferred fallback (allowfallback=false) does NOT run second pass.
        $stubclient->calls = [];
        $res3 = $engine->search_page($filters, 0, false);
        $this->assertCount(0, $res3->results);
        $this->assertFalse($res3->relaxed);
        $this->assertCount(1, $stubclient->calls);

        // Case 4: Numeric lookup returns 0 hits -> stays strictly exact, no relaxed fallback.
        $stubclient->calls = [];
        $numfilters = clone $filters;
        $numfilters->q = '9999';
        $res4 = $engine->search_page($numfilters, 0);
        $this->assertCount(0, $res4->results);
        $this->assertFalse($res4->relaxed);
        $this->assertCount(1, $stubclient->calls);
        $this->assertSame(0, $stubclient->calls[0]['num_typos']);
    }
}
