# Release Notes — Typesense Global Search (`search_typesense`)

All notable updates to the **Typesense Global Search Engine (`search_typesense`)** plugin for Moodle are documented below.

---

## [1.1.20] - 2026-12-08

Typo tolerance, word-form stemming (Typesense 28+), and zero-result multi-word fallback are now **on by default** for both new installations and existing sites (applied automatically during the plugin upgrade).

**Upgrade & re-index note:**
- **No re-index required** for typo tolerance, zero-result relaxed fallback, or the multi-word and historical-scope query speed improvements—they take effect immediately after upgrading.
- **Collection rebuild / full re-index required for word stemming on existing collections (Typesense 28+):** Snowball word stemming (`stem: true`) applies when documents are indexed. Per-area **Fast Area Re-index** keeps the existing collection schema, so existing installations should rebuild their collection using `php search/engine/typesense/cli/rebuild_collection.php --execute` (or delete the full index under **Site administration → Plugins → Search → Search areas** and re-index) so previously indexed documents match across word forms (`connect` ↔ `connected` ↔ `connecting`). An admin notice reminds you until rebuilt (skipped on Typesense servers older than 28).

### Added
- **Typo Tolerance, Word Stemming & Zero-Result Relaxed Fallback (`classes/engine.php`, `classes/candidate_engine.php`, `query.php`, `settings.php`, `db/upgrade.php`):**
  - Enabled Snowball word stemming (`stem: true`) on indexed text fields (`title`, `content`, `description1`, `description2`) on Typesense 28+ so related word forms match automatically (`connect` ↔ `connected` ↔ `connecting`, `submitted` ↔ `submitting`), while automatically retrying collection creation without `stem` on older Typesense servers.
  - Added configurable typo tolerance settings under **Connection & Scopes → Typo tolerance & word matching** (all enabled with sensible defaults on new installs and upgrades): **Enable word stemming** (`1`), **Maximum typos per word** (`2`), **Minimum word length for 1 typo** (`4`), **Minimum word length for 2 typos** (`7`), **Typo matching threshold** (`1` strict / `100` relaxed), **Relax multi-word queries when no exact match is found** (`1`), and **Word-dropping order on fallback** (`both_sides:3`).
  - Kept strict all-words matching (`drop_tokens_threshold = 0`, `typo_tokens_threshold = 1`) and exact numerical/alphanumeric token matching (`enable_typos_for_numerical_tokens = false`, `enable_typos_for_alpha_numerical_tokens = false`) on the first pass so adding words narrows results and course/term codes stay exact. The relaxed-only fallback removes common English stopwords before matching, requires half of the meaningful tokens on long questions, and skips numeric IDs and mixed letter-number codes. It shares the request time budget and provides a **Search exact words only** link.
  - Category searches try strict matching across all categories before relaxing terms in the selected category. A 2026120801 upgrade step resets an existing typo matching threshold of `10` to the new strict default of `1`; sites that deliberately chose `10` must set it again after upgrading.
- **Safe Schema Rebuild CLI & Live Stemming Status (`cli/rebuild_collection.php`, `classes/rebuild_helper.php`, `classes/client.php`, `classes/server_health.php`, `health.php`, `reindex_areas.php`):**
  - Added `cli/rebuild_collection.php` (dry-run by default; `--execute` to run) with search and Pro embedding indexing guards, separate `--force-indexing`, `--force-ram`, and `--force-disk` overrides, `0600` temp NDJSON export cleanup, synonym-set and curation-set preservation, orphan detection, and atomic alias cutover with rollback (`--rollback-to`) and separate cleanup (`--delete-old`) without touching attached synonym sets.
  - Added live schema stemming detection and mismatch notices on **Server Health**, **Fast Area Re-index**, and **Connection & Scopes**.

