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

namespace local_adele\task;

use local_adele\node_index;

/**
 * Daily repair of the inverse node index (#20): any drift (a path's JSON written past
 * local_adele\node_index) is corrected; rows of vanished paths are removed.
 *
 * @package     local_adele
 * @copyright   2026 Wunderbyte GmbH
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class rebuild_node_index extends \core\task\scheduled_task {
    /**
     * Task name shown in the admin UI.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('task_rebuild_node_index', 'local_adele');
    }

    /**
     * Run the repair.
     *
     * @return void
     */
    public function execute(): void {
        $changed = node_index::rebuild(function (string $line): void {
            mtrace('local_adele node index: ' . $line);
        });
        mtrace("local_adele node index: {$changed} path(s) corrected.");
    }
}
