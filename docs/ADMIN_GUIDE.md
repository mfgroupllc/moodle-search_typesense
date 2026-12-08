# Administrator Settings Guide

All Typesense settings and administration tools are grouped in one place under:
**Site administration → Plugins → Search → Typesense**

A shared tab bar at the top of every page lets administrators switch between:
1. **Connection & Scopes**
2. **Content, Users & Integrations**
3. **Fast Area Re-index (NDJSON)**
4. **Active Course Categories**
5. **Server Health**
6. **Typesense Pro (AI & InstantSearch)** *(when Typesense Pro is installed)*
7. **Search Analytics** *(when Typesense Pro is installed)*, with a link to **Search synonyms** for turning zero-result searches into synonym rules

---

## 1. Connection & Scopes

### Server Connection

| Setting | Default | Description |
| :--- | :--- | :--- |
| **Typesense URL** | `http://127.0.0.1` | The URL of your Typesense server (for example, `https://10.0.12.236` on a private AWS VPC subnet, or `https://xxx.a1.typesense.net` on Typesense Cloud). |
| **Port** | `8108` | TCP port used by Typesense (`8108` for self-hosted deployments, `443` for Typesense Cloud). |
| **API key** | *(empty)* | Your Typesense API key. |
| **Collection name** | `moodle` | Name of the Typesense collection where Moodle search documents are stored. |
| **Verify SSL certificate** | Unchecked | Enable when using a public CA certificate (such as Typesense Cloud). Leave unchecked when connecting over a private VPC subnet to a self-signed certificate. |
| **Request timeout (seconds)** | `30` | Maximum timeout for bulk indexing and search operations. Connection establishment always uses a fast 2-second timeout so Moodle pages never hang if the search server is offline. |

### Typo Tolerance & Word Matching

| Setting | Default | Description |
| :--- | :--- | :--- |
| **Enable word stemming** | Enabled | Adds `stem: true` (Snowball word stemming, Typesense 28+) to `title`, `content`, `description1`, and `description2` so related word forms match (`connect` ↔ `connected` ↔ `connecting`, `submitted` ↔ `submitting`). Existing collections require rebuilding via `cli/rebuild_collection.php` or deleting the full index under **Site administration → Plugins → Search → Search areas** and re-indexing; per-area **Fast Area Re-index** keeps the old schema. See [Indexing & Active Course Scopes](./INDEXING_AND_SCOPES.md). |
| **Maximum typos per word** | `2` | Maximum character edits allowed per word. Numeric lookups (such as ID numbers) and alphanumeric/numeric tokens (such as course codes and term numbers) always stay exact. |
| **Minimum word length for 1 typo** | `4` | Minimum word length before Typesense allows 1 character typo. |
| **Minimum word length for 2 typos** | `7` | Minimum word length before Typesense allows 2 character typos. |
| **Typo matching threshold** | `1` | Minimum exact matches required on the strict pass before Typesense stops looking for typo variants (default `1` keeps strict searches precise; the zero-result relaxed fallback automatically widens this to `100`). |
| **Relax multi-word queries when no exact match is found** | Enabled | Keeps strict all-words matching on the first pass so adding words narrows results. The looser retry runs only if that pass returns zero results and time remains, for relevance-sorted searches with at least two meaningful words after common stopwords (such as how, do, the, find, get, see, need, and help) are ignored. It skips queries with fewer than two meaningful words (including single-word searches), numeric ID lookups, any token mixing letters and digits (such as `ce130`), any purely numeric token with 4 or more digits (such as `2611` or `2026`), and date-sorted searches. These queries still get the strict first pass, with configured typo tolerance and word-form stemming where applicable; numeric tokens remain exact. The retry shows a **Search exact words only** link, and long questions (5+ words) require at least half of their meaningful terms to match. |
| **Word-dropping order on fallback** | `Both ends` (`both_sides:3`) | Order in which unmatched words are dropped during the relaxed fallback pass. `Both ends` applies to queries of up to 3 words; longer queries fall back to right-to-left. |

> **Stemming Notes:** Snowball stemming reduces English words to common roots, which can occasionally merge unrelated words sharing a stem (for example, `organization` → `organ`, `university`/`universe` → `univers`). `title` is stemmed (including user display names), while `useridentity` (ID numbers, emails, departments) is never stemmed.

### Active vs. Historical Course Scopes

| Setting | Default | Description |
| :--- | :--- | :--- |
| **Current course categories** | *(empty)* | Selects which course categories represent active/current academic terms. Subcategories beneath selected categories are included automatically (with completed cohort folders and expired courses filtered out automatically). You can populate this automatically using the **Active Course Categories** tool. |
| **Default search scope** | `Current courses` | Sets the default scope tab selected when opening the full Global Search page: **Current courses**, **Historical / other courses**, or **Search everything**. |

---

### Searching Only Courses a User Can Open
On large sites most matches for a common word sit in courses a given student cannot open, so Moodle would spend its time discarding them. With **Search only courses the user can open** enabled (the default), users without site-wide course access only have content requested for:
- courses they are enrolled in, and
- visible courses open through the methods selected in **Enrollment methods that open a course without enrolling** (Guest access by default).

Matching course titles are still looked up across the whole site, the Courses tab is not narrowed, Moodle's access checks still run on every result, and administrators, staff with site-wide course access, and users with a role in a course category are never narrowed. **Reuse a user's course list for** controls how long the list is cached (5 minutes by default); a new enrollment can take that long to appear in search. If content in an open course is missing for non-enrolled users, add that course's enrollment method to the list.

Typesense receives one course list per search: the selected scope intersected with the courses the user can open. When that list includes the site course, which holds every user profile and message, the site course is searched separately and the two result sets are merged by Typesense (Typesense 28 or later), so a large **Current courses** scope stays fast for staff too. Results are the same either way.