### Fixed
- **Multi-Word Query Latency (`classes/candidate_engine.php`):** Removed `max_candidates = 200` from multi-word queries (keeping `max_candidates = 16` for single non-numeric words and `200` for numeric ID prefixes) and added `search_cutoff_ms` caps (`2500` ms strict, `2000` ms fallback), eliminating trailing-token prefix expansion bottlenecks on long natural-language queries.
- **Historical Scope Speed (`\search_typesense\access_manager::courseid_filter()`):** When the courses left out of a search include the site course (which holds every user profile and message), it is now excluded in a condition of its own (`courseid:!=[...] && courseid:!=1`). Inside the exclusion list it made each Typesense request about 1.4 seconds instead of 0.3 seconds on a production site, so **Historical / other courses** searches still took 4–10 seconds after 1.1.19. Matches are unchanged.

---

## [1.1.19] - 2026-11-19

### Fixed
- **Historical Scope Timeouts (`\search_typesense\access_manager::courseid_filter()`, `\search_typesense\candidate_engine`):**
  - Typesense takes seconds to apply a filter that lists thousands of course ids. For staff, **Historical / other courses** listed every course outside **Current courses** (13,416 courses on a production site), so each search took 16–19 seconds in Typesense alone, usually stopped at the time budget and showed no results.
  - A course list holding most of the site's courses is now sent as the courses it leaves out (`courseid:!=[...]`), which matches the same documents. On that site the same searches went from 16–19 seconds to about 0.1 seconds in Typesense, with identical matches.
  - Applies to the main search, the matching courses shown first, and Typesense Pro's InstantSearch dropdown.

### Added
- **Search Everything Fallback (`query.php`):**
  - When the first page of a **Current courses**, **Historical / other courses** or **Video Time** search finds nothing, the search page also searches **Search everything** and, if that finds results, shows them with a notice such as *"No results in Video Time, so these results are from Search everything."* and a **Search only Video Time** link that repeats the search in the chosen scope without switching. This matches the Typesense Pro dropdown, which already switches.
  - Typical cases are staff looking up a student ID number or a person while **Video Time** or **Historical** is selected; user profiles are only found in **Search everything**.
  - Searches that stopped at the time budget are not repeated, so the page does not get slower. With Typesense Pro, the search is logged under the scope the results came from.

---

## [1.1.18] - 2026-11-19

### Added
- **Search Shortcuts (`\search_typesense\shortcuts`, `go.php`, `templates/shortcuts.mustache`):**
  - When a search matches the name of a link people already see on the site, the search page shows that link in a **Go to** card above the results. For example, `student portal` finds the **Student Portal** custom menu item and `calendar view` finds **Calendar** in the user menu.
  - Links come from the menus Moodle builds for the current user: the main menu with its custom menu items, the user menu, and the **Contact site support** and policy links in the footer. Only links the user can already see are offered, in the user's language.
  - The new **Shortcut list** setting adds links that are not in those menus, such as theme footer links, one per line as `label | URL | extra keywords`. Keywords let a link answer to other words people search for. Labels can use the multi-language filter.
  - On the settings page, **Links in your site footer** lists the links in the footer as the theme renders it, each with an **Add** button, so they can be copied into the list without retyping. This script runs only on that settings page.
  - Matching ignores case, and ignores accents unless the index keeps them for a language (the **Locale** setting). Words of five or more letters may differ by one letter. A search must name the whole link; extra or missing words only match when the search found no content, so shortcuts never crowd out results.
  - Shortcuts open through `go.php`, which only follows links in the user's own shortcut list and lets Typesense Pro record that the shortcut was opened.
  - Each user's link list is cached for ten minutes (`shortcutlinks` cache); changes to the menus or shortcut settings apply at once.
  - New settings under **Content, Users & Integrations → Search shortcuts**: **Include site menu links** (on by default) and **Shortcut list**.

### Fixed
- The user identity capability check (`\search_typesense\user_profile_fields`) kept its per-user results in a function-level cache that tests could not clear; it can now be reset with `user_profile_fields::reset_caches()`.

---

## [1.1.17] - 2026-11-18

