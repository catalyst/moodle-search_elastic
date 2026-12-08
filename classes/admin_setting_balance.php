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

namespace search_elastic;

/**
 * A 0 to 100 slider: left is all semantic, right is all keyword.
 *
 * @package     search_elastic
 * @copyright   2026 Catalyst IT
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class admin_setting_balance extends \admin_setting_configtext {
    /**
     * Constructor.
     *
     * @param string $name
     * @param string $visiblename
     * @param string $description
     * @param int $default
     */
    public function __construct($name, $visiblename, $description, $default) {
        parent::__construct($name, $visiblename, $description, $default, PARAM_INT);
    }

    #[\Override]
    public function validate($data) {
        if (!preg_match('/^\d+$/', (string) $data) || $data > 100) {
            return get_string('validateerror', 'admin');
        }
        return true;
    }

    #[\Override]
    public function output_html($data, $query = '') {
        $id = $this->get_id();
        $value = (int) $data;
        $slider = \html_writer::empty_tag('input', [
            'type' => 'range', 'min' => 0, 'max' => 100, 'value' => $value, 'class' => 'form-range w-50',
            'id' => $id, 'name' => $this->get_full_name(),
            'oninput' => "document.getElementById('{$id}-value').textContent = this.value + '%'",
        ]);
        $label = \html_writer::span(get_string('balance_semantic', 'search_elastic'), 'me-2') . $slider .
            \html_writer::span(get_string('balance_keyword', 'search_elastic'), 'ms-2') .
            \html_writer::span($value . '%', 'ms-3 fw-bold', ['id' => $id . '-value']);

        return format_admin_setting($this, $this->visiblename, \html_writer::div($label, 'd-flex align-items-center'),
            $this->description, true, '', $this->get_defaultsetting(), $query);
    }
}
