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
 * Candidate-first Typesense search engine for the plugin controller.
 *
 * @package    search_typesense
 * @copyright  2026 Christopher Murad <chrismurad@mfgrpllc.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace search_typesense;


/**
 * Searches ranked candidates before expanding Moodle course access contexts.
 *
 * This service is used by the plugin controller, never as a replacement for
 * core's manager singleton. Unauthorized candidates stay on the server.
 *
 * @package    search_typesense
 * @copyright  2026 Christopher Murad <chrismurad@mfgrpllc.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class candidate_engine extends engine {
    /** @var string Sort order value for newest modified first. */
    public const SORT_DATE_DESC = 'datedesc';

    /** @var string Sort order value for oldest modified first. */
    public const SORT_DATE_ASC = 'dateasc';

    /** @var int Candidates requested per backend round trip. */
    protected const BATCH_SIZE = 50;

    /** @var int Maximum candidates inspected for one page request. */
    protected const MAX_CANDIDATES = 2000;

    /** @var int Cooperative time budget; an in-flight core/HTTP call cannot be interrupted. */
    protected const TIME_BUDGET = 10;

    /** @var int Backend search time cutoff in milliseconds for the strict pass. */
    protected const STRICT_CUTOFF_MS = 2500;

    /** @var int Backend search time cutoff in milliseconds for the zero-result relaxed fallback pass. */
    protected const FALLBACK_CUTOFF_MS = 2000;

    /** @var int Typo matching threshold used when retrying a zero-result query in relaxed mode. */
    protected const FALLBACK_TYPO_THRESHOLD = 100;

    /** @var string[] Common English stopwords ignored when computing relaxed-query match coverage. */
    protected const RELAXED_STOPWORDS = [
        'a', 'an', 'the', 'and', 'or', 'of', 'in', 'on', 'to', 'for', 'with',
        'is', 'are', 'was', 'were', 'be', 'do', 'does', 'did', 'i', 'my', 'me',
        'we', 'you', 'your', 'how', 'where', 'when', 'what', 'why', 'who',
        'can', 'cant', 'from', 'at', 'by', 'about', 'into', 'this', 'that',
        'find', 'get', 'see', 'need', 'help',
    ];

    /** @var access_manager Access calculations cached only for this request. */
    protected $accessmanager;

    /** @var bool|null Whether the Typesense server accepts union searches (Typesense 28+); null until tried. */
    protected static $unionsupported = null;

    /**
     * Whether this engine supports filtering by group IDs.
     *
     * @return bool
     */
    public function supports_group_filtering() {
        return true;
    }

    /**
     * Whether this engine supports filtering by user IDs.
     *
     * @return bool
     */
    public function supports_users() {
        return true;
    }

    /**
     * Return a default request deadline timestamp using TIME_BUDGET.
     *
     * @return float
     */
    public static function default_deadline(): float {
        return microtime(true) + static::TIME_BUDGET;
    }

    /**
     * Whether relaxed fallback is eligible for the given search filters (multi-word, non-numeric, relevance-sorted).
     *
     * @param \stdClass $filters Search filters.
     * @return bool
     */
    public function can_relax_query(\stdClass $filters): bool {
        if (!$this->is_relaxed_fallback_enabled()) {
            return false;
        }
        $order = (string)($filters->order ?? '');
        if ($order === self::SORT_DATE_DESC || $order === self::SORT_DATE_ASC) {
            return false;
        }
        $rawq = (string)($filters->q ?? '');
        $normq = trim((string)preg_replace('/_+/', ' ', $rawq));
        if ($normq === '' || $normq === '*' || $this->is_numeric_query($normq)) {
            return false;
        }
        return preg_match('/\s+/u', $normq) === 1 &&
            !self::has_alphanumeric_token($normq) && !self::has_long_numeric_token($normq) &&
            self::count_meaningful_tokens($normq) > 1;
    }

    /**
     * Return an authorized page, with no unverified backend result counts.
     *
     * limited means scanning stopped before enough results or proven exhaustion.
     * hasmore is true only when another authorized result was actually checked.
     *
     * @param \stdClass $filters Original search filters, plus optional scopecourseids.
     * @param int $page Zero-based result page.
     * @param bool $allowfallback Whether to retry with relaxed matching if the strict pass returns zero results.
     * @param float|null $deadline Optional shared UNIX microtime deadline across chained calls.
     * @param bool $relaxedonly When true, skip strict/priority passes and run only the relaxed fallback pass.
     * @return \stdClass Results, actualpage, totalcount, hasmore, limited and relaxed.
     */
    public function search_page(
        \stdClass $filters,
        int $page,
        bool $allowfallback = true,
        ?float $deadline = null,
        bool $relaxedonly = false
    ): \stdClass {
        require_capability('moodle/search:query', \context_system::instance());
        $started = microtime(true);
        $deadline = $deadline ?? ($started + static::TIME_BUDGET);
        // Translate shared deadline into an effective budget start compatible with prepend_priority_* helpers.
        $budgetstart = $deadline - static::TIME_BUDGET;
        $perpage = \core_search\manager::DISPLAY_RESULTS_PER_PAGE;
        $maxresults = \core_search\manager::MAX_RESULTS;
        $page = max(0, min($page, (int)ceil($maxresults / $perpage) - 1));
        $prefixlimit = min($maxresults, ($page + 1) * $perpage);
        $target = min($maxresults, $prefixlimit + 1);
        $this->accessmanager = $this->accessmanager ?? new access_manager($this);
        $enabled = user_profile_fields::filter_allowed_areas(
            array_keys(\core_search\manager::get_search_areas_list(true))
        );
        $areas = !empty($filters->areaids) ? array_values(array_intersect($enabled, (array)$filters->areaids)) : $enabled;
        $initialscope = $this->accessmanager->scope_courseids($filters);
        if (
            $areas === ['core_course-course'] && ($filters->scope ?? '') === 'current' &&
                $this->accessmanager->explicit_courseids($filters) === null
        ) {
            // When explicitly searching the Courses tab, include courses and templates across all categories.
            $filters = clone $filters;
            $filters->scopecourseids = null;
            $filters->scope = 'all';
        }
        $scope = $this->accessmanager->scope_courseids($filters);
        if ($scope === [] || !$areas) {
            return $this->page_result([], 0, false, false, false);
        }
        // The Courses tab lists courses a user may be able to join, so it is never narrowed.
        $accessible = ($areas === ['core_course-course']) ? null : $this->accessmanager->accessible_courseids();
        if ($accessible !== null) {
            // Ask the backend only for content in courses this user can open. Access is still checked per candidate.
            $filters = clone $filters;
            $filters->candidatecourseids = $accessible;
        }

        $paramfilters = $filters;
        if ($relaxedonly) {
            $paramfilters = clone $filters;
            $paramfilters->skipproextend = true;
        }
        $params = $this->candidate_params($paramfilters, $scope, $areas);
        $documents = [];
        $seen = [];

        $isrelevancesort = empty($filters->order) || $filters->order === 'relevance';
        $hasquery = trim((string)($filters->q ?? '')) !== '' && trim((string)$filters->q) !== '*';
        $videoareas = $this->priority_videotime_areas($areas);

        if ($relaxedonly) {
            if (!$this->should_run_relaxed_fallback($params, false, $budgetstart)) {
                return $this->page_result([], 0, false, microtime(true) >= $deadline, false);
            }
            if ($page === 0 && $isrelevancesort && $videoareas && $hasquery) {
                $videodocs = $this->prepend_priority_videotime(
                    $filters,
                    $scope,
                    $videoareas,
                    $seen,
                    $budgetstart,
                    min(3, $target),
                    true
                );
                if ($videodocs) {
                    $documents = array_merge($documents, $videodocs);
                }
            }
            $relaxedparams = $this->build_relaxed_params($filters, $scope, $areas, $budgetstart);
            $mintokens = $this->relaxed_min_tokens_matched((string)($filters->q ?? ''));
            $fallbackscan = $this->scan_candidates(
                $relaxedparams,
                $filters,
                $scope,
                $areas,
                $documents,
                $seen,
                $target,
                $budgetstart,
                $mintokens
            );
            $exhausted = $fallbackscan['exhausted'];
            $limited = $fallbackscan['limited'];
            $relaxed = count($documents) > 0;
        } else {
            if ($page === 0 && $isrelevancesort && in_array('core_course-course', $areas, true) && $hasquery) {
                $maxpriority = ($areas === ['core_course-course']) ? $target : min(5, $target);
                $documents = $this->prepend_priority_courses($filters, $initialscope, $seen, $budgetstart, $maxpriority);
            }
            if ($page === 0 && $isrelevancesort && $videoareas && $hasquery && count($documents) < $target) {
                $videodocs = $this->prepend_priority_videotime(
                    $filters,
                    $scope,
                    $videoareas,
                    $seen,
                    $budgetstart,
                    min(3, $target - count($documents))
                );
                if ($videodocs) {
                    $documents = array_merge($documents, $videodocs);
                }
            }
            if (
                $page === 0 && $isrelevancesort && in_array(user_profile_fields::USER_AREA_ID, $areas, true) &&
                    $hasquery && count($documents) < $target
            ) {
                $maxuserpriority = ($areas === [user_profile_fields::USER_AREA_ID])
                    ? ($target - count($documents))
                    : min(5, $target - count($documents));
                $userdocs = $this->prepend_priority_users($filters, $seen, $budgetstart, $maxuserpriority);
                if ($userdocs) {
                    $documents = array_merge($documents, $userdocs);
                }
            }

            $scan = $this->scan_candidates($params, $filters, $scope, $areas, $documents, $seen, $target, $budgetstart);
            $exhausted = $scan['exhausted'];
            $limited = $scan['limited'];
            $relaxed = false;

            if (
                $allowfallback && count($documents) === 0 && $exhausted && !$limited &&
                    $this->should_run_relaxed_fallback($params, $limited, $budgetstart)
            ) {
                $seen = [];
                if ($page === 0 && $isrelevancesort && $videoareas && $hasquery) {
                    $videodocs = $this->prepend_priority_videotime(
                        $filters,
                        $scope,
                        $videoareas,
                        $seen,
                        $budgetstart,
                        min(3, $target),
                        true
                    );
                    if ($videodocs) {
                        $documents = array_merge($documents, $videodocs);
                    }
                }
                $relaxedparams = $this->build_relaxed_params($filters, $scope, $areas, $budgetstart);
                $mintokens = $this->relaxed_min_tokens_matched((string)($filters->q ?? ''));
                $fallbackscan = $this->scan_candidates(
                    $relaxedparams,
                    $filters,
                    $scope,
                    $areas,
                    $documents,
                    $seen,
                    $target,
                    $budgetstart,
                    $mintokens
                );
                $exhausted = $fallbackscan['exhausted'];
                $limited = $fallbackscan['limited'];
                if (count($documents) > 0) {
                    $relaxed = true;
                }
            }
        }

        if (!$exhausted && count($documents) < $target) {
            $limited = true;
        }
        if ($exhausted && count($documents) <= $page * $perpage) {
            $page = max(0, (int)floor((count($documents) - 1) / $perpage));
        }
        $hasmore = count($documents) > ($page + 1) * $perpage;
        return $this->page_result($documents, $page, $hasmore, $limited, $relaxed);
    }

    /**
     * Page through backend candidate hits and verify Moodle access up to $target documents.
     *
     * @param array $params Typesense search parameters.
     * @param \stdClass $filters Search filters.
     * @param array|null $scope Resolved course restriction.
     * @param string[] $areas Enabled/requested areas.
     * @param \core_search\document[] $documents Reference to authorized document list.
     * @param array $seen Reference to seen document IDs map.
     * @param int $target Maximum authorized documents needed.
     * @param float $started Request start microtime.
     * @param int $mintokensmatched Optional minimum tokens_matched required on relaxed hits.
     * @return array{exhausted:bool, limited:bool, scanned:int}
     */
    protected function scan_candidates(
        array $params,
        \stdClass $filters,
        ?array $scope,
        array $areas,
        array &$documents,
        array &$seen,
        int $target,
        float $started,
        int $mintokensmatched = 0
    ): array {
        $scanned = 0;
        $backendpage = 1;
        $exhausted = false;
        $limited = false;

        while (count($documents) < $target && $scanned < static::MAX_CANDIDATES) {
            if (microtime(true) - $started >= static::TIME_BUDGET) {
                $limited = true;
                break;
            }
            $params['page'] = $backendpage++;
            $response = $this->backend_search($params);
            // The /multi_search endpoint can return HTTP 200 with an error inside results[0].
            if (isset($response['error']) || (isset($response['code']) && (int)$response['code'] >= 400)) {
                throw new \moodle_exception(
                    'typesense:servererror',
                    'search_typesense',
                    '',
                    (string)($response['error'] ?? 'Search failed'),
                    'HTTP ' . (int)($response['code'] ?? 500)
                );
            }
            if (!isset($response['hits']) || !is_array($response['hits']) || !isset($response['found'])) {
                throw new \moodle_exception('typesense:servererror', 'search_typesense', '', 'Invalid search response');
            }
            $hits = $response['hits'];
            $batch = [];
            $courseids = [];
            foreach ($hits as $hit) {
                if ($scanned >= static::MAX_CANDIDATES) {
                    $limited = true;
                    break;
                }
                $scanned++;
                if (
                    $mintokensmatched > 0 &&
                    (!isset($hit['text_match_info']['tokens_matched']) ||
                        (int)$hit['text_match_info']['tokens_matched'] < $mintokensmatched)
                ) {
                    continue;
                }
                $data = $this->candidate_data($hit);
                if ($data === null || isset($seen[$data['id']])) {
                    continue;
                }
                $seen[$data['id']] = true;
                if (!$this->matches_filters($data, $filters, $scope, $areas)) {
                    continue;
                }
                $batch[] = $data;
                $courseids[(int)$data['courseid']] = (int)$data['courseid'];
            }

            if ($batch) {
                $access = $this->accessmanager->candidate_access(array_values($courseids), $filters);
                foreach ($batch as $data) {
                    if (microtime(true) - $started >= static::TIME_BUDGET) {
                        $limited = true;
                        break;
                    }
                    if (!$this->context_allows($data, $access)) {
                        continue;
                    }
                    $area = $this->get_search_area($data['areaid']);
                    if (!$area) {
                        continue;
                    }
                    try {
                        $itemaccess = $area->check_access($data['itemid']);
                        if ($itemaccess === \core_search\manager::ACCESS_DELETED) {
                            try {
                                $this->delete_by_id($data['id']);
                            } catch (\Throwable $deleteerror) {
                                debugging('Typesense stale document delete failed: ' . $deleteerror->getMessage(), DEBUG_DEVELOPER);
                            }
                            continue;
                        }
                        if ($itemaccess !== \core_search\manager::ACCESS_GRANTED) {
                            continue;
                        }
                        // URLs, display metadata and snippets are created only after all checks.
                        $documents[] = $this->to_document($area, $data);
                    } catch (\dml_exception $e) {
                        // A stale/missing record never makes a candidate visible.
                        continue;
                    }
                    if (count($documents) >= $target) {
                        break;
                    }
                }
            }
            if ($limited || count($documents) >= $target) {
                break;
            }
            if (!empty($response['search_cutoff'])) {
                $limited = true;
                break;
            }
            if (count($hits) < static::BATCH_SIZE || $scanned >= (int)$response['found']) {
                $exhausted = true;
                break;
            }
        }

        return [
            'exhausted' => $exhausted,
            'limited' => $limited,
            'scanned' => $scanned,
        ];
    }

    /**
     * Build backend filters. These reduce candidates, but do not replace access checks.
     *
     * Keep this 3-parameter signature stable: released local_typesensepro subclasses override
     * candidate_params(\stdClass $filters, ?array $scope, array $areas) and PHP requires declaration
     * compatibility. Internal callers suppress pro_bridge::extend_candidate_params() via
     * $filters->skipproextend = true instead of adding parameters.
     *
     * @param \stdClass $filters Search filters (optional skipproextend property skips Pro extension).
     * @param array|null $scope Resolved course restriction.
     * @param string[] $areas Enabled/requested areas.
     * @return array
     */
    protected function candidate_params(\stdClass $filters, ?array $scope, array $areas): array {
        global $USER;
        $tick = chr(96);
        $quoted = array_map(function ($area) use ($tick) {
            // IDs originate in Moodle's enabled search areas, not arbitrary filter input.
            return $tick . str_replace($tick, '', $area) . $tick;
        }, $areas);
        $clauses = [
            'areaid:[' . implode(',', $quoted) . ']',
            '(owneruserid:0 || owneruserid:' . (int)$USER->id . ')',
        ];
        $courseclause = $this->course_clause($scope, $filters);
        if ($courseclause !== '') {
            $clauses[] = $courseclause;
        }
        foreach (['contextids' => 'contextid', 'userids' => 'userid', 'groupids' => 'groupid'] as $key => $field) {
            if (!empty($filters->{$key})) {
                $ids = access_manager::normalise_ids((array)$filters->{$key});
                // Invalid explicit filters must match nothing, not turn into unfiltered queries.
                $clauses[] = $field . ':[' . ($ids ? implode(',', $ids) : '-1') . ']';
            }
        }
        if (!empty($filters->timestart)) {
            $clauses[] = 'modified:>=' . (int)$filters->timestart;
        }
        if (!empty($filters->timeend)) {
            $clauses[] = 'modified:<=' . (int)$filters->timeend;
        }
        $rawq = (string)($filters->q ?? '');
        $normq = trim((string)preg_replace('/_+/', ' ', $rawq));
        $effectiveq = $normq !== '' ? $normq : ($rawq !== '' ? $rawq : '*');
        $iscourseonly = ($areas === ['core_course-course']);
        $queryby = $iscourseonly
            ? 'title,description2,description1,content'
            : $this->get_query_by_fields();
        $params = [
            'q' => $effectiveq,
            'query_by' => $queryby,
            'per_page' => static::BATCH_SIZE,
            'filter_by' => implode(' && ', $clauses),
        ];
        if ($effectiveq !== '*') {
            // Require all search terms to match so adding terms narrows results rather than expanding via OR fallback.
            $params['drop_tokens_threshold'] = 0;
            $params['prioritize_token_position'] = 'true';
            $params['search_cutoff_ms'] = static::STRICT_CUTOFF_MS;
            $params['enable_typos_for_numerical_tokens'] = false;
            $params['enable_typos_for_alpha_numerical_tokens'] = false;
            if ($this->is_numeric_query($effectiveq)) {
                $params['num_typos'] = 0;
                $params['typo_tokens_threshold'] = 0;
                $params['max_candidates'] = 200;
            } else {
                $params['num_typos'] = $this->get_num_typos();
                $params['min_len_1typo'] = $this->get_min_len_1typo();
                $params['min_len_2typo'] = $this->get_min_len_2typo();
                $params['typo_tokens_threshold'] = $this->get_typo_tokens_threshold();
                // Multi-word queries leave max_candidates at Typesense's default (4) to prevent trailing-token prefix fan-out.
                if (strpos($effectiveq, ' ') === false) {
                    $params['max_candidates'] = 16;
                }
            }
            if ($iscourseonly) {
                $params['query_by_weights'] = '12,10,3,1';
            }
        }
        if (($filters->order ?? '') === self::SORT_DATE_DESC) {
            $params['sort_by'] = 'modified:desc';
        } else if (($filters->order ?? '') === self::SORT_DATE_ASC) {
            $params['sort_by'] = 'modified:asc';
        }
        return !empty($filters->skipproextend) ? $params : pro_bridge::extend_candidate_params($params, $filters, $scope, $areas);
    }

    /**
     * Build relaxed fallback parameters after a strict all-words search returns zero results.
     *
     * @param array $params Strict Typesense search parameters.
     * @param float $started Request start microtime.
     * @return array
     */
    protected function relaxed_params(array $params, float $started): array {
        $relaxed = $params;
        unset($relaxed['page']);
        $relaxed['q'] = self::strip_relaxed_stopwords((string)($relaxed['q'] ?? ''));
        $relaxed['drop_tokens_threshold'] = 1;
        $relaxed['drop_tokens_mode'] = $this->get_drop_tokens_mode();
        $relaxed['typo_tokens_threshold'] = max($this->get_typo_tokens_threshold(), static::FALLBACK_TYPO_THRESHOLD);
        $relaxed['num_typos'] = $this->get_num_typos();
        $relaxed['enable_typos_for_numerical_tokens'] = false;
        $relaxed['enable_typos_for_alpha_numerical_tokens'] = false;
        $remainingms = max(250, (int)round((static::TIME_BUDGET - (microtime(true) - $started)) * 1000));
        $relaxed['search_cutoff_ms'] = min(static::FALLBACK_CUTOFF_MS, $remainingms);
        return $relaxed;
    }

    /**
     * Build relaxed parameters from core filters only, without Pro's vector query.
     *
     * @param \stdClass $filters Search filters.
     * @param array|null $scope Resolved course restriction.
     * @param string[] $areas Enabled/requested areas.
     * @param float $started Request start microtime.
     * @return array
     */
    protected function build_relaxed_params(
        \stdClass $filters,
        ?array $scope,
        array $areas,
        float $started
    ): array {
        $fallbackfilters = clone $filters;
        $fallbackfilters->skipproextend = true;
        $params = $this->candidate_params($fallbackfilters, $scope, $areas);
        return $this->relaxed_params($params, $started);
    }

    /**
     * Decide whether a zero-result strict search should retry with relaxed matching.
     *
     * Only multi-word, non-numeric, relevance-sorted queries run relaxed fallback;
     * single-word queries, numeric lookups, and date-sorted queries do not.
     *
     * @param array $params Strict Typesense search parameters.
     * @param bool $limited Whether the strict pass stopped early due to budget/cutoff.
     * @param float $started Request start microtime.
     * @return bool
     */
    protected function should_run_relaxed_fallback(array $params, bool $limited, float $started): bool {
        if (
            $limited || !$this->is_relaxed_fallback_enabled() ||
            !empty($params['sort_by']) || microtime(true) - $started >= static::TIME_BUDGET
        ) {
            return false;
        }
        $q = trim((string)($params['q'] ?? ''));
        if (
            $q === '' || $q === '*' || $this->is_numeric_query($q) || self::has_alphanumeric_token($q) ||
            self::has_long_numeric_token($q) ||
            self::count_meaningful_tokens($q) < 2
        ) {
            return false;
        }
        return preg_match('/\s+/u', $q) === 1;
    }

    /**
     * Detect mixed letter-and-number tokens such as course and term codes.
     *
     * @param string $q Query text.
     * @return bool
     */
    protected static function has_alphanumeric_token(string $q): bool {
        $tokens = preg_split('/\s+/u', trim($q), -1, PREG_SPLIT_NO_EMPTY);
        if (!$tokens) {
            return false;
        }
        foreach ($tokens as $token) {
            if (preg_match('/\p{L}/u', $token) === 1 && preg_match('/\p{N}/u', $token) === 1) {
                return true;
            }
        }
        return false;
    }

    /**
     * Detect four-or-more-digit numeric tokens that should remain exact in a mixed query.
     *
     * @param string $q Query text.
     * @return bool
     */
    protected static function has_long_numeric_token(string $q): bool {
        $tokens = preg_split('/[^\p{L}\p{N}]+/u', trim($q), -1, PREG_SPLIT_NO_EMPTY);
        if (!$tokens) {
            return false;
        }
        foreach ($tokens as $token) {
            if (preg_match('/^\p{N}{4,}$/u', $token) === 1) {
                return true;
            }
        }
        return false;
    }

    /**
     * Return normalized non-stopword tokens used by relaxed matching and its coverage checks.
     *
     * @param string $q Query text.
     * @return string[]
     */
    protected static function meaningful_query_tokens(string $q): array {
        $words = preg_split('/\s+/u', \core_text::strtolower(trim($q)), -1, PREG_SPLIT_NO_EMPTY);
        if (!$words) {
            return [];
        }
        $stop = array_fill_keys(static::RELAXED_STOPWORDS, true);
        $tokens = [];
        foreach ($words as $word) {
            $clean = trim($word, " \t\n\r\0\x0B.,?!:;\"'()");
            if ($clean !== '' && !isset($stop[$clean])) {
                $tokens[] = $clean;
            }
        }
        return $tokens;
    }

    /**
     * Remove common English stopwords before a relaxed query so Typesense coverage counts meaningful terms only.
     *
     * @param string $q Query text.
     * @return string
     */
    protected static function strip_relaxed_stopwords(string $q): string {
        return implode(' ', self::meaningful_query_tokens($q));
    }

    /**
     * Count non-stopword tokens in a query for relaxed fallback match-coverage checks.
     *
     * @param string $q Query text.
     * @return int
     */
    protected static function count_meaningful_tokens(string $q): int {
        return count(self::meaningful_query_tokens($q));
    }

    /**
     * Minimum tokens_matched required on relaxed fallback hits so long questions cannot drop down to 1 stray word.
     *
     * @param string $q Query text.
     * @return int
     */
    protected function relaxed_min_tokens_matched(string $q): int {
        $words = preg_split('/\s+/u', trim($q), -1, PREG_SPLIT_NO_EMPTY);
        if (!$words || count($words) <= 4) {
            return 1;
        }
        return max(1, (int)ceil(self::count_meaningful_tokens($q) / 2));
    }

    /**
     * Build the backend clause that narrows candidates to courses the user can open.
     *
     * Matching course titles are still found site-wide by prepend_priority_courses(), which does not use this clause.
     *
     * @param \stdClass $filters Search filters, carrying candidatecourseids when narrowing applies.
     * @return string Filter clause, or an empty string when candidates are not narrowed.
     */
    protected function accessible_clause(\stdClass $filters): string {
        if (!isset($filters->candidatecourseids) || !is_array($filters->candidatecourseids)) {
            return '';
        }
        return access_manager::courseid_filter($filters->candidatecourseids);
    }

    /**
     * Build one backend clause for the course restriction: the scope and the accessible courses, intersected.
     *
     * Sending the intersection instead of two courseid lists returns the same documents, and lets Typesense skip
     * courses the user cannot open (a large Current courses scope can hold hundreds of courses).
     *
     * @param array|null $scope Resolved course restriction, or null for none.
     * @param \stdClass $filters Search filters, carrying candidatecourseids when narrowing applies.
     * @return string Filter clause, or an empty string when there is no course restriction.
     */
    protected function course_clause(?array $scope, \stdClass $filters): string {
        $accessible = isset($filters->candidatecourseids) && is_array($filters->candidatecourseids)
            ? access_manager::normalise_ids($filters->candidatecourseids)
            : null;
        if ($scope === null && $accessible === null) {
            return '';
        }
        $ids = $scope === null ? $accessible : access_manager::normalise_ids($scope);
        if ($scope !== null && $accessible !== null) {
            $ids = array_values(array_intersect($ids, $accessible));
        }
        return access_manager::courseid_filter($ids);
    }

    /**
     * Run a candidate search, splitting the site course into its own search when it is mixed with other courses.
     *
     * The site course holds every user profile and message, so a filter that combines it with other courses is
     * several times slower than searching the two parts separately. The parts are merged by Typesense's union
     * search (Typesense 28+), which keeps the ranking and paging of a single search. Older servers get the
     * single search.
     *
     * @param array $params Typesense search parameters.
     * @return array Typesense search result.
     */
    protected function backend_search(array $params): array {
        $client = $this->get_client();
        $collection = $this->get_collection_name();
        $searches = static::$unionsupported === false ? [] : $this->split_site_course($params);
        if ($searches) {
            try {
                $response = $client->union_search(
                    $collection,
                    $searches,
                    (int)($params['page'] ?? 1),
                    (int)($params['per_page'] ?? static::BATCH_SIZE)
                );
                if (isset($response['hits'], $response['found'])) {
                    static::$unionsupported = true;
                    return $response;
                }
            } catch (\moodle_exception $e) {
                debugging('Typesense union search unavailable: ' . $e->getMessage(), DEBUG_DEVELOPER);
            }
            static::$unionsupported = false;
        }
        return $client->search($collection, $params);
    }

    /**
     * Split a search whose course clause mixes the site course with other courses into two searches.
     *
     * @param array $params Typesense search parameters.
     * @return array[] The two searches (without paging), or an empty array when no split is needed.
     */
    protected function split_site_course(array $params): array {
        $filter = (string)($params['filter_by'] ?? '');
        if (!preg_match('/courseid:\[([0-9,]+)\]/', $filter, $match)) {
            return [];
        }
        $ids = array_map('intval', explode(',', $match[1]));
        if (count($ids) < 2 || !in_array((int)SITEID, $ids, true)) {
            return [];
        }
        $others = array_values(array_diff($ids, [(int)SITEID]));
        $searches = [];
        foreach (['courseid:[' . implode(',', $others) . ']', 'courseid:' . (int)SITEID] as $clause) {
            $search = $params;
            unset($search['page'], $search['per_page']);
            $search['filter_by'] = str_replace($match[0], $clause, $filter);
            $searches[] = $search;
        }
        return $searches;
    }

    /**
     * Return the Video Time search areas whose title matches are surfaced near the top of results.
     *
     * @param string[] $areas Enabled/requested areas.
     * @return string[] Empty when Video Time results are not prioritized for this search.
     */
    protected function priority_videotime_areas(array $areas): array {
        $enabled = get_config('search_typesense', 'prioritizevideotime');
        if (($enabled !== false && !(bool)$enabled) || !course_scope::videotime_available()) {
            return [];
        }
        $videoareas = array_values(array_intersect(course_scope::videotime_areaids(), $areas));
        // When only Video Time is being searched the main scan already returns these results in order.
        return count($videoareas) === count($areas) ? [] : $videoareas;
    }

    /**
     * Surface Video Time activities whose title matches the query, after courses and before other content.
     *
     * @param \stdClass $filters Search filters.
     * @param array|null $scope Resolved course restriction.
     * @param string[] $videoareas Video Time search area IDs.
     * @param array $seen Reference to seen document IDs map.
     * @param float $started Request start microtime.
     * @param int $maxlimit Maximum priority Video Time documents to return.
     * @param bool $relaxed Whether to apply relaxed fallback matching.
     * @return \core_search\document[]
     */
    protected function prepend_priority_videotime(
        \stdClass $filters,
        ?array $scope,
        array $videoareas,
        array &$seen,
        float $started,
        int $maxlimit,
        bool $relaxed = false
    ): array {
        global $USER;
        if ($maxlimit <= 0 || !$videoareas || microtime(true) - $started >= static::TIME_BUDGET) {
            return [];
        }
        $tick = chr(96);
        $quoted = array_map(static function ($area) use ($tick) {
            return $tick . str_replace($tick, '', $area) . $tick;
        }, $videoareas);
        $clauses = [
            'areaid:[' . implode(',', $quoted) . ']',
            '(owneruserid:0 || owneruserid:' . (int)$USER->id . ')',
        ];
        $courseclause = $this->course_clause($scope, $filters);
        if ($courseclause !== '') {
            $clauses[] = $courseclause;
        }
        if (!empty($filters->timestart)) {
            $clauses[] = 'modified:>=' . (int)$filters->timestart;
        }
        if (!empty($filters->timeend)) {
            $clauses[] = 'modified:<=' . (int)$filters->timeend;
        }
        $rawq = (string)($filters->q ?? '');
        $normq = trim((string)preg_replace('/_+/', ' ', $rawq));
        $effectiveq = $normq !== '' ? $normq : $rawq;
        if ($relaxed) {
            $effectiveq = self::strip_relaxed_stopwords($effectiveq);
        }
        $params = [
            'q' => $effectiveq,
            'query_by' => 'title',
            'drop_tokens_threshold' => $relaxed ? 1 : 0,
            'prioritize_token_position' => 'true',
            'per_page' => 25,
            'page' => 1,
            'prefix' => 'true',
            'search_cutoff_ms' => 1000,
            'enable_typos_for_numerical_tokens' => false,
            'enable_typos_for_alpha_numerical_tokens' => false,
            'exclude_fields' => 'embedding',
            'filter_by' => implode(' && ', $clauses),
        ];
        if ($this->is_numeric_query($effectiveq)) {
            $params['num_typos'] = 0;
            $params['typo_tokens_threshold'] = 0;
        } else {
            $params['num_typos'] = $this->get_num_typos();
            $params['min_len_1typo'] = $this->get_min_len_1typo();
            $params['min_len_2typo'] = $this->get_min_len_2typo();
            $params['typo_tokens_threshold'] = $relaxed
                ? max($this->get_typo_tokens_threshold(), static::FALLBACK_TYPO_THRESHOLD)
                : $this->get_typo_tokens_threshold();
            if ($relaxed) {
                $params['drop_tokens_mode'] = $this->get_drop_tokens_mode();
            }
        }
        try {
            $response = $this->backend_search($params);
        } catch (\Throwable $e) {
            return [];
        }
        if (empty($response['hits']) || !is_array($response['hits'])) {
            return [];
        }

        $candidates = [];
        $courseids = [];
        $mintokensmatched = $relaxed ? $this->relaxed_min_tokens_matched($rawq) : 0;
        foreach ($response['hits'] as $hit) {
            if (
                $mintokensmatched > 0 &&
                (!isset($hit['text_match_info']['tokens_matched']) ||
                    (int)$hit['text_match_info']['tokens_matched'] < $mintokensmatched)
            ) {
                continue;
            }
            $data = $this->candidate_data($hit);
            if ($data === null || isset($seen[$data['id']])) {
                continue;
            }
            if (!$this->matches_filters($data, $filters, $scope, $videoareas)) {
                continue;
            }
            $candidates[] = $data;
            $courseids[(int)$data['courseid']] = (int)$data['courseid'];
        }
        if (!$candidates) {
            return [];
        }

        $access = $this->accessmanager->candidate_access(array_values($courseids), $filters);
        $documents = [];
        foreach ($candidates as $data) {
            if (microtime(true) - $started >= static::TIME_BUDGET) {
                break;
            }
            if (!$this->context_allows($data, $access)) {
                continue;
            }
            $area = $this->get_search_area($data['areaid']);
            if (!$area) {
                continue;
            }
            try {
                if ($area->check_access($data['itemid']) === \core_search\manager::ACCESS_GRANTED) {
                    $seen[$data['id']] = true;
                    $documents[] = $this->to_document($area, $data);
                }
            } catch (\dml_exception $e) {
                continue;
            }
            if (count($documents) >= $maxlimit) {
                break;
            }
        }
        return $documents;
    }

    /**
     * Surface matching courses and templates to the top of Page 1 across categories.
     *
     * @param \stdClass $filters Search filters.
     * @param array|null $currentscope Initial category scope course IDs.
     * @param array $seen Reference to seen document IDs map.
     * @param float $started Request start microtime.
     * @param int $maxlimit Maximum priority course documents to return.
     * @return \core_search\document[]
     */
    protected function prepend_priority_courses(
        \stdClass $filters,
        ?array $currentscope,
        array &$seen,
        float $started,
        int $maxlimit
    ): array {
        global $USER;
        if ($maxlimit <= 0 || microtime(true) - $started >= static::TIME_BUDGET) {
            return [];
        }
        $area = $this->get_search_area('core_course-course');
        if (!$area) {
            return [];
        }
        $explicitscope = $this->accessmanager->explicit_courseids($filters);
        $coursescope = $explicitscope;
        if ($explicitscope === null && ($filters->scope ?? '') === 'historical') {
            $coursescope = $currentscope;
        }
        $tick = chr(96);
        $clauses = [
            'areaid:[' . $tick . 'core_course-course' . $tick . ']',
            '(owneruserid:0 || owneruserid:' . (int)$USER->id . ')',
        ];
        if ($coursescope !== null) {
            if ($coursescope === []) {
                return [];
            }
            $clauses[] = access_manager::courseid_filter($coursescope);
        }
        if (!empty($filters->timestart)) {
            $clauses[] = 'modified:>=' . (int)$filters->timestart;
        }
        if (!empty($filters->timeend)) {
            $clauses[] = 'modified:<=' . (int)$filters->timeend;
        }
        $rawq = (string)($filters->q ?? '');
        $normq = trim((string)preg_replace('/_+/', ' ', $rawq));
        $effectiveq = $normq !== '' ? $normq : $rawq;
        $params = [
            'q' => $effectiveq,
            'query_by' => 'title,description2,description1',
            'query_by_weights' => '12,10,3',
            'drop_tokens_threshold' => 0,
            'prioritize_token_position' => 'true',
            'per_page' => 25,
            'page' => 1,
            'prefix' => 'true',
            'search_cutoff_ms' => 1500,
            'enable_typos_for_numerical_tokens' => false,
            'enable_typos_for_alpha_numerical_tokens' => false,
            'exclude_fields' => 'embedding',
            'filter_by' => implode(' && ', $clauses),
        ];
        if ($this->is_numeric_query($effectiveq)) {
            $params['num_typos'] = 0;
            $params['typo_tokens_threshold'] = 0;
        } else {
            $params['num_typos'] = $this->get_num_typos();
            $params['min_len_1typo'] = $this->get_min_len_1typo();
            $params['min_len_2typo'] = $this->get_min_len_2typo();
            $params['typo_tokens_threshold'] = $this->get_typo_tokens_threshold();
        }
        try {
            $response = $this->get_client()->search($this->get_collection_name(), $params);
        } catch (\Throwable $e) {
            return [];
        }
        if (empty($response['hits']) || !is_array($response['hits'])) {
            return [];
        }

        $coursefilters = clone $filters;
        if ($explicitscope === null && ($filters->scope ?? '') !== 'historical') {
            $coursefilters->scopecourseids = null;
            $coursefilters->scope = 'all';
        }
        $currentlookup = is_array($currentscope) ? array_fill_keys($currentscope, true) : [];
        $tier0 = [];
        $tier1 = [];
        $courseids = [];
        foreach ($response['hits'] as $hit) {
            $data = $this->candidate_data($hit);
            if ($data === null || isset($seen[$data['id']])) {
                continue;
            }
            if (!$this->matches_filters($data, $coursefilters, $coursescope, ['core_course-course'])) {
                continue;
            }
            $cid = (int)$data['courseid'];
            $courseids[$cid] = $cid;
            $haystack = ($data['title'] ?? '') . ' ' . ($data['description1'] ?? '');
            $ispriority = isset($currentlookup[$cid]) ||
                preg_match('/(?:^|[\s_\-])(template|primary|master)(?:$|[\s_\-])/i', $haystack);
            if ($ispriority) {
                $tier0[] = $data;
            } else {
                $tier1[] = $data;
            }
        }
        $ordered = array_merge($tier0, $tier1);
        if (!$ordered) {
            return [];
        }

        $access = $this->accessmanager->candidate_access(array_values($courseids), $coursefilters);
        $documents = [];
        foreach ($ordered as $data) {
            if (microtime(true) - $started >= static::TIME_BUDGET) {
                break;
            }
            if (!$this->context_allows($data, $access)) {
                continue;
            }
            try {
                $itemaccess = $area->check_access($data['itemid']);
                if ($itemaccess === \core_search\manager::ACCESS_GRANTED) {
                    $seen[$data['id']] = true;
                    $documents[] = $this->to_document($area, $data);
                }
            } catch (\dml_exception $e) {
                continue;
            }
            if (count($documents) >= $maxlimit) {
                break;
            }
        }
        return $documents;
    }

    /**
     * Surface matching user profiles (by name, ID number / student number, email, or phone) to the top of results.
     *
     * Runs an exact-prefix pass (num_typos=0, max_candidates=500) first so numeric ID prefixes like "9999" match
     * student ID numbers ("9999999998") directly without being buried under 1-typo phone numbers or forum posts,
     * and falls back to typo-tolerant matching for name searches (such as "Sam Hutchens" -> "Sam Hutchins").
     *
     * @param \stdClass $filters Search filters.
     * @param array $seen Reference to seen document IDs map.
     * @param float $started Request start microtime.
     * @param int $maxlimit Maximum priority user documents to return.
     * @return \core_search\document[]
     */
    protected function prepend_priority_users(
        \stdClass $filters,
        array &$seen,
        float $started,
        int $maxlimit
    ): array {
        global $USER;
        if ($maxlimit <= 0 || microtime(true) - $started >= static::TIME_BUDGET) {
            return [];
        }
        $area = $this->get_search_area(user_profile_fields::USER_AREA_ID);
        if (!$area) {
            return [];
        }
        $tick = chr(96);
        $clauses = [
            'areaid:[' . $tick . user_profile_fields::USER_AREA_ID . $tick . ']',
            '(owneruserid:0 || owneruserid:' . (int)$USER->id . ')',
        ];
        if (!empty($filters->timestart)) {
            $clauses[] = 'modified:>=' . (int)$filters->timestart;
        }
        if (!empty($filters->timeend)) {
            $clauses[] = 'modified:<=' . (int)$filters->timeend;
        }
        $rawq = trim((string)($filters->q ?? ''));
        $normq = trim((string)preg_replace('/_+/', ' ', $rawq));
        $effectiveq = $normq !== '' ? $normq : $rawq;
        if ($effectiveq === '' || $effectiveq === '*') {
            return [];
        }

        $plugin = !empty($this->pluginname) ? $this->pluginname : 'search_typesense';
        $canidentity = user_profile_fields::can_current_user_query_identity($plugin);
        $queryby = $canidentity
            ? 'title,useridentity,description1,description2,content'
            : 'title,description1,description2,content';
        $weights = $canidentity ? '12,12,4,4,1' : '12,4,4,1';

        $baseparams = [
            'q' => $effectiveq,
            'query_by' => $queryby,
            'query_by_weights' => $weights,
            'drop_tokens_threshold' => 0,
            'prioritize_token_position' => 'true',
            'per_page' => 20,
            'page' => 1,
            'prefix' => 'true',
            'max_candidates' => 500,
            'exclude_fields' => 'embedding',
            'filter_by' => implode(' && ', $clauses),
        ];

        $raws = [];
        $isnumeric = $this->is_numeric_query($effectiveq);
        try {
            $exactparams = $baseparams;
            $exactparams['num_typos'] = 0;
            $resp0 = $this->get_client()->search($this->get_collection_name(), $exactparams);
            if (!empty($resp0['hits']) && is_array($resp0['hits'])) {
                $raws = $resp0['hits'];
            }
            if (!$isnumeric && count($raws) < $maxlimit && $this->get_num_typos() > 0) {
                $fuzzparams = $baseparams;
                $fuzzparams['num_typos'] = $this->get_num_typos();
                $fuzzparams['min_len_1typo'] = $this->get_min_len_1typo();
                $fuzzparams['min_len_2typo'] = $this->get_min_len_2typo();
                $fuzzparams['typo_tokens_threshold'] = $this->get_typo_tokens_threshold();
                $fuzzparams['enable_typos_for_numerical_tokens'] = false;
                $fuzzparams['enable_typos_for_alpha_numerical_tokens'] = false;
                $resp1 = $this->get_client()->search($this->get_collection_name(), $fuzzparams);
                if (!empty($resp1['hits']) && is_array($resp1['hits'])) {
                    $raws = array_merge($raws, $resp1['hits']);
                }
            }
        } catch (\Throwable $e) {
            return [];
        }
        if (!$raws) {
            return [];
        }

        $userfilters = clone $filters;
        $userfilters->scopecourseids = null;
        $userfilters->scope = 'all';

        $qlower = \core_text::strtolower($effectiveq);
        $tier0 = [];
        $tier1 = [];
        foreach ($raws as $hit) {
            $data = $this->candidate_data($hit);
            if ($data === null || isset($seen[$data['id']])) {
                continue;
            }
            if (!$this->matches_filters($data, $userfilters, null, [user_profile_fields::USER_AREA_ID])) {
                continue;
            }
            $doc = $hit['document'] ?? [];
            $titlelower = \core_text::strtolower((string)($doc['title'] ?? ''));
            $identlower = \core_text::strtolower((string)($doc['useridentity'] ?? ''));
            $firstidenttoken = strtok($identlower, ' ');
            $isdirectidortitle = (strpos($titlelower, $qlower) === 0)
                || ($firstidenttoken !== false && strpos($firstidenttoken, $qlower) === 0);
            if ($isdirectidortitle) {
                $tier0[$data['id']] = $data;
            } else if (!isset($tier0[$data['id']])) {
                $tier1[$data['id']] = $data;
            }
        }
        $ordered = array_merge(array_values($tier0), array_values($tier1));
        if (!$ordered) {
            return [];
        }

        $access = $this->accessmanager->candidate_access([(int)SITEID], $userfilters);
        $documents = [];
        foreach ($ordered as $data) {
            if (microtime(true) - $started >= static::TIME_BUDGET) {
                break;
            }
            if (!$this->context_allows($data, $access)) {
                continue;
            }
            try {
                $itemaccess = $area->check_access($data['itemid']);
                if ($itemaccess === \core_search\manager::ACCESS_GRANTED) {
                    $seen[$data['id']] = true;
                    $documents[] = $this->to_document($area, $data);
                }
            } catch (\dml_exception $e) {
                continue;
            }
            if (count($documents) >= $maxlimit) {
                break;
            }
        }
        return $documents;
    }

    /**
     * Reject malformed or inconsistent indexed records before using their access metadata.
     *
     * @param array $hit Raw backend hit.
     * @return array|null
     */
    protected function candidate_data(array $hit): ?array {
        $indexed = $hit['document'] ?? [];
        $data = json_decode($indexed['docdata'] ?? '', true);
        if (!is_array($data)) {
            return null;
        }
        foreach (['id', 'areaid', 'courseid', 'contextid', 'owneruserid'] as $field) {
            if (!isset($data[$field], $indexed[$field]) || (string)$data[$field] !== (string)$indexed[$field]) {
                return null;
            }
        }
        if (
            empty($data['id']) || empty($data['areaid']) || empty($data['itemid']) ||
                (int)$data['courseid'] <= 0 || (int)$data['contextid'] <= 0
        ) {
            return null;
        }
        foreach (['userid', 'groupid', 'modified'] as $field) {
            if (isset($data[$field]) && (!isset($indexed[$field]) || (string)$data[$field] !== (string)$indexed[$field])) {
                return null;
            }
        }
        return $data;
    }

    /**
     * Apply explicit filters and document ownership again to the payload being rendered.
     *
     * @param array $data Document data.
     * @param \stdClass $filters Search filters.
     * @param array|null $scope Resolved course restriction.
     * @param string[] $areas Permitted search areas.
     * @return bool
     */
    protected function matches_filters(array $data, \stdClass $filters, ?array $scope, array $areas): bool {
        global $USER;
        if (!in_array((int)$data['owneruserid'], [0, (int)$USER->id], true) || !in_array($data['areaid'], $areas, true)) {
            return false;
        }
        if ($scope !== null && !in_array((int)$data['courseid'], $scope, true)) {
            return false;
        }
        foreach (['contextids' => 'contextid', 'userids' => 'userid', 'groupids' => 'groupid'] as $key => $field) {
            if (
                !empty($filters->{$key}) && !in_array(
                    (int)($data[$field] ?? 0),
                    access_manager::normalise_ids((array)$filters->{$key}),
                    true
                )
            ) {
                return false;
            }
        }
        if (
            (!empty($filters->timestart) && (int)($data['modified'] ?? 0) < (int)$filters->timestart) ||
                (!empty($filters->timeend) && (int)($data['modified'] ?? 0) > (int)$filters->timeend)
        ) {
            return false;
        }
        if (
            !empty($filters->title) && \core_text::strpos(
                \core_text::strtolower($data['title'] ?? ''),
                \core_text::strtolower($filters->title)
            ) === false
        ) {
            return false;
        }
        return true;
    }

    /**
     * Check the exact area/context pair and Moodle's separate-groups restrictions.
     *
     * @param array $data Document data.
     * @param \stdClass $access Core access descriptor.
     * @return bool
     */
    protected function context_allows(array $data, \stdClass $access): bool {
        if (!empty($access->everything)) {
            return true;
        }
        $areaid = $data['areaid'];
        $contextid = (int)$data['contextid'];
        if (!isset($access->usercontexts[$areaid][$contextid])) {
            return false;
        }
        if (
            isset($data['groupid']) && isset($access->separategroupscontexts[$contextid]) &&
                !isset($access->visiblegroupscontextsareas[$contextid][$areaid]) &&
                !isset($access->usergroups[(int)$data['groupid']])
        ) {
            return false;
        }
        return true;
    }

    /**
     * Format only the authorized prefix. Totalcount deliberately excludes raw backend counts.
     *
     * @param array $documents Authorized documents in rank order.
     * @param int $page Zero-based page.
     * @param bool $hasmore Whether one more authorized document was found.
     * @param bool $limited Whether the scan stopped without proving exhaustion.
     * @param bool $relaxed Whether results came from the zero-result relaxed fallback pass.
     * @return \stdClass
     */
    protected function page_result(
        array $documents,
        int $page,
        bool $hasmore,
        bool $limited,
        bool $relaxed = false
    ): \stdClass {
        $perpage = \core_search\manager::DISPLAY_RESULTS_PER_PAGE;
        $this->totalresults = count($documents);
        return (object)[
            'results' => array_slice($documents, $page * $perpage, $perpage),
            'actualpage' => $page,
            'totalcount' => count($documents),
            'hasmore' => $hasmore,
            'limited' => $limited,
            'relaxed' => $relaxed,
        ];
    }
}
