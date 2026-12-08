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
 * Strings for component 'search_typesense', language 'en'.
 *
 * @package    search_typesense
 * @copyright  2026 Christopher Murad <chrismurad@mfgrpllc.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$string['apikey'] = 'API key';
$string['apikey_desc'] = 'The Typesense API key (admin or search-only key with write access for indexing).';
$string['cachedef_accessiblecourses'] = 'Courses the current user can open, used to narrow search candidates';
$string['cachedef_openaccesscourses'] = 'Courses that can be opened without an enrollment';
$string['cachedef_shortcutlinks'] = 'Site links each user can reach through a search shortcut';
$string['candidatefirst'] = 'Search matching courses first';
$string['candidatefirst_desc'] = 'Use the Typesense search page to find candidates before checking Moodle access for their courses. Applies to browser global search. Disable to use the standard Moodle search page.';
$string['collection'] = 'Collection name';
$string['collection_desc'] = 'Name of the Typesense collection used to store Moodle documents. Use a unique name per Moodle site (for example, moodle_prod or site_a) when sharing one Typesense server across multiple Moodle instances.';
$string['currentcategories'] = 'Current course categories';
$string['currentcategories_desc'] = 'Selected categories and their active subcategories are searched first. Other courses remain available through the historical courses link. This is an administrative classification, not a change to course access. Leave empty to search everything by default.';
$string['droptokensmode'] = 'Word-dropping order on fallback';
$string['droptokensmode_both'] = 'Both ends (recommended)';
$string['droptokensmode_desc'] = 'Which words are dropped first when a multi-word search finds zero exact matches and runs the relaxed fallback pass. "Both ends" applies to queries of up to 3 words; longer queries fall back to right-to-left.';
$string['droptokensmode_left'] = 'Left to right';
$string['droptokensmode_right'] = 'Right to left';
$string['enablevideotimetab'] = 'Enable Video Time search button and tab';
$string['enablevideotimetab_desc'] = 'When enabled, adds a dedicated Video Time button to the search scope bar and a Video Time tab to the search area category bar.';
$string['fileindexing'] = 'Index attached document contents';
$string['fileindexing_desc'] = 'When enabled, Typesense extracts and indexes up to 60,000 characters of searchable text per document (30,000 characters per file) from supported files attached to Moodle activities and resources. Office documents (.docx, .pptx, .xlsx, .odt) and text/caption files (.txt, .csv, .vtt, .srt, .html) are parsed natively in PHP. PDFs use an automatic local extraction chain: pdftotext (poppler-utils), Moodle\'s configured Ghostscript path ($CFG->pathtogs), or the built-in PHP PDF stream parser.';
$string['health_active_collection'] = 'Active collection';
$string['health_activity_heading'] = 'Live API activity (last 10 seconds)';
$string['health_activity_none'] = 'No recent endpoint activity recorded in the last 10 seconds.';
$string['health_api_endpoint'] = 'Endpoint';
$string['health_api_latency'] = 'Latency (ms)';
$string['health_api_rps'] = 'Requests / sec';
$string['health_btn_refresh'] = 'Refresh status';
$string['health_btn_settings'] = 'Connection settings';
$string['health_checked_at'] = 'Checked at: {$a}';
$string['health_col_error'] = 'Unable to inspect collection: {$a}';
$string['health_collection_created'] = 'Created: {$a}';
$string['health_collection_docs'] = '{$a->docs} documents · {$a->fields} schema fields';
$string['health_collection_missing'] = 'Collection not yet created ({$a}). It will be created automatically on first index.';
$string['health_collection_stemming_off'] = 'Word stemming: disabled on live schema (rebuild required)';
$string['health_collection_stemming_on'] = 'Word stemming: enabled on live schema';
$string['health_cpu_heading'] = 'Host CPU';
$string['health_cpu_note'] = 'Cumulative system CPU utilization reported by Typesense.';
$string['health_debug_restricted'] = 'Node details hidden (API key lacks debug:list permission).';
$string['health_disk_heading'] = 'Host Disk';
$string['health_disk_usage'] = '{$a->used} of {$a->total} used';
$string['health_endpoint_label'] = 'Endpoint: {$a}';
$string['health_error_resource'] = 'Typesense node is reporting a resource limit error ({$a}). Writes and indexing may be rejected until memory or disk space is freed.';
$string['health_error_unreachable'] = 'Could not reach the Typesense server at {$a}. Verify host, port, protocol, and firewall rules.';
$string['health_heading'] = 'Typesense Server Health';
$string['health_intro'] = 'Live read-only diagnostics from the configured Typesense cluster ({$a}).';
$string['health_latency_ms'] = 'Health check latency: {$a} ms';
$string['health_mem_heading'] = 'Host Memory (RAM)';
$string['health_mem_usage'] = '{$a->used} of {$a->total} used';
$string['health_metrics_restricted'] = 'System metrics unavailable: your API key requires metrics.json:list (or an admin key) to inspect CPU, RAM, disk, and allocator statistics.';
$string['health_node_degraded'] = 'Degraded (HTTP {$a})';
$string['health_node_healthy'] = 'Healthy';
$string['health_node_status'] = 'Node health';
$string['health_node_unreachable'] = 'Unreachable';
$string['health_not_configured'] = 'Typesense connection is not configured yet. Set the host and API key in Connection & Scopes settings first.';
$string['health_overloaded_rps'] = 'Overloaded / sec: {$a}';
$string['health_page_title'] = 'Typesense Server Health';
$string['health_pending_writes'] = 'Pending write batches: {$a}';
$string['health_proc_mem_heading'] = 'Typesense Process Memory';
$string['health_proc_mem_stats'] = 'Allocated: {$a->allocated} · Active: {$a->active} · Resident: {$a->resident} · Fragmentation: {$a->fragmentation}';
$string['health_role_follower'] = 'Follower';
$string['health_role_leader'] = 'Leader';
$string['health_role_unknown'] = 'Unknown';
$string['health_server_heading'] = 'Typesense Server';
$string['health_server_role'] = 'Raft role: {$a}';
$string['health_server_version'] = 'Version {$a}';
$string['health_stats_restricted'] = 'Live request statistics unavailable: your API key requires stats.json:list (or an admin key) to inspect requests/sec and endpoint latencies.';
$string['health_total_rps'] = 'Total requests / sec: {$a}';
$string['host'] = 'Typesense host';
$string['host_desc'] = 'Hostname or IP address of the Typesense server (e.g. localhost or search.example.com).';
$string['infercategories'] = 'Detect active course categories';
$string['infercategories_applied'] = 'Updated current course categories ({$a} selected).';
$string['infercategories_apply'] = 'Apply recommended categories ({$a})';
$string['infercategories_button'] = 'Detect / Re-check active categories';
$string['infercategories_explain'] = 'Categories below were detected using upcoming or recently modified course shells (including zero-enrollment courses under development), active course start/end dates, recent student enrollments, and recent course access. Archive and test-only folders are excluded automatically.';
$string['infercategories_nav'] = 'Active Course Categories';
$string['infercategories_none'] = 'No active course categories were detected automatically.';
$string['infercategories_signals'] = 'Detection signals';
$string['infermetric_access'] = '{$a} recent accesses';
$string['infermetric_dev'] = '{$a} upcoming/in-dev';
$string['infermetric_enrols'] = '{$a} recent enrollments';
$string['inferreason_activedates'] = 'Active course start/end dates';
$string['inferreason_recentaccess'] = 'Recent course access';
$string['inferreason_recentenrolments'] = 'Recent enrollments';
$string['inferreason_rolledup'] = 'Includes active subcategories';
$string['inferreason_upcomingdev'] = 'Upcoming or in-development courses';
$string['inferstatus_recommended'] = 'Recommended';
$string['locale'] = 'Text locale';
$string['locale_desc'] = 'Locale applied to text fields, e.g. "es", "fr", "de". Controls accent/diacritic handling and typo tolerance. Leave empty for Typesense defaults.';
$string['minlen1typo'] = 'Minimum word length for 1 typo';
$string['minlen1typo_desc'] = 'Minimum number of characters a word must have before Typesense allows 1 character typo (default 4).';
$string['minlen2typo'] = 'Minimum word length for 2 typos';
$string['minlen2typo_desc'] = 'Minimum number of characters a word must have before Typesense allows 2 character typos (default 7).';
$string['narrowcachettl'] = 'Reuse a user\'s course list for';
$string['narrowcachettl_desc'] = 'How long the list of courses a user can open is reused before it is worked out again. A new enrollment can take this long to appear in that user\'s search results. Set to 0 to work it out on every search.';
$string['narrowcandidates'] = 'Search only courses the user can open';
$string['narrowcandidates_desc'] = 'When enabled, users who cannot view courses site-wide only have content requested from Typesense for the courses they are enrolled in, plus courses open through the enrollment methods selected below. This makes searches faster and stops them running out of processing budget on large sites. Matching course titles are still looked up across the whole site and the Courses tab is not narrowed. Moodle\'s access checks still run on every result. Users with site-wide course access or a role in a course category are never narrowed.';
$string['nav_analytics'] = 'Search Analytics';
$string['nav_connection'] = 'Connection & Scopes';
$string['nav_content'] = 'Content, Users & Integrations';
$string['nav_health'] = 'Server Health';
$string['nav_infer'] = 'Active Categories';
$string['nav_pro'] = 'Typesense Pro (AI & InstantSearch)';
$string['nav_reindex'] = 'Fast Area Re-index (NDJSON)';
$string['notconfigured'] = 'The Typesense search engine is not fully configured. Set the host, port and API key in the search engine settings.';
$string['numtypos'] = 'Maximum typos per word';
$string['numtypos_desc'] = 'Maximum number of character edits (insertions, deletions, substitutions, or transpositions) allowed per query word. Numeric lookups (such as ID numbers) always stay exact.';
$string['openaccessenrol'] = 'Enrollment methods that open a course without enrolling';
$string['openaccessenrol_desc'] = 'Visible courses with one of these enrollment methods enabled are treated as courses any user may be able to open, and are included when search is narrowed. Guest access is the usual choice. Add a method here if its courses are missing from search results for users who are not enrolled.';
$string['pathtopdftotext'] = 'Path to pdftotext';
$string['pathtopdftotext_desc'] = 'Optional path to the pdftotext binary (part of poppler-utils, often installed alongside Moodle\'s pdftoppm binary). If not present, Typesense automatically falls back to Moodle\'s Ghostscript binary ($CFG->pathtogs) or native PHP PDF stream extraction.';
$string['pluginname'] = 'Typesense';
$string['port'] = 'Typesense port';
$string['port_desc'] = 'Port Typesense is listening on (default 8108).';
$string['prioritizevideotime'] = 'Show matching Video Time activities near the top';
$string['prioritizevideotime_desc'] = 'When enabled, Video Time activities whose title matches the search are shown after matching courses and before other content on the first page of results.';
$string['privacy:metadata:typesense'] = 'The Typesense search engine sends indexed Moodle course, activity, attached document, and user profile content (as well as user search queries) to the configured external Typesense server to fulfill global search requests.';
$string['privacy:metadata:typesense:content'] = 'The searchable body text of the indexed Moodle item. When attached document indexing (search_typesense/fileindexing) is enabled, this also includes up to 60,000 characters of plain text extracted locally from supported files (.pdf, .docx, .pptx, .xlsx, .odt, .txt, .csv, .vtt, .srt, .html) attached to the item.';
$string['privacy:metadata:typesense:contextid'] = 'The Moodle context ID of the indexed search document.';
$string['privacy:metadata:typesense:courseid'] = 'The course ID to which the indexed search document belongs.';
$string['privacy:metadata:typesense:description1'] = 'Primary secondary text or summary description of the indexed Moodle item.';
$string['privacy:metadata:typesense:description2'] = 'Additional metadata and normalized course code tokens for the indexed Moodle item.';
$string['privacy:metadata:typesense:docdata'] = 'Serialized Moodle core_search document attributes required to reconstruct search results prior to permission checks.';
$string['privacy:metadata:typesense:groupid'] = 'The group ID associated with a group-restricted search document.';
$string['privacy:metadata:typesense:modified'] = 'The Unix timestamp when the indexed search document was last modified.';
$string['privacy:metadata:typesense:owneruserid'] = 'The ID of the user who owns a private search document.';
$string['privacy:metadata:typesense:query'] = 'The search query text submitted by a user when executing a global search.';
$string['privacy:metadata:typesense:title'] = 'The searchable title of the indexed Moodle course, activity, post, or user record.';
$string['privacy:metadata:typesense:userid'] = 'The ID of the user who authored the indexed document.';
$string['privacy:metadata:typesense:useridentity'] = 'Configured user profile fields (such as ID number, email, department, institution, or custom profile fields) indexed for role-checked user search.';
$string['protocol'] = 'Protocol';
$string['protocol_desc'] = 'Whether to connect over http or https. The CloudFormation template enables TLS on port 8108 by default, so use https.';
$string['reindexareas_bg_active_progress'] = 'Currently streaming <strong>{$a->areaid}</strong>: <strong>{$a->docs}</strong> docs indexed ({$a->records} records, {$a->batches} batches) at ~<strong>{$a->rate} docs/sec</strong>.';
$string['reindexareas_bg_active_title'] = 'Background NDJSON re-index active ({$a} ad-hoc task(s) in queue — live background updates)';
$string['reindexareas_bg_cancelled'] = 'Canceled {$a} queued background re-index task(s).';
$string['reindexareas_bg_queued_all'] = 'Queued {$a} background NDJSON re-index ad-hoc tasks. They will run automatically via Moodle cron without web server timeouts.';
$string['reindexareas_bg_queued_single'] = 'Queued background NDJSON re-index ad-hoc task for "{$a}". It will run via Moodle cron without web server timeouts.';
$string['reindexareas_btn_cancelbg'] = 'Cancel queued tasks';
$string['reindexareas_btn_fixcontexts'] = 'Repair missing context paths';
$string['reindexareas_btn_queue'] = 'Reset for scheduled cron';
$string['reindexareas_btn_queueall'] = 'Reset all for scheduled cron';
$string['reindexareas_btn_runbg'] = 'Run in Background (NDJSON)';
$string['reindexareas_btn_runbgall'] = 'Run all areas in Background (Ad-hoc Tasks)';
$string['reindexareas_btn_runnow'] = 'Run Inline';
$string['reindexareas_button'] = 'Fast Area Re-index (NDJSON)';
$string['reindexareas_col_areaid'] = 'Area ID';
$string['reindexareas_col_tsdocs'] = 'Docs in Typesense';
$string['reindexareas_completed'] = 'Fast NDJSON re-index completed for {$a->area}: indexed {$a->docs} documents from {$a->records} records across {$a->batches} batch(es) in {$a->elapsed}s ({$a->ignored} ignored).';
$string['reindexareas_completed_partial_bg'] = 'Indexed {$a->docs} documents ({$a->records} records across {$a->batches} batches) in {$a->elapsed}s for {$a->area}. Because this is a large search area, the remaining records have been automatically queued in the background (NDJSON Ad-hoc Task) to avoid web server timeouts.';
$string['reindexareas_contexts_fixed'] = 'Rebuilt all missing Moodle context paths successfully.';
$string['reindexareas_contexts_fixed_count'] = 'Context path rebuild complete: rebuilt {$a->repaired} context path(s) ({$a->before} before → {$a->after} remaining). Any remaining rows are orphaned records that Moodle\'s own context cleanup task removes.';
$string['reindexareas_desc'] = 'Re-index individual Moodle search areas directly into Typesense using Primary-Key chunked SQL joins, bulk NDJSON batches, and raised memory limits (MEMORY_HUGE). Use "Run in Background (NDJSON)" to execute via Moodle CLI cron ad-hoc tasks with zero web server / proxy timeouts.';
$string['reindexareas_missing_contexts_warn'] = 'Detected {$a} row(s) in {context} with NULL path or zero depth. This causes Moodle core\'s Gradual Re-index page to fail with a get_in_or_equal() error. Click "Repair missing context paths" below to ask Moodle to rebuild them. No records are deleted.';
$string['reindexareas_nav'] = 'Fast Area Re-index (NDJSON)';
$string['reindexareas_queued_all'] = 'Reset indexing timestamps for all {$a} enabled search areas. They will be bulk-indexed via NDJSON on the next CLI or scheduled task run.';
$string['reindexareas_queued_single'] = 'Reset indexing timestamp for "{$a}". It will be bulk-indexed via NDJSON on the next CLI or scheduled task run.';
$string['reindexareas_running'] = 'Running fast NDJSON bulk re-index for: {$a}';
$string['reindexareas_status_bgqueued'] = 'Queued (Ad-hoc Task)';
$string['reindexareas_status_pending'] = 'Queued for next bulk run';
$string['reindexareas_status_running'] = 'Running NDJSON...';
$string['reindexareas_title'] = 'Typesense Fast Area Re-index (NDJSON)';
$string['relaxedfallback'] = 'Relax multi-word queries when no exact match is found';
$string['relaxedfallback_desc'] = 'Keep strict all-words matching on the first pass so adding words narrows results. The looser retry runs only if that pass returns zero results and time remains, for relevance-sorted searches with at least two meaningful words after common stopwords (such as how, do, the, find, get, see, need, and help) are ignored. It skips queries with fewer than two meaningful words (including single-word searches), numeric ID lookups, any token mixing letters and digits (such as ce130), any purely numeric token with 4 or more digits (such as 2611 or 2026), and searches sorted by date. These queries still get the strict first pass, with configured typo tolerance and word-form stemming where applicable; numeric tokens remain exact.';
$string['restrictunenrolledcourses'] = 'Hide non-enrollable courses from student search results';
$string['restrictunenrolledcourses_desc'] = 'When enabled, students only see course results (core_course-course) for courses they are enrolled in, can already access (such as open guest or auto-enroll courses), or can actively self-enroll in. Historical and cohort-locked courses they cannot join are hidden from students while remaining searchable for staff, faculty, and managers.';
$string['restrictusersearch'] = 'Restrict User search to staff and faculty';
$string['restrictusersearch_desc'] = 'When enabled, only staff, faculty, and managers holding user-identity capabilities (moodle/site:viewuseridentity, moodle/user:viewalldetails, or moodle/user:viewhiddendetails) can search the Users directory (core_user-user). Students will not see the Users search tab or user profile results.';
$string['scopeall'] = 'Search everything';
$string['scopecurrent'] = 'Current courses';
$string['scopehistorical'] = 'Historical / other courses';
$string['scopeswitched'] = 'No results in {$a->from}, so these results are from {$a->to}.';
$string['scopeswitched_only'] = 'Search only {$a}';
$string['scopevideotime'] = 'Video Time videos';
$string['search_typesense:setting'] = 'Typesense search engine';
$string['searchinfo'] = 'Search queries';
$string['searchinfo_help'] = 'Enter keywords to search across titles, content, and descriptions. Typesense matches prefixes, tolerates minor typos, and folds accents automatically. Use the filters below to narrow results by search area, course, or modification date.';
$string['searchlimited'] = 'The search reached its processing limit. More matches may exist. Try a more specific query or course filter.';
$string['searchrelaxed'] = 'No results matched every word exactly, so the closest matches are shown.';
$string['searchrelaxed_exactonly'] = 'Search exact words only';
$string['servernotready'] = 'The Typesense server could not be reached. Check the host, port, protocol and API key.';
$string['settings_connection_heading'] = 'Server connection & index schema';
$string['settings_connection_heading_desc'] = 'Configure how Moodle connects to your Typesense instance and which collection and language locale are used for indexing.';
$string['settings_content_page'] = 'Content, Users & Integrations';
$string['settings_display_heading'] = 'Result display & user identity';
$string['settings_display_heading_desc'] = 'Control which role-checked user profile fields are indexed and displayed as badges on user search results.';
$string['settings_fileindexing_heading'] = 'Attached document & file content indexing';
$string['settings_fileindexing_heading_desc'] = 'Index text inside uploaded files (.pdf, .docx, .pptx, .xlsx, .odt, .txt, .csv, .vtt, .html) attached to course resources, forums, assignments, and books without requiring Java on your Moodle web servers.';
$string['settings_matching_heading'] = 'Typo tolerance & word matching';
$string['settings_matching_heading_desc'] = 'Configure typo tolerance, word stemming (Typesense 28+), and automatic fallback when strict searches find zero results.';
$string['settings_scopes_heading'] = 'Search performance & course scopes';
$string['settings_scopes_heading_desc'] = 'Configure candidate-first search evaluation and classify which course categories appear in the default "Current courses" scope.';
$string['settings_shortcuts_heading'] = 'Search shortcuts';
$string['settings_shortcuts_heading_desc'] = 'When a search matches the name of a link people already see on the site, such as a menu item, the search page shows that link above the results. Typesense Pro also shows it in the InstantSearch dropdown.';
$string['settings_videotime_heading'] = 'Video Time integration';
$string['settings_videotime_heading_desc'] = 'The Video Time activity module (mod_videotime) is installed on this site. You can display a dedicated Video Time filter button and result tab on the global search page.';
$string['shortcutnotfound'] = 'This shortcut is not available.';
$string['shortcuts'] = 'Shortcut list';
$string['shortcuts_desc'] = 'Extra shortcuts, one per line: <code>label | URL | extra keywords</code>. Separate keywords with commas, for example <code>Student Portal | https://portal.example.edu/ | sis, registration</code>. Use this for links that are not in the site menus, such as footer links, or to add other words people search for. Labels can use the multi-language filter.';
$string['shortcuts_footer_add'] = 'Add';
$string['shortcuts_footer_added'] = 'Added {$a} to the shortcut list. Save changes to keep it.';
$string['shortcuts_footer_desc'] = 'These links are in the footer of this page and not in the list yet. Add the ones people should be able to find by searching, then save changes.';
$string['shortcuts_footer_heading'] = 'Links in your site footer';
$string['shortcuts_footer_none'] = 'Every link in the footer of this page is already in the list.';
$string['shortcuts_heading'] = 'Go to';
$string['shortcuts_invalid'] = 'Each line needs a label and a web address separated by |. Check line(s) {$a}.';
$string['shortcutsnav'] = 'Include site menu links';
$string['shortcutsnav_desc'] = 'Match searches against the links each user sees in the main menu (including custom menu items), the user menu, and the support and policy links in the footer. Only links the user can already see are shown.';
$string['stemming'] = 'Enable word stemming';
$string['stemming_desc'] = 'Enable Snowball word stemming on indexed text fields (Typesense 28+) so different forms of the same word match (for example, "connect", "connected", and "connecting", or "submitted" and "submitting"). Existing collections require a collection rebuild (<code>cli/rebuild_collection.php</code>) for stemming to take effect; deleting the full index and re-indexing in Moodle leaves search empty or incomplete for hours on large sites.';
$string['stemming_disabled_still_active_notice'] = 'Word stemming is disabled in settings, but the live Typesense collection still has stemming enabled in its schema. Previously indexed documents will continue to match by stem until you rebuild the collection with <code>php search/engine/typesense/cli/rebuild_collection.php --execute</code> (or delete the full index under <a href="{$a->searchareasurl}">Search areas</a> and re-index). Check <a href="{$a->healthurl}">Server Health</a> to inspect the live schema.';
$string['stemming_reindex_notice'] = 'Word stemming is enabled in settings, but the live Typesense collection was indexed without stemming. Word-form variants (such as "connect", "connected", and "connecting") will not match until you rebuild the collection with <code>php search/engine/typesense/cli/rebuild_collection.php --execute</code> (or delete the full index under <a href="{$a->searchareasurl}">Search areas</a> and re-index; per-area re-indexing keeps the old schema). Check <a href="{$a->healthurl}">Server Health</a> to inspect the live schema.';
$string['task_fast_reindex_area'] = 'Typesense fast bulk NDJSON area re-index';
$string['typesense:servererror'] = 'Typesense server error: {$a}.';
$string['typesense:unsupportedmethod'] = 'Unsupported Typesense request method: {$a}.';
$string['typotokensthreshold'] = 'Typo matching threshold';
$string['typotokensthreshold_desc'] = 'Minimum number of exact matches required on the strict pass before Typesense stops looking for typo variations (default 1). The zero-result relaxed fallback automatically widens this to 100.';
$string['userprofilefields'] = 'User profile fields in search results';
$string['userprofilefields_desc'] = 'Select standard or custom user profile fields (such as ID number, email, department, or custom fields) to index for user search and display beside matching user results. Every field is checked at display and query time against Moodle\'s role and capability rules (moodle/site:viewuseridentity, moodle/user:viewalldetails, hidden user fields, and custom profile field visibility settings) so users only see fields their role permits. Re-index the Users search area after changing this setting.';
$string['userprofilefields_followidentity'] = 'Follow Moodle "Show user identity" ($CFG->showuseridentity)';
$string['verifytls'] = 'Verify TLS certificate';
$string['verifytls_desc'] = 'When on, the Moodle server validates Typesense\'s TLS certificate (requires a CA-trusted cert). Turn off only if Typesense uses a self-signed certificate (the default for this plugin\'s CloudFormation template).';
$string['videotime_detected_badge'] = 'Video Time detected ({$a} search areas enabled)';
$string['videotimetablabel'] = 'Video Time button / tab label';
$string['videotimetablabel_desc'] = 'Customize the text shown on the Video Time filter button and tab (for example, "Video Time videos" or "Video Library"). Leave blank to use the default language string.';
