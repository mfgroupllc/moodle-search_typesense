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
 * Upgrade steps for the Typesense search engine plugin.
 *
 * @package    search_typesense
 * @copyright  2026 Christopher Murad <chrismurad@mfgrpllc.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */


/**
 * Execute search_typesense upgrade steps from the given old version.
 *
 * @param int $oldversion Version number the plugin is upgrading from.
 * @return bool
 */
function xmldb_search_typesense_upgrade(int $oldversion): bool {
    if ($oldversion < 2026110800) {
        try {
            \search_typesense\course_scope::apply_inferred_categories(true);
        } catch (\Throwable $e) {
            debugging('Typesense upgrade category inference skipped: ' . $e->getMessage(), DEBUG_DEVELOPER);
        }
        upgrade_plugin_savepoint(true, 2026110800, 'search', 'typesense');
    }

    if ($oldversion < 2026110801) {
        if (get_config('search_typesense', 'userprofilefields') === false) {
            set_config(
                'userprofilefields',
                \search_typesense\user_profile_fields::FOLLOW_SHOWUSERIDENTITY,
                'search_typesense'
            );
        }
        upgrade_plugin_savepoint(true, 2026110801, 'search', 'typesense');
    }

    if ($oldversion < 2026110802) {
        if (get_config('search_typesense', 'enablevideotimetab') === false) {
            set_config('enablevideotimetab', 1, 'search_typesense');
        }
        if (get_config('search_typesense', 'videotimetablabel') === false) {
            set_config('videotimetablabel', get_string('scopevideotime', 'search_typesense'), 'search_typesense');
        }
        upgrade_plugin_savepoint(true, 2026110802, 'search', 'typesense');
    }

    if ($oldversion < 2026120800) {
        $defaults = [
            'stemming' => 1,
            'numtypos' => 2,
            'minlen1typo' => 4,
            'minlen2typo' => 7,
            'typotokensthreshold' => 1,
            'relaxedfallback' => 1,
            'droptokensmode' => 'both_sides:3',
        ];
        foreach ($defaults as $name => $default) {
            if (get_config('search_typesense', $name) === false) {
                set_config($name, $default, 'search_typesense');
            }
        }
        $tsengine = new \search_typesense\engine();
        if ($tsengine->is_installed()) {
            try {
                $client = $tsengine->create_client();
                $debug = $client->get_debug_info();
                $supportsstem = ($debug['status'] ?? '') === 'ok'
                    ? \search_typesense\engine::server_supports_stemming((string)($debug['data']['version'] ?? ''))
                    : true;
                if ($supportsstem) {
                    $colstatus = $client->get_collection_status($tsengine->get_configured_collection_name());
                    if (
                        ($colstatus['status'] ?? '') === 'ok' &&
                        !\search_typesense\engine::schema_has_stemming($colstatus['data'] ?? [])
                    ) {
                        set_config('stemming_reindex_needed', 1, 'search_typesense');
                    }
                }
            } catch (\Throwable $e) {
                debugging('Typesense upgrade stemming check skipped: ' . $e->getMessage(), DEBUG_DEVELOPER);
            }
        }
        upgrade_plugin_savepoint(true, 2026120800, 'search', 'typesense');
    }

    if ($oldversion < 2026120801) {
        if ((int)get_config('search_typesense', 'typotokensthreshold') === 10) {
            set_config('typotokensthreshold', 1, 'search_typesense');
        }
        upgrade_plugin_savepoint(true, 2026120801, 'search', 'typesense');
    }

    return true;
}
