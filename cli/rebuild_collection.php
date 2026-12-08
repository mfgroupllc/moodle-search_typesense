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
 * Safely rebuild the Typesense collection with updated schema settings (such as stemming).
 *
 * Dry-run by default; pass --execute to apply changes. Cuts over atomically via a collection
 * alias without deleting the previous collection first, keeps rollback possible, and never
 * deletes attached synonym sets.
 *
 * @package    search_typesense
 * @copyright  2026 Christopher Murad <chrismurad@mfgrpllc.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../../config.php');
require_once($CFG->libdir . '/clilib.php');

use search_typesense\engine;
use search_typesense\rebuild_helper;
use search_typesense\server_health;

[$options, $unrecognized] = cli_get_params([
    'help' => false,
    'execute' => false,
    'empty' => false,
    'alias-name' => '',
    'rollback-to' => '',
    'delete-old' => '',
    'force-indexing' => false,
    'force-ram' => false,
    'force-disk' => false,
    'batch-size' => 500,
], [
    'h' => 'help',
]);

if ($unrecognized) {
    $unrecognized = implode("\n  ", $unrecognized);
    cli_error(get_string('cliunknowoption', 'admin', $unrecognized));
}

if ($options['help']) {
    $help = <<<'EOF'
Rebuild the configured Typesense collection with the current plugin schema (e.g. stem: true).

By default this script performs a read-only dry-run and reports the current schema,
attached synonym sets, indexing status, leftover rebuild collections, host free RAM
(requires ~1.5x Typesense RSS), local free disk space, and planned cutover steps.

Run as the web server user (for example: sudo -u <webserver-user> php ...).

Options:
  -h, --help                Print out this help.
      --execute             Apply changes (without this flag, runs as a dry-run).
      --empty               Create the new timestamped collection empty instead of copying
                            documents. Never auto-cuts over or switches live traffic; prints
                            next steps to populate and cut over later.
      --alias-name=NAME     Alias name to create when converting from a physical collection
                            (defaults to <base>_live). The old physical collection is kept for
                            rollback until you delete it separately with --delete-old.
      --rollback-to=COLL    Atomically switch live traffic back to a previous physical
                            collection (updates the alias target or search_typesense/collection).
      --delete-old=COLL     Delete an inactive old physical collection after verifying it is not
                            currently active or referenced by the live alias. Never deletes
                            synonym sets.
      --batch-size=N        NDJSON import batch size when copying documents (default 500, max 2000).
      --force-indexing      Bypass the active-indexing guard. If used while indexing or embedding
                            generation is active, writes during export/import will be missed and
                            must be re-indexed since export start.
      --force-ram           Bypass the host free-RAM (~1.5x RSS) guard after verifying capacity.
      --force-disk          Bypass the local temp disk space guard for NDJSON export.

Export file handling:
  When copying documents, the script exports plaintext NDJSON (including document content,
  messages, and user identity fields) into a temporary directory under Moodle's request temp
  root (make_request_directory()) with 0600 permissions. It unlinks the file on completion and
  on errors.
EOF;
    cli_writeln($help);
    exit(0);
}

$execute = !empty($options['execute']);
$empty = !empty($options['empty']);
$aliasoverride = trim((string)$options['alias-name']);
$rollbackto = trim((string)$options['rollback-to']);
$deleteold = trim((string)$options['delete-old']);
$forceindexing = !empty($options['force-indexing']);
$forceram = !empty($options['force-ram']);
$forcedisk = !empty($options['force-disk']);
$batchsize = max(50, min(2000, (int)$options['batch-size']));

$tsengine = new engine();
if (!$tsengine->is_installed()) {
    cli_error('Typesense search engine is not configured.');
}

$client = $tsengine->create_client();
$targetname = $tsengine->get_configured_collection_name();
$alias = $client->get_alias($targetname);
$isalias = ($alias !== null && !empty($alias['collection_name']));
$oldphysical = $isalias ? (string)$alias['collection_name'] : $targetname;

