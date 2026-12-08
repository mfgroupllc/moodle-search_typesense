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
 * Dry-run by default; pass --execute to apply changes. Never deletes attached synonym sets.
 *
 * @package    search_typesense
 * @copyright  2026 Christopher Murad <chrismurad@mfgrpllc.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../../config.php');
require_once($CFG->libdir . '/clilib.php');

use search_typesense\engine;
use search_typesense\server_health;

[$options, $unrecognized] = cli_get_params([
    'help' => false,
    'execute' => false,
    'empty' => false,
    'convert-to-alias' => false,
    'drop-old' => false,
    'force' => false,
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
attached synonym sets, host memory headroom, and planned steps.

Options:
  -h, --help              Print out this help.
      --execute           Apply changes (without this flag, runs as a dry-run).
      --empty             Create the new collection empty (for Fast Area Re-index) instead of copying documents.
      --convert-to-alias  When the configured collection name is currently a physical collection,
                          delete the old collection after verification and point an alias with the
                          configured name at the new physical collection. Keeps collection config and
                          synonym set bindings unchanged.
      --drop-old          When the configured name is already an alias, delete the previous physical
                          collection after the alias swap succeeds. Never deletes synonym sets.
      --batch-size=N      NDJSON import batch size when copying documents (default 500, max 2000).
      --force             Bypass the host free-RAM safety check when copying side-by-side.

EOF;
    cli_writeln($help);
    exit(0);
}

$execute = !empty($options['execute']);
$empty = !empty($options['empty']);
$converttoalias = !empty($options['convert-to-alias']);
$dropold = !empty($options['drop-old']);
$force = !empty($options['force']);
$batchsize = max(50, min(2000, (int)$options['batch-size']));

$tsengine = new engine();
if (!$tsengine->is_installed()) {
    cli_error('Typesense search engine is not configured.');
}

$client = $tsengine->create_client();
$targetname = $tsengine->get_configured_collection_name();

$debug = $client->get_debug_info();
$tsversion = (string)($debug['data']['version'] ?? '');
cli_writeln('Typesense endpoint: ' . $tsengine->get_endpoint_display()
    . ($tsversion !== '' ? " (version {$tsversion})" : ''));

if ($tsengine->is_stemming_enabled() && $tsversion !== '' && version_compare($tsversion, '28.0', '<')) {
    cli_problem("Warning: Typesense {$tsversion} is older than 28.0 and may not support field stemming.");
}

$alias = $client->get_alias($targetname);
$isalias = ($alias !== null && !empty($alias['collection_name']));
$oldphysical = $isalias ? (string)$alias['collection_name'] : $targetname;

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
cli_writeln('Target stemming:    ' . ($tsengine->is_stemming_enabled() ? 'enabled' : 'disabled'));
cli_writeln('Synonym sets:       ' . ($synonymsets ? implode(', ', $synonymsets) : 'none'));
if ($curationsets) {
    cli_writeln('Curation sets:      ' . implode(', ', $curationsets));
}

// Merge plugin target fields with any extra fields present on the existing collection (e.g. embedding).
$newfields = $tsengine->get_target_schema_fields();
$newfieldmap = [];
foreach ($newfields as $f) {
    if (!empty($f['name'])) {
        $newfieldmap[$f['name']] = true;
    }
}
foreach ($oldschema['fields'] ?? [] as $existingfield) {
    $fname = (string)($existingfield['name'] ?? '');
    if ($fname !== '' && $fname !== 'id' && !isset($newfieldmap[$fname])) {
        $newfields[] = $existingfield;
        $newfieldmap[$fname] = true;
    }
}

$base = preg_replace('/_\d{14}$/', '', $oldphysical);
$newphysical = $base . '_' . date('YmdHis');

// Check Typesense host memory before cloning side-by-side.
$metricsraw = $client->get_metrics();
$metrics = server_health::normalize_metrics($metricsraw);
$ramwarning = '';
if (!$empty && ($metrics['status'] ?? '') === 'ok') {
    $memtotal = (float)($metrics['mem_total_bytes'] ?? 0);
    $memused = (float)($metrics['mem_used_bytes'] ?? 0);
    $tsresident = (float)($metrics['ts_resident_bytes'] ?? 0);
    $memfree = max(0.0, $memtotal - $memused);
    cli_writeln('Host memory:        ' . server_health::format_bytes($memused) . ' / '
        . server_health::format_bytes($memtotal) . ' used ('
        . server_health::format_bytes($memfree) . ' free; Typesense RSS '
        . server_health::format_bytes($tsresident) . ')');

    if ($tsresident > 0 && $memtotal > 0 && $memfree < ($tsresident * 1.1)) {
        $ramwarning = 'Insufficient free host RAM (' . server_health::format_bytes($memfree)
            . ') to hold a second copy of the collection alongside the live one (Typesense RSS '
            . server_health::format_bytes($tsresident) . '). Temporarily scale the Typesense host RAM '
            . 'for a zero-downtime alias swap, or pass --empty during a maintenance window and run Fast Area Re-index.';
    }
}

if ($ramwarning !== '') {
    cli_problem('RAM guard: ' . $ramwarning);
    if ($execute && !$force) {
        cli_error('Aborting to prevent Typesense OUT_OF_MEMORY. Pass --force only if you have confirmed host capacity.');
    }
}

cli_writeln("Planned collection: {$newphysical}");
cli_writeln('Planned mode:       ' . ($empty ? 'create empty collection' : "export and copy {$olddocs} documents"));
if ($isalias) {
    cli_writeln("Planned cutover:    atomic alias swap PUT /aliases/{$targetname} -> {$newphysical}"
        . ($dropold ? " (then drop {$oldphysical})" : " (keeping {$oldphysical})"));
} else if ($converttoalias) {
    cli_writeln("Planned cutover:    after verification, delete physical {$oldphysical} and create alias "
        . "{$targetname} -> {$newphysical}");
} else {
    cli_writeln("Planned cutover:    none (physical collection '{$oldphysical}' stays active; pass --convert-to-alias "
        . "or update search_typesense/collection after verifying)");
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

cli_writeln("Creating collection {$newphysical}...");
$client->create_collection($newphysical, $newfields, $defaultsort, $extra);

if (!$empty && $olddocs > 0) {
    $tmpdir = make_request_directory();
    $exportpath = $tmpdir . '/export_' . $oldphysical . '.ndjson';
    cli_writeln("Exporting {$oldphysical} to temporary file...");
    $exported = $client->export_documents_to_file($oldphysical, $exportpath);
    cli_writeln("Exported {$exported} document line(s). Importing into {$newphysical} in batches of {$batchsize}...");

    $handle = fopen($exportpath, 'rb');
    if ($handle === false) {
        @unlink($exportpath);
        cli_error('Failed to open exported NDJSON file for reading.');
    }

    $batch = [];
    $copied = 0;
    $failed = 0;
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
    fclose($handle);
    @unlink($exportpath);

    $newinfo = $client->get_collection($newphysical);
    $newcount = (int)($newinfo['num_documents'] ?? 0);
    cli_writeln("Verification: {$newphysical} holds {$newcount} documents (copied={$copied}, failed={$failed}).");
    if ($failed > 0 || $newcount < $olddocs) {
        cli_error("Document count mismatch ({$newcount} < {$olddocs}, failed={$failed}). "
            . "Leaving live collection '{$targetname}' untouched; inspect '{$newphysical}'.");
    }
}

if ($isalias) {
    cli_writeln("Swapping alias '{$targetname}' -> '{$newphysical}'...");
    $client->upsert_alias($targetname, $newphysical);
    if ($dropold && $oldphysical !== $newphysical) {
        cli_writeln("Deleting previous collection '{$oldphysical}' (synonym sets kept intact)...");
        $client->delete_collection($oldphysical);
    }
    if ($tsengine->is_stemming_enabled()) {
        unset_config('stemming_reindex_needed', 'search_typesense');
    }
} else if ($converttoalias) {
    cli_writeln("Deleting old physical collection '{$oldphysical}' and binding alias '{$targetname}' -> '{$newphysical}'...");
    $client->delete_collection($oldphysical);
    $client->upsert_alias($targetname, $newphysical);
    if ($tsengine->is_stemming_enabled()) {
        unset_config('stemming_reindex_needed', 'search_typesense');
    }
} else {
    cli_writeln("New collection '{$newphysical}' is ready. Update search_typesense/collection to '{$newphysical}' "
        . "(or delete '{$oldphysical}' and create alias '{$targetname}' -> '{$newphysical}') to switch traffic.");
}

cli_writeln('Done.');
