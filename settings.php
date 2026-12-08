<?php
// This file is part of Moodle - https://moodle.org/
//
// This program is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// This program is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with this program.  If not, see <https://www.gnu.org/licenses/>.

/**
 * Typesense search engine settings and administration sub-pages.
 *
 * Splits configuration into focused sub-pages under Site administration -> Plugins -> Search
 * with a shared top navigation bar (\search_typesense\admin_nav).
 *
 * @package    search_typesense
 * @copyright  2026 Christopher Murad <chrismurad@mfgrpllc.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

if (isset($ADMIN) && $ADMIN->locate('searchplugins')) {
    if (!$ADMIN->locate('search_typesense_category')) {
        $ADMIN->add(
            'searchplugins',
            new admin_category('search_typesense_category', new lang_string('pluginname', 'search_typesense'))
        );
    }
    $settings = new admin_settingpage(
        'searchtypesense',
        new lang_string('nav_connection', 'search_typesense'),
        'moodle/site:config'
    );
}

if ($ADMIN->fulltree) {
    // 1. Sub-page 1 (Main): Server Connection & Course Scopes.
    $connnav = during_initial_install() ? '' : \search_typesense\admin_nav::render('connection');
    $settings->add(new admin_setting_heading(
        'search_typesense/heading_connection',
        new lang_string('settings_connection_heading', 'search_typesense'),
        $connnav . get_string('settings_connection_heading_desc', 'search_typesense')
    ));

    $settings->add(new admin_setting_configtext(
        'search_typesense/host',
        new lang_string('host', 'search_typesense'),
        new lang_string('host_desc', 'search_typesense'),
        'localhost',
        PARAM_HOST
    ));

    $settings->add(new admin_setting_configtext(
        'search_typesense/port',
        new lang_string('port', 'search_typesense'),
        new lang_string('port_desc', 'search_typesense'),
        '8108',
        PARAM_INT
    ));

    $settings->add(new admin_setting_configselect(
        'search_typesense/protocol',
        new lang_string('protocol', 'search_typesense'),
        new lang_string('protocol_desc', 'search_typesense'),
        'https',
        ['http' => 'http', 'https' => 'https']
    ));

    $settings->add(new admin_setting_configcheckbox(
        'search_typesense/verifytls',
        new lang_string('verifytls', 'search_typesense'),
        new lang_string('verifytls_desc', 'search_typesense'),
        '0'
    ));

    $settings->add(new admin_setting_configpasswordunmask(
        'search_typesense/apikey',
        new lang_string('apikey', 'search_typesense'),
        new lang_string('apikey_desc', 'search_typesense'),
        ''
    ));

    $settings->add(new admin_setting_configtext(
        'search_typesense/collection',
        new lang_string('collection', 'search_typesense'),
        new lang_string('collection_desc', 'search_typesense'),
        'moodle',
        PARAM_ALPHANUMEXT
    ));

    $settings->add(new admin_setting_configtext(
        'search_typesense/locale',
        new lang_string('locale', 'search_typesense'),
        new lang_string('locale_desc', 'search_typesense'),
        '',
        PARAM_ALPHANUMEXT
    ));

    // 1b. Typo Tolerance & Word Matching.
    $matchingdesc = get_string('settings_matching_heading_desc', 'search_typesense');
    $stemmingon = get_config('search_typesense', 'stemming');
    if (
        !during_initial_install() &&
        ($stemmingon === false || (bool)$stemmingon) &&
        !empty(get_config('search_typesense', 'stemming_reindex_needed'))
    ) {
        $noticeargs = (object)[
            'reindexurl' => (new moodle_url('/search/engine/typesense/reindex_areas.php'))->out(false),
            'healthurl' => (new moodle_url('/search/engine/typesense/health.php'))->out(false),
        ];
        $matchingdesc .= html_writer::div(
            get_string('stemming_reindex_notice', 'search_typesense', $noticeargs),
            'alert alert-warning mt-2 mb-0'
        );
    }
    $settings->add(new admin_setting_heading(
        'search_typesense/heading_matching',
        new lang_string('settings_matching_heading', 'search_typesense'),
        $matchingdesc
    ));

    $settings->add(new admin_setting_configcheckbox(
        'search_typesense/stemming',
        new lang_string('stemming', 'search_typesense'),
        new lang_string('stemming_desc', 'search_typesense'),
        1
    ));

    $settings->add(new admin_setting_configselect(
        'search_typesense/numtypos',
        new lang_string('numtypos', 'search_typesense'),
        new lang_string('numtypos_desc', 'search_typesense'),
        '2',
        ['0' => '0', '1' => '1', '2' => '2']
    ));

    $settings->add(new admin_setting_configselect(
        'search_typesense/minlen1typo',
        new lang_string('minlen1typo', 'search_typesense'),
        new lang_string('minlen1typo_desc', 'search_typesense'),
        '4',
        ['3' => '3', '4' => '4', '5' => '5', '6' => '6']
    ));

    $settings->add(new admin_setting_configselect(
        'search_typesense/minlen2typo',
        new lang_string('minlen2typo', 'search_typesense'),
        new lang_string('minlen2typo_desc', 'search_typesense'),
        '7',
        ['6' => '6', '7' => '7', '8' => '8', '9' => '9']
    ));

    $settings->add(new admin_setting_configselect(
        'search_typesense/typotokensthreshold',
        new lang_string('typotokensthreshold', 'search_typesense'),
        new lang_string('typotokensthreshold_desc', 'search_typesense'),
        '10',
        ['1' => '1', '5' => '5', '10' => '10', '25' => '25', '100' => '100']
    ));

    $settings->add(new admin_setting_configcheckbox(
        'search_typesense/relaxedfallback',
        new lang_string('relaxedfallback', 'search_typesense'),
        new lang_string('relaxedfallback_desc', 'search_typesense'),
        1
    ));

    $settings->add(new admin_setting_configselect(
        'search_typesense/droptokensmode',
        new lang_string('droptokensmode', 'search_typesense'),
        new lang_string('droptokensmode_desc', 'search_typesense'),
        'both_sides:3',
        [
            'both_sides:3' => new lang_string('droptokensmode_both', 'search_typesense'),
            'right_to_left' => new lang_string('droptokensmode_right', 'search_typesense'),
            'left_to_right' => new lang_string('droptokensmode_left', 'search_typesense'),
        ]
    ));

    // 2. Search Performance, Course Scopes & Fast Re-index Launcher.
    $reindexurl = new moodle_url('/search/engine/typesense/reindex_areas.php');
    $inferurl = new moodle_url('/search/engine/typesense/infer_categories.php');
    $healthurl = new moodle_url('/search/engine/typesense/health.php');
    $contentsettingsurl = new moodle_url('/admin/settings.php', ['section' => 'searchtypesense_content']);
    $scopetoolbtns = html_writer::div(
        html_writer::link(
            $reindexurl,
            get_string('reindexareas_button', 'search_typesense'),
            ['class' => 'btn btn-outline-primary btn-sm mt-2 mr-2 me-2']
        ) . html_writer::link(
            $inferurl,
            get_string('infercategories_button', 'search_typesense'),
            ['class' => 'btn btn-outline-secondary btn-sm mt-2 mr-2 me-2']
        ) . html_writer::link(
            $healthurl,
            get_string('nav_health', 'search_typesense'),
            ['class' => 'btn btn-outline-secondary btn-sm mt-2 mr-2 me-2']
        ) . html_writer::link(
            $contentsettingsurl,
            get_string('nav_content', 'search_typesense'),
            ['class' => 'btn btn-outline-secondary btn-sm mt-2']
        ),
        'mb-1'
    );

    $settings->add(new admin_setting_heading(
        'search_typesense/heading_scopes',
        new lang_string('settings_scopes_heading', 'search_typesense'),
        get_string('settings_scopes_heading_desc', 'search_typesense') . $scopetoolbtns
    ));

    $settings->add(new admin_setting_configcheckbox(
        'search_typesense/candidatefirst',
        new lang_string('candidatefirst', 'search_typesense'),
        new lang_string('candidatefirst_desc', 'search_typesense'),
        0
    ));

    $settings->add(new admin_setting_configcheckbox(
        'search_typesense/narrowcandidates',
        new lang_string('narrowcandidates', 'search_typesense'),
        new lang_string('narrowcandidates_desc', 'search_typesense'),
        1
    ));

    $openaccesschoices = [];
    if (!during_initial_install()) {
        foreach (array_keys(core_component::get_plugin_list('enrol')) as $enrolname) {
            $openaccesschoices[$enrolname] = get_string('pluginname', 'enrol_' . $enrolname);
        }
        core_collator::asort($openaccesschoices);
    }
    $settings->add(new admin_setting_configmultiselect(
        'search_typesense/openaccessenrol',
        new lang_string('openaccessenrol', 'search_typesense'),
        new lang_string('openaccessenrol_desc', 'search_typesense'),
        ['guest'],
        $openaccesschoices
    ));

    $settings->add(new admin_setting_configduration(
        'search_typesense/narrowcachettl',
        new lang_string('narrowcachettl', 'search_typesense'),
        new lang_string('narrowcachettl_desc', 'search_typesense'),
        5 * MINSECS,
        MINSECS
    ));

    $inferbutton = html_writer::div(
        html_writer::link(
            $inferurl,
            get_string('infercategories_button', 'search_typesense'),
            ['class' => 'btn btn-secondary btn-sm mt-2']
        ),
        'mb-1'
    );

    $settings->add(new admin_setting_configmultiselect(
        'search_typesense/currentcategories',
        new lang_string('currentcategories', 'search_typesense'),
        get_string('currentcategories_desc', 'search_typesense') . $inferbutton,
        [],
        during_initial_install() ? [] : \core_course_category::make_categories_list()
    ));

    // Allow Typesense Pro to render a compact status card & link to its dedicated settings page.
    \search_typesense\pro_bridge::extend_settings($settings);
}

// Register focused sub-pages under Site administration -> Plugins -> Search.
if (isset($ADMIN) && $ADMIN->locate('searchplugins')) {
    if (!$ADMIN->locate('searchtypesense_content')) {
        $contentsettings = new admin_settingpage(
            'searchtypesense_content',
            new lang_string('settings_content_page', 'search_typesense'),
            'moodle/site:config'
        );

        if ($ADMIN->fulltree) {
            $contentnav = during_initial_install() ? '' : \search_typesense\admin_nav::render('content');
            $contentsettings->add(new admin_setting_heading(
                'search_typesense/heading_display',
                new lang_string('settings_display_heading', 'search_typesense'),
                $contentnav . get_string('settings_display_heading_desc', 'search_typesense')
            ));

            $contentsettings->add(new admin_setting_configcheckbox(
                'search_typesense/restrictusersearch',
                new lang_string('restrictusersearch', 'search_typesense'),
                new lang_string('restrictusersearch_desc', 'search_typesense'),
                1
            ));

            $contentsettings->add(new admin_setting_configcheckbox(
                'search_typesense/restrictunenrolledcourses',
                new lang_string('restrictunenrolledcourses', 'search_typesense'),
                new lang_string('restrictunenrolledcourses_desc', 'search_typesense'),
                1
            ));

            $contentsettings->add(new admin_setting_configmultiselect(
                'search_typesense/userprofilefields',
                new lang_string('userprofilefields', 'search_typesense'),
                new lang_string('userprofilefields_desc', 'search_typesense'),
                [\search_typesense\user_profile_fields::FOLLOW_SHOWUSERIDENTITY],
                \search_typesense\user_profile_fields::get_setting_choices()
            ));

            // Search shortcuts to the site links users already see.
            $contentsettings->add(new admin_setting_heading(
                'search_typesense/heading_shortcuts',
                new lang_string('settings_shortcuts_heading', 'search_typesense'),
                new lang_string('settings_shortcuts_heading_desc', 'search_typesense')
            ));

            $contentsettings->add(new admin_setting_configcheckbox(
                'search_typesense/shortcutsnav',
                new lang_string('shortcutsnav', 'search_typesense'),
                new lang_string('shortcutsnav_desc', 'search_typesense'),
                1
            ));

            $contentsettings->add(new \search_typesense\admin\setting_shortcuts(
                'search_typesense/shortcuts',
                new lang_string('shortcuts', 'search_typesense'),
                new lang_string('shortcuts_desc', 'search_typesense'),
                '',
                PARAM_RAW,
                '80',
                '6'
            ));

            // Attached Document & File Content Indexing.
            $contentsettings->add(new admin_setting_heading(
                'search_typesense/heading_fileindexing',
                new lang_string('settings_fileindexing_heading', 'search_typesense'),
                new lang_string('settings_fileindexing_heading_desc', 'search_typesense')
            ));

            $contentsettings->add(new admin_setting_configcheckbox(
                'search_typesense/fileindexing',
                new lang_string('fileindexing', 'search_typesense'),
                new lang_string('fileindexing_desc', 'search_typesense'),
                1
            ));

            $contentsettings->add(new admin_setting_configexecutable(
                'search_typesense/pathtopdftotext',
                new lang_string('pathtopdftotext', 'search_typesense'),
                new lang_string('pathtopdftotext_desc', 'search_typesense'),
                '/usr/bin/pdftotext'
            ));

            // Detected Integrations (Video Time).
            if (!during_initial_install() && \search_typesense\course_scope::videotime_installed()) {
                $vtareas = \search_typesense\course_scope::videotime_areaids();
                $vtstatusbadge = html_writer::tag(
                    'span',
                    get_string('videotime_detected_badge', 'search_typesense', count($vtareas)),
                    ['class' => 'badge bg-success text-white badge-success me-2 mr-2']
                );
                $vtheadingdesc = html_writer::div(
                    $vtstatusbadge . get_string('settings_videotime_heading_desc', 'search_typesense'),
                    'mb-2'
                );

                $contentsettings->add(new admin_setting_heading(
                    'search_typesense/heading_videotime',
                    new lang_string('settings_videotime_heading', 'search_typesense'),
                    $vtheadingdesc
                ));

                $contentsettings->add(new admin_setting_configcheckbox(
                    'search_typesense/enablevideotimetab',
                    new lang_string('enablevideotimetab', 'search_typesense'),
                    new lang_string('enablevideotimetab_desc', 'search_typesense'),
                    1
                ));

                $contentsettings->add(new admin_setting_configcheckbox(
                    'search_typesense/prioritizevideotime',
                    new lang_string('prioritizevideotime', 'search_typesense'),
                    new lang_string('prioritizevideotime_desc', 'search_typesense'),
                    1
                ));

                $contentsettings->add(new admin_setting_configtext(
                    'search_typesense/videotimetablabel',
                    new lang_string('videotimetablabel', 'search_typesense'),
                    new lang_string('videotimetablabel_desc', 'search_typesense'),
                    get_string('scopevideotime', 'search_typesense'),
                    PARAM_TEXT
                ));
            }
        }

        $ADMIN->add('search_typesense_category', $settings);
        $ADMIN->add('search_typesense_category', $contentsettings);
    }

    if (!$ADMIN->locate('searchtypesense_reindex')) {
        $ADMIN->add('search_typesense_category', new admin_externalpage(
            'searchtypesense_reindex',
            new lang_string('reindexareas_nav', 'search_typesense'),
            new moodle_url('/search/engine/typesense/reindex_areas.php'),
            'moodle/site:config'
        ));
    }

    if (!$ADMIN->locate('searchtypesense_infer')) {
        $ADMIN->add('search_typesense_category', new admin_externalpage(
            'searchtypesense_infer',
            new lang_string('infercategories_nav', 'search_typesense'),
            new moodle_url('/search/engine/typesense/infer_categories.php'),
            'moodle/site:config'
        ));
    }

    if (!$ADMIN->locate('searchtypesense_health')) {
        $ADMIN->add('search_typesense_category', new admin_externalpage(
            'searchtypesense_health',
            new lang_string('nav_health', 'search_typesense'),
            new moodle_url('/search/engine/typesense/health.php'),
            'moodle/site:config'
        ));
    }

    $settings = null;
}