### Changed
- **Faster Scoped Searches (`\search_typesense\candidate_engine`, `\search_typesense\client`):**
  - The course restriction is now sent to Typesense as one sorted list: the scope (for example **Current courses**) intersected with the courses the user can open, instead of two separate lists. Results are unchanged.
  - When the course list mixes the site course (which holds every user profile and message) with other courses, the two parts are searched separately and merged by Typesense's union search, which keeps the ranking and paging of a single search. Servers older than Typesense 28 get the single search as before.
  - On a production site with a 787-course **Current courses** scope, a search went from about 1.6–2.6 seconds to 0.3–0.7 seconds with identical results. Searches that previously ran out of the time budget and showed no results now return them.
  - Added `\search_typesense\client::union_search()` and `candidate_engine::course_clause()`, which Typesense Pro's InstantSearch also uses.
- **Re-index Status Polling (`amd/src/reindex_status.js`):**
  - The **Fast Area Re-index** page stops checking the background re-index status while the browser tab is hidden and slows down to once a minute while no re-index is running, so a page left open no longer calls the server every few seconds.

### Fixed
- Added the missing file-level PHPDoc block in `tests/server_health_test.php`.

---

## [1.1.16] - 2026-11-16

### Added
- **Server Health Diagnostics Dashboard (`health.php`, `\search_typesense\server_health`):**
  - Added a dedicated **Server Health** admin page (`Site administration → Plugins → Search → Typesense → Server Health`) showing live `/health`, `/debug`, `/metrics.json`, `/stats.json`, and `/collections` telemetry from the configured Typesense server.
  - Displays Typesense version, cluster/Raft role, active collection document/field counts, request latency, HTTP/error status checks, and host memory, swap, CPU, and disk pressure indicators (`ok` / `warning` / `critical`).
  - Added `\search_typesense\client::get_server_health()` and `\search_typesense\engine::get_server_health()`, shared admin navigation pill integration (`admin_nav`), unit tests (`tests/server_health_test.php`), and documentation in `docs/ADMIN_GUIDE.md`.

---

## [1.1.15] - 2026-11-15

### Changed
- **Collection-Scoped Multi-Tenant API Key Support (`\search_typesense\client::collection_exists`):**
  - `collection_exists()` now queries `GET /collections/{name}` directly via `get_collection()` instead of listing all collections (`GET /collections`), returning `false` only on `HTTP 404` and rethrowing authorization/connection errors. Collection-scoped API keys on shared Typesense servers now work without global `collections:list` permission.
- **Shared-Server Collection Naming Guidance (`lang/en/search_typesense.php`):**
  - Updated the **Collection name** setting description (`collection_desc`) to remind administrators sharing one Typesense server across multiple Moodle instances to configure a unique collection name per site.

---

## [1.1.14] - 2026-11-13

### Added
- **Search Only Courses the User Can Open (`\search_typesense\access_manager::accessible_courseids`, `\search_typesense\candidate_engine`):**
  - Users without site-wide course access now only have content requested from Typesense for courses they are enrolled in, plus visible courses open through the configured enrollment methods (Guest access by default). On large sites this makes searches several times faster and stops them reaching the processing limit before finding results. Matching course titles are still looked up across the whole site, the Courses tab is not narrowed, and Moodle's access checks still run on every result.
  - New settings under **Connection & Scopes**: **Search only courses the user can open**, **Enrollment methods that open a course without enrolling**, and **Reuse a user's course list for**.
- **Video Time Results Near the Top (`\search_typesense\candidate_engine::prepend_priority_videotime`):**
  - Video Time activities whose title matches the search are shown after matching courses and before other content on the first page, controlled by **Show matching Video Time activities near the top**.

---

## [1.1.13] - 2026-11-13

### Changed
- **Moodle 4.5 LTS Minimum Version (`version.php`):**
  - Raised the minimum supported release to Moodle 4.5 LTS (`2024100700`), which provides the hooks and External Services APIs the plugin relies on, and removed the Moodle 4.1 compatibility shim from `\search_typesense\external\get_reindex_status`.
