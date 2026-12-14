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
 * What the semantic sync has already written: the time each area was indexed up to, and the courses it has covered.
 *
 * @package     search_elastic
 * @copyright   2026 Catalyst IT
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class sync_state {
    /** @var string Plugin config name holding the state as JSON. */
    private const CONFIG = 'semanticsyncstate';

    /**
     * Get the state.
     *
     * @return array ['areas' => areaid => time indexed up to, 'courses' => int[] course ids covered].
     */
    public static function get(): array {
        $state = json_decode((string) get_config('search_elastic', self::CONFIG), true);

        return [
            'areas' => is_array($state['areas'] ?? null) ? $state['areas'] : [],
            'courses' => array_map('intval', is_array($state['courses'] ?? null) ? $state['courses'] : []),
        ];
    }

    /**
     * Save the state.
     *
     * @param array $state As returned by {@see get()}.
     */
    public static function save(array $state): void {
        set_config(self::CONFIG, json_encode($state), 'search_elastic');
    }

    /**
     * Forget everything, so the next sync indexes all content again.
     */
    public static function reset(): void {
        unset_config(self::CONFIG, 'search_elastic');
    }

    /**
     * Forget one area, so the next sync indexes it again from the start.
     *
     * @param string $areaid
     */
    public static function forget_area(string $areaid): void {
        $state = self::get();
        if (isset($state['areas'][$areaid])) {
            unset($state['areas'][$areaid]);
            self::save($state);
        }
    }
}
