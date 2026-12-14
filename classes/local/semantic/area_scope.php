<?php
// This file is part of Moodle - http://moodle.org/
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
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace search_elastic\local\semantic;

/**
 * The search areas whose content belongs in the semantic index.
 *
 * By default these are the globally enabled search areas. When custom areas are switched on, only the areas selected
 * for semantic search are used, whether or not they are enabled globally.
 *
 * @package     search_elastic
 * @copyright   2026 Catalyst IT
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class area_scope {
    /**
     * Whether semantic search uses its own list of areas.
     *
     * @return bool
     */
    public static function is_custom(): bool {
        return (bool) get_config('search_elastic', 'semanticcustomareas');
    }

    /**
     * Area ids selected for semantic search. Only used when custom areas are on.
     *
     * @return string[]
     */
    public static function get_selected(): array {
        return array_values(array_filter(explode(',', (string) get_config('search_elastic', 'semanticareas'))));
    }

    /**
     * Select or deselect an area for semantic search.
     *
     * @param string $areaid
     * @param bool $enabled
     */
    public static function set_enabled(string $areaid, bool $enabled): void {
        $selected = array_diff(self::get_selected(), [$areaid]);
        if ($enabled) {
            $selected[] = $areaid;
        }
        set_config('semanticareas', implode(',', $selected), 'search_elastic');
    }

    /**
     * Ids of the areas that belong in the semantic index.
     *
     * @return string[]
     */
    public static function get_areaids(): array {
        if (!self::is_custom()) {
            return array_keys(\core_search\manager::get_search_areas_list(true));
        }

        return array_values(array_intersect(
            array_keys(\core_search\manager::get_search_areas_list()),
            self::get_selected()
        ));
    }
}