- **Non-Destructive Context Path Repair (`\search_typesense\engine::repair_unbuilt_contexts`):**
  - **Repair missing context paths** now only asks Moodle's context API to rebuild missing paths. It no longer deletes any course module, block, or context records, and indexing runs no longer trigger the repair automatically.
- **Task Manager API for Background Re-index Queue (`\search_typesense\engine`):**
  - Queued re-index tasks are now listed and cancelled through `\core\task\manager` instead of direct table access. A task that cron is already running is left to finish.
  - Fast Area Re-index no longer clears Moodle's gradual re-index request queue.
- **Privacy API (`\search_typesense\privacy\provider`):**
  - Implemented the plugin and userlist request providers alongside the metadata provider.
- **Release Packaging (`.gitattributes`):**
  - Release archives now contain only the `search_typesense` documentation.

### Fixed
- **Search Page Styles (`styles.css`):**
  - Restored the scope button, search area badge, and user profile field styles that were dropped from `styles.css` in 1.1.12.

---

## [1.1.12] - 2026-11-12

### Changed
- **External Service, AMD Module & Documentation Packaging (`\search_typesense\external\get_reindex_status`, `amd/src/reindex_status.js`, `styles.css`):**
  - Replaced inline `js_init_code` and `action=ajaxstatus` polling on `reindex_areas.php` with a Moodle External Service (`search_typesense_get_reindex_status` in `db/services.php`) and AMD module (`search_typesense/reindex_status`).
  - Moved inline progress bar styling to `styles.css`.
  - Included the `docs/` directory in release `.zip` archives so all relative links in `README.md` resolve offline.

---

## [1.1.11] - 2026-11-11

### Changed
- **Moodle Plugin CI (`moodle-plugin-ci`) Compliance & Workflow:**
  - Resolved all `moodle-plugin-ci codechecker` (`phpcs --standard=moodle`) and `moodle-plugin-ci phpdoc` (`local_moodlecheck`) checks with 0 errors and 0 warnings, and added `.github/workflows/moodle-ci.yml`.

---

## [1.1.10] - 2026-11-11

### Added & Improved
- **Hide Non-Enrollable Courses from Student Search Results (`search_typesense/restrictunenrolledcourses`):**
  - Added a new administration setting under **Content, Users & Integrations → Hide non-enrollable courses from student search results** (enabled by default).
  - When enabled, students only see course results (`core_course-course`) for courses they are enrolled in, can already access (such as open guest or auto-enroll courses), or can actively self-enroll in. Historical and cohort-locked courses they cannot join are hidden from students while remaining searchable for staff, faculty, and managers.

---

## [1.1.9] - 2026-11-10

### Added & Improved
- **Priority Student ID (`idnumber`) & User Profile Lookup:**
  - Improved user profile search so typing a numeric student ID prefix (such as `9999` for student number `9999999998`) or a student/staff name immediately surfaces the matching user profile at the top of search results without being buried beneath phone numbers or forum posts.
- **Standardized American (US) English:**
  - Standardized all user-facing language strings and documentation on American (US) English.

---

## [1.1.8] - 2026-11-10

### Added & Improved
- **Smarter Cohort & Course Date Filtering:**
  - Enhanced **Active Course Categories** detection to recognize 4-digit cohort/term folder codes (such as `2602`, `2604`, `2605`, `2607`) and course start/end dates so completed cohorts are excluded automatically even if they had enrollments earlier in the year.
  - Prevents parent `"Active"` folders from selecting completed child cohort folders, and automatically filters out individual expired courses (`enddate` older than 14 days) inside active folders so they appear under **Historical / other courses** instead.
- **Active-Course Forum Post Indexing:**
  - When active course categories are configured, **Forum - posts** (`mod_forum-post`) now indexes only discussions belonging to active courses, reducing forum index size and server memory usage by up to 95% on multi-year Moodle sites.