// Handle explicit rollback mode.
if ($rollbackto !== '') {
    $rollbackbase = (string)preg_replace('/_\d{14}$/', '', $oldphysical);
    if (!rebuild_helper::rollback_target_matches_base($rollbackto, $rollbackbase)) {
        cli_error("Refusing rollback target '{$rollbackto}': it does not share base collection name '{$rollbackbase}'.");
    }
    if ($client->get_alias($rollbackto) !== null) {
        cli_error("Refusing rollback target '{$rollbackto}': aliases cannot be rollback targets.");
    }
    $rbstatus = $client->get_collection_status($rollbackto);
    if (($rbstatus['status'] ?? '') !== 'ok') {
        cli_error("Rollback target '{$rollbackto}' does not exist or cannot be inspected.");
    }
    cli_writeln("Rollback target: {$rollbackto} (" . number_format((int)($rbstatus['data']['num_documents'] ?? 0)) . ' docs)');
    if ($isalias) {
        cli_writeln("Action: atomic alias swap PUT /aliases/{$targetname} -> {$rollbackto}");
    } else {
        cli_writeln("Action: switch search_typesense/collection '{$targetname}' -> '{$rollbackto}'");
    }
    if (!$execute) {
        cli_writeln('Dry-run complete. Re-run with --execute to roll back.');
        exit(0);
    }
    if ($isalias) {
        $client->upsert_alias($targetname, $rollbackto);
    } else {
        set_config('collection', $rollbackto, 'search_typesense');
    }
    if ($tsengine->is_stemming_enabled() && !engine::schema_has_stemming($rbstatus['data'] ?? [])) {
        set_config('stemming_reindex_needed', 1, 'search_typesense');
    } else {
        unset_config('stemming_reindex_needed', 'search_typesense');
    }
    cli_writeln("Rolled back live traffic to '{$rollbackto}'.");
    exit(0);
}

// Handle explicit inactive collection cleanup mode.
if ($deleteold !== '') {
    if ($deleteold === $targetname || $deleteold === $oldphysical) {
        cli_error("Refusing to delete '{$deleteold}' because it is currently active.");
    }
    $delalias = $client->get_alias($deleteold);
    if ($delalias !== null) {
        cli_error("Refusing to delete '{$deleteold}': it is an alias, not a physical collection.");
    }
    try {
        $existingaliases = $client->list_aliases();
    } catch (\Throwable $e) {
        cli_error('Unable to inspect aliases before deletion: ' . $e->getMessage());
    }
    $targeting = rebuild_helper::find_aliases_targeting($existingaliases, $deleteold);
    if ($targeting) {
        cli_error("Refusing to delete '{$deleteold}' because alias(es) "
            . implode(', ', $targeting) . ' currently target it.');
    }
    $delstatus = $client->get_collection_status($deleteold);
    if (($delstatus['status'] ?? '') === 'notfound') {
        cli_writeln("Collection '{$deleteold}' does not exist.");
        exit(0);
    }
    if (($delstatus['status'] ?? '') !== 'ok') {
        cli_error('Unable to inspect collection: ' . ($delstatus['error'] ?? 'unknown error'));
    }
    cli_writeln("Target to delete: {$deleteold} ("
        . number_format((int)($delstatus['data']['num_documents'] ?? 0))
        . ' docs). Synonym sets will NOT be deleted.');
    if (!$execute) {
        cli_writeln('Dry-run complete. Re-run with --execute to delete this inactive collection.');
        exit(0);
    }
    $client->delete_collection($deleteold);
    cli_writeln("Deleted inactive collection '{$deleteold}' (synonym sets kept intact).");
    exit(0);
}

$debug = $client->get_debug_info();
$tsversion = (string)($debug['data']['version'] ?? '');
cli_writeln('Typesense endpoint: ' . $tsengine->get_endpoint_display()
    . ($tsversion !== '' ? " (version {$tsversion})" : ''));

$supportsstem = engine::server_supports_stemming($tsversion);
if ($tsengine->is_stemming_enabled() && !$supportsstem) {
    $msg = "Typesense {$tsversion} is older than 28.0 and does not support field stemming.";
    if ($execute) {
        cli_error($msg . ' Upgrade Typesense to 28+ or disable search_typesense/stemming before rebuilding.');
    }
    cli_problem('Warning: ' . $msg);
}

$colstatus = $client->get_collection_status($oldphysical);
if (($colstatus['status'] ?? '') === 'notfound') {
    cli_writeln("Collection '{$oldphysical}' does not exist yet. No rebuild needed; first index will create it.");
    exit(0);
}
if (($colstatus['status'] ?? '') !== 'ok') {
    cli_error('Unable to inspect collection: ' . ($colstatus['error'] ?? 'unknown error'));
}

