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
 * Unit tests for collection rebuild safety guards and alias/schema helpers.
 *
 * @package    search_typesense
 * @category   test
 * @copyright  2026 Christopher Murad <chrismurad@mfgrpllc.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace search_typesense;

/**
 * Tests for \search_typesense\rebuild_helper.
 *
 * @package    search_typesense
 * @category   test
 * @copyright  2026 Christopher Murad <chrismurad@mfgrpllc.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \search_typesense\rebuild_helper
 */
final class rebuild_helper_test extends \advanced_testcase {
    /**
     * RAM headroom check refuses when metrics are missing or below 1.5x RSS, and allows --empty.
     *
     * @return void
     */
    public function test_evaluate_ram_headroom(): void {
        // Empty mode always passes without requiring side-by-side RAM.
        $emptyres = rebuild_helper::evaluate_ram_headroom(['status' => 'restricted'], true);
        $this->assertTrue($emptyres['ok']);

        // Missing/restricted metrics must fail closed for side-by-side copy.
        $restricted = rebuild_helper::evaluate_ram_headroom(['status' => 'restricted', 'error' => 'Forbidden'], false);
        $this->assertFalse($restricted['ok']);

        // 1.5x RSS required: 1.0 GB RSS needs 1.5 GB free; 1.2 GB free is rejected.
        $gb = 1024 * 1024 * 1024;
        $tight = rebuild_helper::evaluate_ram_headroom([
            'status' => 'ok',
            'mem_total_bytes' => 4.0 * $gb,
            'mem_used_bytes' => 2.8 * $gb,
            'ts_resident_bytes' => 1.0 * $gb,
        ], false);
        $this->assertFalse($tight['ok']);

        // 2.0 GB free >= 1.5 GB required passes.
        $roomy = rebuild_helper::evaluate_ram_headroom([
            'status' => 'ok',
            'mem_total_bytes' => 4.0 * $gb,
            'mem_used_bytes' => 2.0 * $gb,
            'ts_resident_bytes' => 1.0 * $gb,
        ], false);
        $this->assertTrue($roomy['ok']);
    }

    /**
     * Disk headroom check enforces floor and estimated export size.
     *
     * @return void
     */
    public function test_evaluate_disk_headroom(): void {
        $this->assertFalse(rebuild_helper::evaluate_disk_headroom(false, 1000)['ok']);
        $this->assertFalse(rebuild_helper::evaluate_disk_headroom(50 * 1024 * 1024, 1000)['ok']);
        $this->assertTrue(rebuild_helper::evaluate_disk_headroom(500 * 1024 * 1024, 10000, 100 * 1024 * 1024)['ok']);
    }

    /**
     * Orphan finder locates leftover timestamped rebuild collections while excluding the active one.
     *
     * @return void
     */
    public function test_find_orphan_collections(): void {
        $all = [
            'moodle',
            'moodle_20261208010101',
            'moodle_20261208020202',
            'other_20261208010101',
        ];
        $this->assertSame(
            ['moodle_20261208010101'],
            rebuild_helper::find_orphan_collections($all, 'moodle', 'moodle_20261208020202')
        );
    }

    /**
     * Schema merge preserves extra fields (such as Pro embedding) and alias naming avoids collisions.
     *
     * @return void
     */
    public function test_merge_schema_and_alias_naming(): void {
        $target = [
            ['name' => 'id', 'type' => 'string'],
            ['name' => 'title', 'type' => 'string', 'stem' => true],
        ];
        $existing = [
            ['name' => 'id', 'type' => 'string'],
            ['name' => 'title', 'type' => 'string', 'stem' => false],
            ['name' => 'embedding', 'type' => 'float[]', 'num_dim' => 1536, 'optional' => true],
        ];
        $merged = rebuild_helper::merge_schema_fields($target, $existing);
        $names = array_column($merged, 'name');
        $this->assertSame(['id', 'title', 'embedding'], $names);
        $this->assertTrue($merged[1]['stem']);

        $this->assertSame('moodle_live', rebuild_helper::derive_new_alias_name('moodle', ['moodle']));
        $this->assertSame('moodle_live_2', rebuild_helper::derive_new_alias_name('moodle', ['moodle', 'moodle_live']));
    }
}
