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

/**
 * Selects the search areas that semantic search uses when it has its own list of areas.
 *
 * @package    search_elastic
 * @copyright  2026 Catalyst IT
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(dirname(__FILE__) . '/../../../config.php');
require_once($CFG->libdir . '/adminlib.php');

use search_elastic\local\semantic\area_scope;

admin_externalpage_setup('search_elastic_semanticareas');

$areaid = optional_param('areaid', null, PARAM_ALPHANUMEXT);
$action = optional_param('action', null, PARAM_ALPHA);
$pageurl = new moodle_url('/search/engine/elastic/semanticareas.php');
$PAGE->set_url($pageurl);

if ($action && $areaid) {
    require_sesskey();
    if (!in_array($action, ['enable', 'disable']) || \core_search\manager::get_search_area($areaid) === false) {
        throw new moodle_exception('invalidrequest');
    }
    area_scope::set_enabled($areaid, $action === 'enable');
    redirect($pageurl);
}

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('semanticareas', 'search_elastic'));
if (!area_scope::is_custom()) {
    $settingurl = new moodle_url('/admin/settings.php', ['section' => 'search_elastic_semanticsettings']);
    echo $OUTPUT->notification(get_string('semanticareasnotactive', 'search_elastic', $settingurl->out()), 'warning');
}
echo html_writer::tag('p', get_string('semanticareas_desc', 'search_elastic'));

$selected = area_scope::get_selected();
$table = new html_table();
$table->head = [
    get_string('searcharea', 'search'),
    get_string('semanticareasenabled', 'search_elastic'),
    get_string('semanticareasglobal', 'search_elastic'),
];
$table->attributes['class'] = 'admintable generaltable';
foreach (\core_search\manager::get_search_areas_list() as $id => $area) {
    $enabled = in_array($id, $selected);
    $action = $enabled ? 'disable' : 'enable';
    $icon = $enabled ? 't/hide' : 't/show';
    $toggle = $OUTPUT->action_icon(
        new moodle_url($pageurl, ['areaid' => $id, 'action' => $action, 'sesskey' => sesskey()]),
        new pix_icon($icon, get_string($action))
    );
    $global = $area->is_enabled() ? get_string('yes') : get_string('no');
    $table->data[] = [$area->get_visible_name(), $toggle, $global];
}
echo html_writer::table($table);

echo $OUTPUT->footer();