$oldschema = $colstatus['data'];
$olddocs = (int)($oldschema['num_documents'] ?? 0);
$hasstem = engine::schema_has_stemming($oldschema);
$synonymsets = is_array($oldschema['synonym_sets'] ?? null) ? $oldschema['synonym_sets'] : [];
$curationsets = is_array($oldschema['curation_sets'] ?? null) ? $oldschema['curation_sets'] : [];

cli_writeln('Configured name:    ' . $targetname . ($isalias ? " (alias -> {$oldphysical})" : ' (physical collection)'));
cli_writeln('Documents:          ' . number_format($olddocs));
cli_writeln('Live stemming:      ' . ($hasstem ? 'enabled' : 'disabled'));
cli_writeln('Target stemming:    ' . ($tsengine->is_stemming_enabled() && $supportsstem ? 'enabled' : 'disabled'));
cli_writeln('Synonym sets:       ' . ($synonymsets ? implode(', ', $synonymsets) : 'none'));
if ($curationsets) {
    cli_writeln('Curation sets:      ' . implode(', ', $curationsets));
}

$allcollections = [];
$collectionslisted = false;
try {
    $allcollections = $client->list_collections();
    $collectionslisted = true;
} catch (\Throwable $e) {
    cli_problem('Note: unable to list all collections (' . $e->getMessage() . ').');
}
$allaliases = [];
$aliaseslisted = false;
try {
    $allaliases = $client->list_aliases();
    $aliaseslisted = true;
} catch (\Throwable $e) {
    cli_problem('Note: unable to list all aliases (' . $e->getMessage() . ').');
}
if (!$empty && !$isalias && (!$collectionslisted || !$aliaseslisted) && $execute) {
    cli_error('Unable to verify existing collection and alias names; refusing a physical-collection alias cutover.');
}

$base = preg_replace('/_\d{14}$/', '', $oldphysical);
$orphans = $allcollections ? rebuild_helper::find_orphan_collections($allcollections, $base, $oldphysical) : [];
if ($orphans) {
    cli_problem('Leftover rebuild collections found: ' . implode(', ', $orphans)
        . ' (clean up inactive ones with --delete-old=<name> --execute).');
}

$indexing = rebuild_helper::check_indexing_active();
cli_writeln('Indexing status:    ' . ($indexing['active']
    ? 'ACTIVE (' . implode('; ', $indexing['reasons']) . ')'
    : 'paused / idle'));
if (!$empty && $indexing['active']) {
    $idxmsg = 'Search indexing is currently active (' . implode('; ', $indexing['reasons']) . '). '
        . 'Pause \\core\\task\\search_index_task and wait for background re-index/embedding tasks to finish before copying, '
        . 'otherwise writes during export/import will be lost.';
    if ($execute && !$forceindexing) {
        cli_error($idxmsg . ' Pass --force-indexing only if you will re-index items modified since export start.');
    }
    cli_problem('Indexing guard: ' . $idxmsg);
}

$newfields = rebuild_helper::merge_schema_fields(
    $tsengine->get_target_schema_fields(),
    is_array($oldschema['fields'] ?? null) ? $oldschema['fields'] : []
);
if (!$supportsstem) {
    $newfields = array_map(static function (array $field): array {
        unset($field['stem']);
        return $field;
    }, $newfields);
}

$newphysical = $base . '_' . date('YmdHis');

// Check Typesense host memory (~1.5x RSS required; refuse when metrics are unavailable).
$metrics = server_health::normalize_metrics($client->get_metrics());
$ramcheck = rebuild_helper::evaluate_ram_headroom($metrics, $empty);
if (!$empty && ($metrics['status'] ?? '') === 'ok' && $ramcheck['free'] !== null) {
    cli_writeln('Host memory:        ' . server_health::format_bytes($ramcheck['used']) . ' / '
        . server_health::format_bytes($ramcheck['total']) . ' used ('
        . server_health::format_bytes($ramcheck['free']) . ' free; Typesense RSS '
        . server_health::format_bytes($ramcheck['rss']) . '; need ~'
        . server_health::format_bytes($ramcheck['required']) . ')');
}
if (!$ramcheck['ok']) {
    cli_problem('RAM guard: ' . $ramcheck['reason']);
    if ($execute && !$forceram) {
        cli_error('Aborting to prevent Typesense OUT_OF_MEMORY. Pass --force-ram only after confirming host capacity.');
    }
}

