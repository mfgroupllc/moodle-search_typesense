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
 * Pure safety, memory, disk, schema, and cutover helpers for collection rebuilds.
 *
 * @package    search_typesense
 * @copyright  2026 Christopher Murad <chrismurad@mfgrpllc.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace search_typesense;


/**
 * Safety checks and schema/alias helpers used by cli/rebuild_collection.php and tests.
 *
 * @package    search_typesense
 * @copyright  2026 Christopher Murad <chrismurad@mfgrpllc.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class rebuild_helper {
    /** @var float Multiplier on Typesense resident memory required as free RAM before copying side-by-side. */
    public const RAM_SAFETY_MULTIPLIER = 1.5;

    /** @var float Estimated minimum plaintext NDJSON bytes per document when estimating export disk space. */
    public const DISK_BYTES_PER_DOC = 2048.0;

    /** @var float Minimum free disk floor in bytes required before exporting a collection. */
    public const DISK_MIN_FLOOR_BYTES = 104857600.0;

    /**
     * Evaluate whether the Typesense host has enough free RAM (~1.5x resident size) to copy side-by-side.
     *
     * Refuses when host metrics are unavailable or incomplete unless creating an empty collection.
     *
     * @param array $metrics Normalized metrics from server_health::normalize_metrics().
     * @param bool $empty Whether --empty mode is selected (no second copy of documents in RAM).
     * @return array{ok:bool, reason:string, free:?float, required:?float, total:?float, used:?float, rss:?float}
     */
    public static function evaluate_ram_headroom(array $metrics, bool $empty): array {
        if ($empty) {
            return [
                'ok' => true,
                'reason' => '',
                'free' => null,
                'required' => null,
                'total' => null,
                'used' => null,
                'rss' => null,
            ];
        }
        if (($metrics['status'] ?? '') !== 'ok') {
            $err = (string)($metrics['error'] ?? $metrics['status'] ?? 'unavailable');
            return [
                'ok' => false,
                'reason' => "Cannot verify Typesense host free RAM (/metrics.json: {$err}). "
                    . 'Ensure the API key permits metrics.json:list, or pass --empty in a maintenance window.',
                'free' => null,
                'required' => null,
                'total' => null,
                'used' => null,
                'rss' => null,
            ];
        }
        $total = $metrics['mem_total_bytes'] ?? null;
        $used = $metrics['mem_used_bytes'] ?? null;
        $rss = $metrics['ts_resident_bytes'] ?? null;
        if (!is_numeric($total) || !is_numeric($used) || !is_numeric($rss) || (float)$total <= 0) {
            return [
                'ok' => false,
                'reason' => 'Host memory or Typesense RSS metrics are missing; refusing side-by-side copy without capacity proof.',
                'free' => null,
                'required' => null,
                'total' => null,
                'used' => null,
                'rss' => null,
            ];
        }
        $free = max(0.0, (float)$total - (float)$used);
        $required = (float)$rss * self::RAM_SAFETY_MULTIPLIER;
        if ($required > 0 && $free < $required) {
            return [
                'ok' => false,
                'reason' => 'Insufficient free host RAM (' . server_health::format_bytes($free) . ' free; need ~'
                    . server_health::format_bytes($required) . ' = 1.5x Typesense RSS '
                    . server_health::format_bytes((float)$rss) . '). Temporarily scale up the Typesense host RAM '
                    . 'for a zero-downtime alias swap, or pass --empty in a maintenance window and run a full Moodle re-index.',
                'free' => $free,
                'required' => $required,
                'total' => (float)$total,
                'used' => (float)$used,
                'rss' => (float)$rss,
            ];
        }
        return [
            'ok' => true,
            'reason' => '',
            'free' => $free,
            'required' => $required,
            'total' => (float)$total,
            'used' => (float)$used,
            'rss' => (float)$rss,
        ];
    }

    /**
     * Evaluate whether the local Moodle request directory has enough free disk space for the temporary NDJSON export.
     *
     * @param float|false $freebytes Output of disk_free_space() on the export directory.
     * @param int $doccount Number of documents in the source collection.
     * @param float|null $tsresidentbytes Optional Typesense resident memory size for a tighter floor.
     * @return array{ok:bool, reason:string, free:?float, required:float}
     */
    public static function evaluate_disk_headroom($freebytes, int $doccount, ?float $tsresidentbytes = null): array {
        $docestimate = max(0, $doccount) * self::DISK_BYTES_PER_DOC;
        $rssestimate = ($tsresidentbytes !== null && $tsresidentbytes > 0) ? ($tsresidentbytes * 1.5) : 0.0;
        $required = max(self::DISK_MIN_FLOOR_BYTES, $docestimate, $rssestimate);
        if ($freebytes === false || !is_numeric($freebytes)) {
            return [
                'ok' => false,
                'reason' => 'Unable to determine free disk space for temporary NDJSON export.',
                'free' => null,
                'required' => $required,
            ];
        }
        $free = (float)$freebytes;
        if ($free < $required) {
            return [
                'ok' => false,
                'reason' => 'Insufficient local disk space for temporary NDJSON export ('
                    . server_health::format_bytes($free) . ' free; need at least '
                    . server_health::format_bytes($required) . ').',
                'free' => $free,
                'required' => $required,
            ];
        }
        return [
            'ok' => true,
            'reason' => '',
            'free' => $free,
            'required' => $required,
        ];
    }

    /**
     * Find leftover timestamped rebuild collections (<base>_YYYYMMDDHHMMSS) that are not the active collection.
     *
     * @param string[] $allcollections Collection names returned by Typesense.
     * @param string $base Base collection prefix without timestamp suffix.
     * @param string $activephysical Currently active physical collection name.
     * @return string[]
     */
    public static function find_orphan_collections(array $allcollections, string $base, string $activephysical): array {
        $pattern = '/^' . preg_quote($base, '/') . '_\d{14}$/';
        $orphans = [];
        foreach ($allcollections as $name) {
            $name = (string)$name;
            if ($name !== $activephysical && preg_match($pattern, $name) === 1) {
                $orphans[] = $name;
            }
        }
        sort($orphans);
        return $orphans;
    }

    /**
     * Merge plugin target schema fields with any extra fields present on the existing collection (e.g. embedding).
     *
     * @param array $targetfields Target schema fields from engine::get_target_schema_fields().
     * @param array $existingfields Existing schema fields from GET /collections/{name}.
     * @return array
     */
    public static function merge_schema_fields(array $targetfields, array $existingfields): array {
        $seen = [];
        foreach ($targetfields as $field) {
            if (!empty($field['name'])) {
                $seen[$field['name']] = true;
            }
        }
        $merged = $targetfields;
        foreach ($existingfields as $existing) {
            $fname = (string)($existing['name'] ?? '');
            if ($fname !== '' && $fname !== 'id' && !isset($seen[$fname])) {
                $merged[] = $existing;
                $seen[$fname] = true;
            }
        }
        return $merged;
    }

    /**
     * Derive a collision-free new alias name when switching from a physical collection without deleting it first.
     *
     * Throws InvalidArgumentException when an explicit --alias-name collides with an existing collection or alias.
     *
     * @param string $base Base collection prefix.
     * @param string[] $allcollections Existing physical collection names in Typesense.
     * @param string|null $requested Optional explicit alias name.
     * @param array $existingaliases Existing alias names or alias definition arrays from list_aliases().
     * @return string
     * @throws \InvalidArgumentException When the requested explicit alias name already exists.
     */
    public static function derive_new_alias_name(
        string $base,
        array $allcollections,
        ?string $requested = null,
        array $existingaliases = []
    ): string {
        $taken = array_fill_keys(array_map('strval', $allcollections), true);
        foreach ($existingaliases as $alias) {
            $name = is_array($alias) ? (string)($alias['name'] ?? '') : (string)$alias;
            if ($name !== '') {
                $taken[$name] = true;
            }
        }
        if ($requested !== null && trim($requested) !== '') {
            $candidate = trim($requested);
            if (isset($taken[$candidate])) {
                throw new \InvalidArgumentException(
                    "Requested alias name '{$candidate}' collides with an existing collection or alias."
                );
            }
            return $candidate;
        }
        $candidate = $base . '_live';
        $suffix = 2;
        while (isset($taken[$candidate])) {
            $candidate = $base . '_live_' . $suffix++;
        }
        return $candidate;
    }

    /**
     * Check whether a rollback target is the base collection or one of its timestamped rebuilds.
     *
     * @param string $collectionname Proposed physical rollback target.
     * @param string $base Base collection prefix.
     * @return bool
     */
    public static function rollback_target_matches_base(string $collectionname, string $base): bool {
        if ($base === '') {
            return false;
        }
        return $collectionname === $base ||
            preg_match('/^' . preg_quote($base, '/') . '_\d{14}$/', $collectionname) === 1;
    }

    /**
     * Find all Typesense aliases whose collection_name points to the given physical collection.
     *
     * @param array[] $aliases Alias records returned by client::list_aliases().
     * @param string $collectionname Target physical collection name.
     * @return string[] Sorted alias names referencing $collectionname.
     */
    public static function find_aliases_targeting(array $aliases, string $collectionname): array {
        $matches = [];
        foreach ($aliases as $alias) {
            if (!is_array($alias)) {
                continue;
            }
            $name = (string)($alias['name'] ?? '');
            $target = (string)($alias['collection_name'] ?? '');
            if ($name !== '' && $target === $collectionname) {
                $matches[] = $name;
            }
        }
        sort($matches);
        return array_values(array_unique($matches));
    }

    /**
     * Check whether Moodle background indexing, area re-indexing, or Pro embedding tasks are active/queued.
     *
     * @return array{active:bool, reasons:string[]}
     */
    public static function check_indexing_active(): array {
        global $DB;
        $reasons = [];
        try {
            $task = \core\task\manager::get_scheduled_task(\core\task\search_index_task::class);
            if ($task && !$task->get_disabled()) {
                $reasons[] = 'Scheduled task \\core\\task\\search_index_task is enabled';
            }
        } catch (\Throwable $e) {
            $reasons[] = 'Unable to verify the scheduled search indexing task: ' . $e->getMessage();
        }
        $queued = engine::get_queued_reindex_tasks();
        if (!empty($queued)) {
            $reasons[] = count($queued) . ' fast_reindex_area_adhoc_task item(s) queued or running';
        }
        $activearea = (string)get_config('search_typesense', 'active_reindex_area');
        if ($activearea !== '') {
            $reasons[] = "active_reindex_area is '{$activearea}'";
        }
        try {
            $proclasses = [
                '\\local_typesensepro\\task\\generate_embeddings_adhoc_task',
                'local_typesensepro\\task\\generate_embeddings_adhoc_task',
            ];
            $procount = (int)$DB->count_records_select(
                'task_adhoc',
                'classname IN (?, ?)',
                $proclasses
            );
            if ($procount > 0) {
                $reasons[] = "{$procount} local_typesensepro generate_embeddings_adhoc_task item(s) queued or running";
            }
        } catch (\Throwable $e) {
            $reasons[] = 'Unable to verify queued local_typesensepro embedding tasks: ' . $e->getMessage();
        }
        foreach (pro_bridge::get_active_indexing_reasons() as $proreason) {
            if (!in_array($proreason, $reasons, true)) {
                $reasons[] = $proreason;
            }
        }
        return [
            'active' => !empty($reasons),
            'reasons' => $reasons,
        ];
    }
}
