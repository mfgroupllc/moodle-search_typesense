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
 * Typesense search page with access checks limited to candidate results.
 *
 * @package    search_typesense
 * @copyright  2026 Christopher Murad <chrismurad@mfgrpllc.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// Global search checks $CFG->forcelogin conditionally, matching core /search/index.php.
// phpcs:ignore moodle.Files.RequireLogin.Missing
require_once(__DIR__ . '/../../../config.php');

use core_search\manager;
use search_typesense\candidate_engine;
use search_typesense\course_scope;
use search_typesense\hook_callbacks;

$page = max(0, optional_param('page', 0, PARAM_INT));
$q = optional_param('q', '', PARAM_NOTAGS);
$contextid = optional_param('context', 0, PARAM_INT);
$scope = optional_param('scope', course_scope::default_scope(), PARAM_ALPHA);
// Set by the "search only this scope" link after an automatic switch to Search everything.
$scopeonly = optional_param('scopeonly', 0, PARAM_BOOL);
// Set by the "Search exact words only" link to skip relaxed multi-word fallback.
$exactonly = optional_param('exactonly', 0, PARAM_BOOL);
$validscopes = course_scope::valid_scopes();
if (!in_array($scope, $validscopes, true)) {
    $scope = course_scope::default_scope();
}

$systemcontext = context_system::instance();
$PAGE->set_context($systemcontext);
$PAGE->set_pagelayout('standard');
$PAGE->set_title(get_string('globalsearch', 'search'));
$PAGE->set_heading(get_string('globalsearch', 'search'));
$PAGE->set_url(new moodle_url('/search/engine/typesense/query.php', ['scope' => $scope]));

if (!empty($CFG->forcelogin)) {
    require_login();
}
require_capability('moodle/search:query', $systemcontext);

if (!hook_callbacks::is_enabled()) {
    $target = new moodle_url('/search/index.php', hook_callbacks::clean_search_params());
    redirect($target);
}

$searchrenderer = $PAGE->get_renderer('search_typesense');
if (!manager::is_global_search_enabled()) {
    echo $OUTPUT->header();
    echo $searchrenderer->render_search_disabled();
    echo $OUTPUT->footer();
    exit;
}

\core\session\manager::write_close();

// Keep core's engine readiness checks and its form. Neither performs a search.
$search = manager::instance(true, true);
$engine = $search->get_engine();
$context = $systemcontext;
$coursecontext = null;
$customdata = ['searchengine' => $engine->get_plugin_name()];
if ($contextid) {
    $context = context::instance_by_id($contextid);
    $coursecontext = $context->get_course_context(false);
    if ($coursecontext) {
        $customdata['searchwithin'] = [
            '' => get_string('everywhere', 'search'),
            'course' => $coursecontext->get_context_name(),
        ];
        $customdata['withincourseid'] = $coursecontext->instanceid;
        if ($context->contextlevel != CONTEXT_COURSE) {
            $customdata['searchwithin']['context'] = $context->get_context_name();
            if ($context->contextlevel == CONTEXT_MODULE) {
                $customdata['withincmid'] = $context->instanceid;
            }
        }
    }
}
$customdata['orderoptions'] = $engine->get_supported_orders($context);
$cat = null;
if (manager::is_search_area_categories_enabled()) {
    $cat = manager::get_search_area_category_by_name(optional_param('cat', '', PARAM_NOTAGS));
    if (
        $cat && $cat->get_name() === 'core-users' &&
            !\search_typesense\user_profile_fields::can_current_user_search_users()
    ) {
        $cat = manager::get_search_area_category_by_name(manager::SEARCH_AREA_CATEGORY_ALL);
    }
    if ($cat) {
        $customdata['cat'] = $cat->get_name();
    }
}

// Keep scope in the form action so POSTs retain it without modifying Moodle's form.
$formurl = new moodle_url('/search/engine/typesense/query.php', ['scope' => $scope]);
$mform = new \core_search\output\form\search($formurl, $customdata);
$data = $mform->get_data();

