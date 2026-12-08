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
 * Search area test fixture under a valid \search\ namespace segment for PHPUnit tests.
 *
 * @package    search_typesense
 * @category   test
 * @copyright  2026 Christopher Murad <chrismurad@mfgrpllc.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace search_typesense\search;


/**
 * Minimal search area fixture whose namespace satisfies \core_search\base::__construct().
 *
 * @package    search_typesense
 * @category   test
 * @copyright  2026 Christopher Murad <chrismurad@mfgrpllc.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class mock_search_area extends \core_search\base {
    /**
     * Grant access to all test items.
     *
     * @param int $id Item ID.
     * @return int
     */
    public function check_access($id) {
        return \core_search\manager::ACCESS_GRANTED;
    }

    /**
     * Return a dummy document URL.
     *
     * @param \core_search\document $doc Document.
     * @return \moodle_url
     */
    public function get_doc_url(\core_search\document $doc) {
        return new \moodle_url('/mod/page/view.php', ['id' => 1]);
    }

    /**
     * Return a dummy context URL.
     *
     * @param \core_search\document $doc Document.
     * @return \moodle_url
     */
    public function get_context_url(\core_search\document $doc) {
        return new \moodle_url('/mod/page/view.php', ['id' => 1]);
    }

    /**
     * Unused stub for recordset.
     *
     * @param int $modifiedfrom Timestamp.
     * @param \context|null $context Optional context.
     * @return \moodle_recordset|null
     */
    public function get_document_recordset($modifiedfrom = 0, ?\context $context = null) {
        return null;
    }

    /**
     * Unused stub for document building.
     *
     * @param \stdClass $record Record.
     * @param array $options Options.
     * @return \core_search\document|false
     */
    public function get_document($record, $options = []) {
        return false;
    }
}