### Fast Area Re-index Status
While the **Fast Area Re-index** page is open it checks the background re-index status every few seconds during a re-index. When nothing is running it slows down to once a minute, and it stops checking while the browser tab is hidden, so leaving the page open does not keep calling the server.

## 2. Content, Users & Integrations

### Attached Document & File Content Indexing

| Setting | Default | Description |
| :--- | :--- | :--- |
| **Index attached files & documents** | Enabled | Extracts and indexes text from uploaded files (`.pdf`, `.docx`, `.pptx`, `.xlsx`, `.odt`, `.odp`, `.ods`, `.txt`, `.md`, `.csv`, `.tsv`, `.html`, `.xml`, `.vtt`, `.srt`, `.json`) attached to course resources, folders, forums, books, and assignments (up to 60,000 characters per item, for files up to 20 MB). |
| **Path to `pdftotext`** | `/usr/bin/pdftotext` | Optional path to the `pdftotext` utility (`poppler-utils`) for fast local PDF text extraction. If not installed, the plugin automatically uses Moodle's configured Ghostscript path or its built-in PDF text parser. |

### User Profile Search & Student Privacy

| Setting | Default | Description |
| :--- | :--- | :--- |
| **Restrict user profile search to staff** | Enabled | When enabled, only staff and instructors who hold Moodle user-identity permissions can search user profiles or see the **Users** filter tab. Students cannot search user profiles. |
| **Hide non-enrollable courses from student search results** | Enabled | When enabled, students only see course results (`core_course-course`) for courses they are enrolled in, can already access (such as open guest or auto-enroll courses), or can actively self-enroll in. Historical and cohort-locked courses they cannot join are hidden from students while remaining searchable for staff, faculty, and managers. |
| **Searchable user profile fields** | `ID number, Email address, Department, Institution` | Selects which standard (`ID number`, `Email address`, `Username`, `Phone`, `Mobile phone`, `Department`, `Institution`, `City/town`, `Country`) and custom user profile fields are indexed and shown as badges on user search results for authorized staff. |

> **Privacy Note:** Profile fields are only searchable and visible to staff whose Moodle role grants permission to view user identity fields (`moodle/site:viewuseridentity` or `moodle/user:viewalldetails`).

### Video Time Integration

When the **Video Time (`mod_videotime`)** activity plugin is installed on your Moodle site, two additional settings appear automatically:

| Setting | Default | Description |
| :--- | :--- | :--- |
| **Show Video Time filter button** | Enabled | Displays a dedicated **Video Time** filter button on the search page and inside the InstantSearch dropdown. |
| **Video Time button label** | `Video Time` | Customizes the button label (for example, `Video Library` or `Lecture Videos`). |
- **Show matching Video Time activities near the top:** When enabled (the default), Video Time activities whose title matches the search appear after matching courses and before other content on the first page of results and in the Typesense Pro dropdown.

### Search Shortcuts

People often search for a page they can already reach from a menu, such as a student portal, the calendar or their grades. When a search names one of those links, the search page shows it in a **Go to** card above the results (and Typesense Pro shows it at the top of the InstantSearch dropdown).

| Setting | Default | Description |
| :--- | :--- | :--- |
| **Include site menu links** | Enabled | Matches searches against the links each user sees in the main menu (including custom menu items), the user menu, and the **Contact site support** and policy links in the footer. Only links the user can already see are offered. |
| **Shortcut list** | Empty | Extra shortcuts, one per line: `label \| URL \| extra keywords`, for example `Student Portal \| https://portal.example.edu/ \| sis, registration`. Use it for links that are not in the site menus, such as theme footer links, and for other words people use for a link. Labels can use the multi-language filter. |

- **Footer links:** Themes keep their footer in their own settings, so footer links are not picked up automatically. Below the shortcut list, **Links in your site footer** shows the links in the footer of the settings page as your theme renders it, each with an **Add** button. Add the ones people should find by searching, then save changes.
- **Matching:** Case is ignored, and accents are ignored unless the index keeps them for a language (the **Locale** setting). Words of five or more letters may differ by one letter, so `calender` finds **Calendar**. A search must name the whole link; a search with extra or missing words (`calendar view`) only shows a shortcut when it found no content.
- **Opening a shortcut:** Shortcut links go through `/search/engine/typesense/go.php`, which only opens links in the user's own shortcut list. With Typesense Pro, opening a shortcut is counted on the **Search analytics** dashboard.

---

## 3. Server Health

Navigate to **Site administration → Plugins → Search → Typesense → Server Health** for a live, read-only snapshot of your Typesense node and active Moodle collection:

- **Node Health & Cluster Role:** Displays `GET /health` reachability, latency, any `OUT_OF_DISK` / `OUT_OF_MEMORY` `503` resource errors, plus the Typesense version and Raft role (`Leader` or `Follower`) from `GET /debug`.
- **Active Collection:** Shows the configured collection name, indexed document count, schema field count, and creation timestamp.
- **Host & Process Resources (`GET /metrics.json`):** Reports Host CPU %, Host Memory (RAM), Host Disk usage with warning/danger thresholds (75% / 90%), and Typesense allocator memory stats (`allocated`, `active`, `resident`, and fragmentation ratio).
- **Live API Activity (`GET /stats.json`):** Shows total requests/sec, overloaded requests/sec, pending write batches, and per-endpoint throughput and latency over the last 10 seconds.

> **Scoped / Multi-Tenant API Keys:** If your configured API key is restricted to a single collection rather than a full cluster admin key, `/health` and collection stats still work while `/debug`, `/metrics.json`, and `/stats.json` gracefully display an informational notice unless `debug:list`, `metrics.json:list`, and `stats.json:list` actions are granted on the key.