// Read comma-separated URL filters when not submitted via mform.
$readids = static function (string $name, string $type): array {
    $value = optional_param($name, '', PARAM_RAW);
    return $value === '' ? [] : array_values(clean_param_array(explode(',', $value), $type));
};
if (!$data && $q !== '' && !$mform->is_submitted()) {
    $data = (object)[
        'q' => $q,
        'title' => optional_param('title', '', PARAM_NOTAGS),
        'areaids' => $readids('areaids', PARAM_ALPHANUMEXT),
        'courseids' => $readids('courseids', PARAM_INT),
        'contextids' => $readids('contextids', PARAM_INT),
        'userids' => $readids('userids', PARAM_INT),
        'groupids' => $readids('groupids', PARAM_INT),
        'timestart' => optional_param('timestart', 0, PARAM_INT),
        'timeend' => optional_param('timeend', 0, PARAM_INT),
        'mycoursesonly' => optional_param('mycoursesonly', 0, PARAM_INT),
        'order' => optional_param('order', 'relevance', PARAM_ALPHANUMEXT),
        'context' => $contextid,
        'searchwithin' => optional_param('searchwithin', '', PARAM_ALPHA),
    ];
    $mform->set_data($data);
}

$urlparams = ['scope' => $scope, 'page' => $page, 'context' => $contextid];
if ($scopeonly) {
    $urlparams['scopeonly'] = 1;
}
if ($exactonly) {
    $urlparams['exactonly'] = 1;
}
$userareaids = [];
$emptyareas = false;
if ($data) {
    if ($coursecontext && !empty($data->searchwithin)) {
        if ($data->searchwithin === 'course' || $data->searchwithin === 'context') {
            $data->courseids = [$coursecontext->instanceid];
        }
        if ($data->searchwithin === 'context') {
            $data->contextids = [$context->id];
        }
    }
    // Preserve the user's filters in links before adding the search-category restriction.
    foreach (['q', 'title', 'timestart', 'timeend', 'mycoursesonly', 'order', 'searchwithin'] as $name) {
        if (isset($data->{$name})) {
            $urlparams[$name] = $data->{$name};
        }
    }
    foreach (['areaids', 'courseids', 'contextids', 'groupids', 'userids'] as $name) {
        if (!empty($data->{$name})) {
            $urlparams[$name] = implode(',', $data->{$name});
        }
    }
    $userareaids = !empty($data->areaids) ? (array)$data->areaids : [];
    if ($scope === 'videotime') {
        $videotimeareas = course_scope::videotime_areaids();
        $data->areaids = empty($data->areaids)
            ? $videotimeareas
            : array_values(array_intersect($data->areaids, $videotimeareas));
        $emptyareas = empty($data->areaids);
    }
    $requestedareaids = !empty($data->areaids) ? (array)$data->areaids : [];
    if ($cat) {
        $categoryareas = \search_typesense\user_profile_fields::filter_allowed_areas(
            array_keys($cat->get_areas())
        );
        $data->areaids = empty($data->areaids) ? $categoryareas : array_values(array_intersect($data->areaids, $categoryareas));
        $emptyareas = empty($data->areaids);
        $data->cat = $cat->get_name();
    } else if (!empty($data->areaids)) {
        $data->areaids = \search_typesense\user_profile_fields::filter_allowed_areas((array)$data->areaids);
        $emptyareas = empty($data->areaids);
    }
    $data->context = $context;
    $data->scope = $scope;
    $data->scopecourseids = course_scope::courseids($scope);
}
if ($cat) {
    $urlparams['cat'] = $cat->get_name();
}
$url = new moodle_url('/search/engine/typesense/query.php', $urlparams);
$PAGE->set_url($url);

echo $OUTPUT->header();
\core\session\manager::write_close();