// Check local free disk space for temporary NDJSON export when copying documents.
$tmpdir = make_request_directory();
if (!$empty && $olddocs > 0) {
    $diskfree = @disk_free_space($tmpdir);
    $diskcheck = rebuild_helper::evaluate_disk_headroom(
        $diskfree,
        $olddocs,
        is_numeric($ramcheck['rss'] ?? null) ? (float)$ramcheck['rss'] : null
    );
    cli_writeln('Temp export dir:    ' . $tmpdir . ' ('
        . ($diskcheck['free'] !== null ? server_health::format_bytes($diskcheck['free']) . ' free' : 'free unknown')
        . '; est. needed ' . server_health::format_bytes($diskcheck['required']) . ')');
    if (!$diskcheck['ok']) {
        cli_problem('Disk guard: ' . $diskcheck['reason']);
        if ($execute && !$forcedisk) {
            cli_error('Aborting due to insufficient local temp disk space. Pass --force-disk only to override.');
        }
    }
}

try {
    $newalias = $isalias
        ? $targetname
        : rebuild_helper::derive_new_alias_name($base, $allcollections, $aliasoverride, $allaliases);
} catch (\InvalidArgumentException $e) {
    cli_error($e->getMessage());
}

cli_writeln("Planned collection: {$newphysical}");
cli_writeln('Planned mode:       ' . ($empty
    ? 'create empty collection (NO automatic cutover)'
    : "export and copy {$olddocs} documents"));
if ($empty) {
    cli_writeln("Planned cutover:    NONE (--empty never switches live traffic automatically; '{$targetname}' stays live)");
} else if ($isalias) {
    cli_writeln("Planned cutover:    atomic alias swap PUT /aliases/{$targetname} -> {$newphysical} "
        . "(keeps '{$oldphysical}' intact for rollback)");
} else {
    cli_writeln("Planned cutover:    create alias '{$newalias}' -> {$newphysical} and atomically switch "
        . "search_typesense/collection to '{$newalias}' (keeps '{$oldphysical}' intact for rollback)");
}

if (!$execute) {
    cli_writeln('Dry-run complete. Re-run with --execute to apply.');
    exit(0);
}

$extra = [];
if ($synonymsets) {
    $extra['synonym_sets'] = $synonymsets;
}
if ($curationsets) {
    $extra['curation_sets'] = $curationsets;
}
$defaultsort = (string)($oldschema['default_sorting_field'] ?? 'modified');

$exportstarted = time();
$created = false;
$cutoverdone = false;
$exportpath = $tmpdir . '/export_' . $oldphysical . '.ndjson';