---

## [1.1.7] - 2026-11-10

### Fixed & Improved
- **Zero Browser Session Locking:**
  - Searching, polling indexing progress, detecting active categories, and running inline re-indexing now release the user's Moodle browser session lock immediately so other browser tabs never wait or stall.
- **Automatic Background Handoff for Inline Re-indexing:**
  - **Run Inline** on the Fast Area Re-index page now runs for up to 25 seconds and automatically hands off any remaining records to the background task queue so web server gateway timeouts never occur.

---

## [1.1.6] - 2026-11-10

### Added & Improved
- **Unified Admin Settings Category:**
  - Grouped all Typesense administration pages under **Site administration → Plugins → Search → Typesense**.
- **Live AJAX Indexing Progress Bar:**
  - Replaced the 5-second page refresh on the **Fast Area Re-index** page with a smooth background AJAX progress bar that updates document counts and timestamps in place.
- **Fixed Timestamp Formatting on Fast Area Re-index:**
  - Fixed a date-formatting issue where **Last Run** could display `Dec 31, 1969` instead of the formatted run date.

---

## [1.1.5] - 2026-11-10

### Added & Improved
- **Strict Multi-Term Search Narrowing:**
  - Entering multiple search terms (such as `"PB101 points"`) now strictly narrows results to items containing all entered terms.
- **Fast 2-Second Connection Timeout:**
  - Added a 2-second connection timeout so Moodle admin pages remain responsive even if the Typesense server is offline or rebooting.

---

## [1.1.4] - 2026-11-10

### Added & Improved
- **High-Speed Indexing Across All Course Activities, Forums & Messages:**
  - Dramatically accelerated initial and full re-indexing across all course activity modules, forum posts, and messages, with automatic integration into Moodle's scheduled cron indexer and CLI indexer.
- **Background Re-index Queue & Orphaned Context Repair:**
  - Added **Run all areas in Background** and **Run in Background** actions on the Fast Area Re-index page, plus enhanced **Repair missing context paths** to clean up orphaned module contexts from previously deleted courses.

---

## [1.1.3] - 2026-11-10

### Added
- **Fast Area Re-index Administration Page:**
  - Added a dedicated **Fast Area Re-index (NDJSON)** administration tab displaying live per-area document counts in Typesense and 1-click re-indexing controls.
- **Shared Navigation Tabs Across Admin Pages:**
  - Added a unified tab bar across **Connection & Scopes**, **Content, Users & Integrations**, **Fast Area Re-index**, and **Active Course Categories**.

---

## [1.1.2] - 2026-11-09

### Improved
- **100% Local Attached File Extraction & Privacy Metadata:**
  - Expanded Moodle Privacy API disclosures and ensured all attached document extraction runs 100% locally on the Moodle server.

---

## [1.1.1] - 2026-11-09

### Added
- **Course & Template Top-Surfacing:**
  - Automatically surfaces matching courses and course templates to the top of Page 1, with built-in support for hyphenated and underscored course codes (`PA105-O`, `_points`).
- **Role-Based User Search Privacy:**
  - Added **Restrict user profile search to staff** (enabled by default) so students cannot search user profiles or see the **Users** filter tab.

---

## [1.1.0] - 2026-11-09

### Added
- **Attached Document & Caption Content Indexing:**
  - Added local text extraction and indexing for uploaded `.pdf`, `.docx`, `.pptx`, `.xlsx`, `.odt`, `.odp`, `.ods`, `.txt`, `.csv`, `.html`, `.vtt`, and `.srt` files attached to course activities and resources.

---

## [1.0.0] - 2026-11-08

### Added
- **Initial Release:**
  - Sub-second, typo-tolerant, accent-insensitive Moodle global search powered by Typesense, featuring **Current courses** vs. **Historical / other courses** scopes, **Active Course Categories** auto-detection, **Video Time (`mod_videotime`)** filter integration, role-aware user identity search, and a 3-minute AWS CloudFormation deployment template.