$results = null;
$searchelapsed = 0.0;
$shortcuts = [];
$switchedfrom = '';
if ($data) {
    $searchstart = microtime(true);
    $candidateengine = new candidate_engine(hook_callbacks::is_alternate_engine());
    $deadline = candidate_engine::default_deadline();
    $canrelax = !$exactonly && $candidateengine->can_relax_query($data);
    $deferfallback = ($page === 0 && $scope !== 'all' && !$scopeonly && in_array('all', $validscopes, true));
    $narrowcategory = $page === 0 && $cat && $cat->get_name() !== manager::SEARCH_AREA_CATEGORY_ALL;
    $deferrelaxedfallback = $deferfallback || $narrowcategory;
    $results = $emptyareas ? (object)[
        'results' => [], 'actualpage' => 0, 'totalcount' => 0, 'hasmore' => false, 'limited' => false, 'relaxed' => false,
    ] : $candidateengine->search_page($data, $page, $canrelax && !$deferrelaxedfallback, $deadline, false);
    if (
        empty($results->results) && $page === 0 && $scope !== 'videotime' && empty($requestedareaids) &&
            $cat && $cat->get_name() !== manager::SEARCH_AREA_CATEGORY_ALL
    ) {
        $allcat = manager::get_search_area_category_by_name(manager::SEARCH_AREA_CATEGORY_ALL);
        if ($allcat) {
            $fallbackdata = clone $data;
            $fallbackdata->areaids = \search_typesense\user_profile_fields::filter_allowed_areas(
                array_keys($allcat->get_areas())
            );
            $fallbackdata->cat = $allcat->get_name();
            $fallbackresults = $candidateengine->search_page(
                $fallbackdata,
                0,
                false,
                $deadline,
                false
            );
            if (!empty($fallbackresults->results)) {
                $results = $fallbackresults;
                $cat = $allcat;
                $data = $fallbackdata;
                $url->param('cat', $allcat->get_name());
            } else if (!empty($fallbackresults->limited)) {
                $results->limited = true;
            }
        }
    }
    $everywheredata = null;
    if (
        empty($results->results) && !$results->hasmore && empty($results->limited) &&
            $deferfallback && microtime(true) < $deadline
    ) {
        // Nothing matched strictly in the chosen scope, so check Search everything strictly before relaxing terms.
        $everywhereareas = $userareaids;
        if ($cat) {
            $categoryareas = \search_typesense\user_profile_fields::filter_allowed_areas(array_keys($cat->get_areas()));
            $everywhereareas = $everywhereareas ? array_values(array_intersect($everywhereareas, $categoryareas)) : $categoryareas;
        } else if ($everywhereareas) {
            $everywhereareas = \search_typesense\user_profile_fields::filter_allowed_areas($everywhereareas);
        }
        if (!$userareaids || $everywhereareas) {
            $everywheredata = clone $data;
            $everywheredata->areaids = $everywhereareas;
            $everywheredata->scope = 'all';
            $everywheredata->scopecourseids = course_scope::courseids('all');
            $everywhereresults = $candidateengine->search_page($everywheredata, 0, false, $deadline, false);
            if (!empty($everywhereresults->results)) {
                $switchedfrom = $scope;
                $scope = 'all';
                $data = $everywheredata;
                $results = $everywhereresults;
                $url->param('scope', 'all');
            } else if (!empty($everywhereresults->limited)) {
                $results->limited = true;
            }
        }
    }
    if (
        empty($results->results) && !$results->hasmore && empty($results->limited) &&
            $deferrelaxedfallback && $canrelax && microtime(true) < $deadline
    ) {
        // No strict match anywhere: run relaxed-only fallback in the chosen scope first, then Search everything.
        if (!$emptyareas) {
            $relaxedlocal = $candidateengine->search_page($data, 0, true, $deadline, true);
            if (!empty($relaxedlocal->results)) {
                $results = $relaxedlocal;
            } else if (!empty($relaxedlocal->limited)) {
                $results->limited = true;
            }
        }
        if (
            empty($results->results) && empty($results->limited) &&
                $everywheredata !== null && microtime(true) < $deadline
        ) {
            $relaxedeverywhere = $candidateengine->search_page($everywheredata, 0, true, $deadline, true);
            if (!empty($relaxedeverywhere->results)) {
                $switchedfrom = $scope;
                $scope = 'all';
                $data = $everywheredata;
                $results = $relaxedeverywhere;
                $url->param('scope', 'all');
            } else if (!empty($relaxedeverywhere->limited)) {
                $results->limited = true;
            }
        }
    }
    $searchelapsed = microtime(true) - $searchstart;
    if ($page === 0) {
        // Extra or missing words only count when the search found nothing, so shortcuts never crowd out results.
        $shortcuts = \search_typesense\shortcuts::for_query((string)$data->q, !$results->results && !$results->hasmore);
        $results->shortcuts = count($shortcuts);
    }
    \search_typesense\pro_bridge::record_search_telemetry($data, $scope, $results, $searchelapsed);
}