try {
    cli_writeln("Creating collection {$newphysical}...");
    try {
        $client->create_collection($newphysical, $newfields, $defaultsort, $extra);
    } catch (\moodle_exception $e) {
        if ($e->debuginfo === 'HTTP 400' && stripos($e->getMessage(), 'stem') !== false) {
            cli_problem('Server rejected stem property; retrying collection creation without stem.');
            $nostemfields = array_map(static function (array $field): array {
                unset($field['stem']);
                return $field;
            }, $newfields);
            $client->create_collection($newphysical, $nostemfields, $defaultsort, $extra);
        } else {
            throw $e;
        }
    }
    $created = true;

    if ($empty) {
        cli_writeln("Empty collection '{$newphysical}' created. Live traffic remains on '{$targetname}'.");
        cli_writeln("Next steps:");
        cli_writeln("  1. Set search_typesense/collection to '{$newphysical}' "
            . '(or bind an alias to it) during your indexing window.');
        cli_writeln("  2. Run a full Moodle global search re-index.");
        cli_writeln("  3. Once verified, delete old collection '{$oldphysical}' with --delete-old={$oldphysical} --execute.");
        exit(0);
    }

    if ($olddocs > 0) {
        cli_writeln("Exporting '{$oldphysical}' to temporary 0600 file in {$tmpdir}...");
        $exported = $client->export_documents_to_file($oldphysical, $exportpath);
        cli_writeln("Exported {$exported} document line(s). Importing into {$newphysical} in batches of {$batchsize}...");

        $handle = fopen($exportpath, 'rb');
        if ($handle === false) {
            throw new \moodle_exception('typesense:servererror', 'search_typesense', '', 'Failed to open exported NDJSON file.');
        }

        $batch = [];
        $copied = 0;
        $failed = 0;
        try {
            while (($line = fgets($handle)) !== false) {
                $trimmed = trim($line);
                if ($trimmed === '') {
                    continue;
                }
                $doc = json_decode($trimmed, true);
                if (!is_array($doc)) {
                    $failed++;
                    continue;
                }
                $batch[] = $doc;
                if (count($batch) >= $batchsize) {
                    $results = $client->import_documents($newphysical, $batch, 'upsert');
                    foreach ($results as $res) {
                        if (!empty($res['success'])) {
                            $copied++;
                        } else {
                            $failed++;
                        }
                    }
                    $batch = [];
                    if ($copied % 5000 < $batchsize) {
                        cli_writeln("  Imported {$copied} / {$exported}...");
                    }
                }
            }
            if ($batch) {
                $results = $client->import_documents($newphysical, $batch, 'upsert');
                foreach ($results as $res) {
                    if (!empty($res['success'])) {
                        $copied++;
                    } else {
                        $failed++;
                    }
                }
            }
        } finally {
            fclose($handle);
        }

        $newinfo = $client->get_collection($newphysical);
        $newcount = (int)($newinfo['num_documents'] ?? 0);
        cli_writeln("Verification: {$newphysical} holds {$newcount} documents (copied={$copied}, failed={$failed}).");
        if ($failed > 0 || $newcount < $olddocs) {
            throw new \moodle_exception(
                'typesense:servererror',
                'search_typesense',
                '',
                "Document count mismatch ({$newcount} < {$olddocs}, failed={$failed})"
            );
        }
    }

    if ($isalias) {
        cli_writeln("Atomically swapping alias '{$targetname}' -> '{$newphysical}'...");
        $client->upsert_alias($targetname, $newphysical);
        $cutoverdone = true;
        cli_writeln("Cutover complete. Old collection '{$oldphysical}' is kept for rollback.");
        cli_writeln("Rollback command: php search/engine/typesense/cli/rebuild_collection.php "
            . "--rollback-to={$oldphysical} --execute");
        cli_writeln("Cleanup command (after verifying): php search/engine/typesense/cli/rebuild_collection.php "
            . "--delete-old={$oldphysical} --execute");
    } else {
        cli_writeln("Creating alias '{$newalias}' -> '{$newphysical}' and switching search_typesense/collection...");
        $client->upsert_alias($newalias, $newphysical);
        set_config('collection', $newalias, 'search_typesense');
        $cutoverdone = true;
        cli_writeln("Cutover complete. Live collection setting is now '{$newalias}' (points to '{$newphysical}').");
        cli_writeln("Old physical collection '{$oldphysical}' is kept intact for instant rollback.");
        cli_writeln("Rollback command: php search/engine/typesense/cli/rebuild_collection.php "
            . "--rollback-to={$oldphysical} --execute");
        cli_writeln("Cleanup command (after verifying): php search/engine/typesense/cli/rebuild_collection.php "
            . "--delete-old={$oldphysical} --execute");
        if ($synonymsets) {
            cli_writeln('Note: existing synonym sets (' . implode(', ', $synonymsets) . ") are attached to '{$newphysical}'. "
                . 'If using Typesense Pro synonyms after changing collection name, run Pro synonym sync if needed.');
        }
    }

    if ($tsengine->is_stemming_enabled() && $supportsstem) {
        unset_config('stemming_reindex_needed', 'search_typesense');
    }
    if ($indexing['active']) {
        cli_problem("Reminder: indexing was active during copy; re-index items modified since {$exportstarted}.");
    }
} catch (\Throwable $e) {
    if (file_exists($exportpath)) {
        @unlink($exportpath);
    }
    if ($created && !$cutoverdone) {
        cli_problem("Rebuild failed before cutover; cleaning up partial collection '{$newphysical}'...");
        try {
            $client->delete_collection($newphysical);
        } catch (\Throwable $cleanup) {
            cli_problem("Warning: cleanup of '{$newphysical}' failed: " . $cleanup->getMessage());
        }
    }
    cli_error('Rebuild aborted: ' . $e->getMessage());
} finally {
    if (file_exists($exportpath)) {
        @unlink($exportpath);
    }
}

cli_writeln('Done.');