if (!empty($CFG->searchbannerenable) && !empty($CFG->searchbanner)) {
    echo $OUTPUT->notification(format_text($CFG->searchbanner, FORMAT_HTML), 'notifywarning');
}
if (count($validscopes) > 1) {
    $links = [];
    foreach ($validscopes as $linkscope) {
        $selected = $scope === $linkscope;
        $scopeurl = new moodle_url($url, ['scope' => $linkscope, 'page' => 0]);
        $pillclasses = 'search-typesense-nav-pill btn ' . ($selected
            ? 'search-typesense-nav-pill--selected btn-primary'
            : 'btn-outline-secondary');
        $attributes = ['class' => $pillclasses];
        if ($selected) {
            $attributes['aria-current'] = 'page';
        }
        $indicator = $selected
            ? html_writer::tag('span', '', ['class' => 'search-typesense-nav-pill__indicator', 'aria-hidden' => 'true'])
            : '';
        $label = html_writer::tag(
            'span',
            course_scope::scope_label($linkscope),
            ['class' => 'search-typesense-nav-pill__label']
        );
        $links[] = html_writer::link($scopeurl, $indicator . $label, $attributes);
    }
    echo html_writer::tag(
        'nav',
        implode(' ', $links),
        [
            'class' => 'search-typesense-scopes mb-3',
            'aria-label' => get_string('currentcategories', 'search_typesense'),
        ]
    );
}

$mform->display();
echo \search_typesense\pro_bridge::render_search_page_banner($data, $scope, $results, $url);
echo $searchrenderer->render_shortcuts($shortcuts);
if ($switchedfrom !== '') {
    $fromlabel = course_scope::scope_label($switchedfrom);
    $scopeonlylink = html_writer::link(
        new moodle_url($url, ['scope' => $switchedfrom, 'scopeonly' => 1, 'page' => 0]),
        get_string('scopeswitched_only', 'search_typesense', $fromlabel)
    );
    $switchednote = get_string('scopeswitched', 'search_typesense', (object)[
        'from' => $fromlabel,
        'to' => course_scope::scope_label('all'),
    ]);
    echo $OUTPUT->notification($switchednote . ' ' . $scopeonlylink, 'notifyinfo');
}
if ($results) {
    if (!empty($results->relaxed) && !empty($results->results)) {
        $exactonlylink = html_writer::link(
            new moodle_url($url, ['exactonly' => 1, 'page' => 0]),
            get_string('searchrelaxed_exactonly', 'search_typesense')
        );
        echo $OUTPUT->notification(get_string('searchrelaxed', 'search_typesense') . ' ' . $exactonlylink, 'notifyinfo');
    }
    if ($results->limited) {
        echo $OUTPUT->notification(get_string('searchlimited', 'search_typesense'), 'notifyinfo');
    } else if (!$results->results && !$results->hasmore) {
        echo $OUTPUT->notification(get_string('noresults', 'search'), 'notifymessage');
    }
    // The count is supplied by the service from checked results, never Typesense's raw hit count.
    echo $searchrenderer->render_results($results->results, $results->actualpage, $results->totalcount, $url, $cat);
    manager::trigger_search_results_viewed([
        'q' => $data->q,
        'page' => $results->actualpage,
        'title' => $data->title ?? '',
        'areaids' => $data->areaids ?? [],
        'courseids' => $data->courseids ?? [],
        'timestart' => $data->timestart ?? 0,
        'timeend' => $data->timeend ?? 0,
    ]);
}

echo $OUTPUT->footer();
