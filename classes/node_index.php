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

namespace local_adele;

/**
 * The inverse node index (#20): which course is a node course of which learning path, as rows of
 * local_adele_lp_nodes (indexed by course). It answers "in which paths is course X a node?" without
 * reading the JSON of every path.
 *
 * The index is derived data. It is written wherever local_adele writes the JSON of a path (save,
 * update, duplicate, edge repair) and removed with the path. Code that writes the JSON of a path
 * directly in the database must call refresh() itself; the daily task rebuild_node_index repairs
 * any drift, and enrol_state::get_learningpaths_with_node_course() checks each hit against the
 * JSON, so a stale row never yields a wrong answer, only a missing one until the next refresh.
 *
 * @package     local_adele
 * @copyright   2026 Wunderbyte GmbH
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class node_index {
    /** @var string The table. */
    const TABLE = 'local_adele_lp_nodes';

    /**
     * Bring the rows of one path in line with its JSON; remove them when the path is gone.
     *
     * @param int $learningpathid The path.
     * @param string|null $json The path's JSON when the caller has it (saves a read).
     * @return int[] The node courses now indexed.
     */
    public static function refresh(int $learningpathid, ?string $json = null): array {
        global $DB;
        if ($learningpathid <= 0) {
            return [];
        }
        if ($json === null) {
            $stored = $DB->get_field('local_adele_learning_paths', 'json', ['id' => $learningpathid]);
            if ($stored === false) {
                self::remove($learningpathid);
                return [];
            }
            $json = (string) $stored;
        }
        $wanted = array_flip(enrol_state::get_node_courseids_of_path($json));
        $have = $DB->get_records_menu(self::TABLE, ['learningpathid' => $learningpathid], '', 'courseid, id');
        $transaction = $DB->start_delegated_transaction();
        $gone = array_diff_key($have, $wanted);
        if ($gone) {
            [$insql, $params] = $DB->get_in_or_equal(array_values($gone));
            $DB->delete_records_select(self::TABLE, "id {$insql}", $params);
        }
        $now = \core\di::get(\core\clock::class)->time();
        $new = [];
        foreach (array_keys(array_diff_key($wanted, $have)) as $courseid) {
            $new[] = (object) ['learningpathid' => $learningpathid, 'courseid' => (int) $courseid, 'timemodified' => $now];
        }
        if ($new) {
            $DB->insert_records(self::TABLE, $new);
        }
        $transaction->allow_commit();
        return array_map('intval', array_keys($wanted));
    }

    /**
     * Remove the rows of a path.
     *
     * @param int $learningpathid The path.
     * @return void
     */
    public static function remove(int $learningpathid): void {
        global $DB;
        $DB->delete_records(self::TABLE, ['learningpathid' => $learningpathid]);
    }

    /**
     * Rebuild the whole index: every path refreshed, rows of vanished paths removed. One pass over
     * the path table - for the upgrade and the daily repair, never on a request.
     *
     * @param callable|null $trace Receives one line per changed path.
     * @return int Paths whose rows changed.
     */
    public static function rebuild(?callable $trace = null): int {
        global $DB;
        $changed = 0;
        $rs = $DB->get_recordset('local_adele_learning_paths', null, 'id', 'id, json');
        foreach ($rs as $path) {
            $before = array_map('intval', $DB->get_fieldset_select(self::TABLE, 'courseid', 'learningpathid = ?', [$path->id]));
            sort($before);
            $after = self::refresh((int) $path->id, (string) $path->json);
            sort($after);
            if ($before !== $after) {
                $changed++;
                if ($trace) {
                    $trace("learning path {$path->id}: node courses " . implode(',', $after));
                }
            }
        }
        $rs->close();
        $orphans = $DB->get_fieldset_sql(
            'SELECT DISTINCT n.learningpathid
               FROM {' . self::TABLE . '} n
          LEFT JOIN {local_adele_learning_paths} p ON p.id = n.learningpathid
              WHERE p.id IS NULL'
        );
        foreach ($orphans as $lpid) {
            self::remove((int) $lpid);
            $changed++;
            if ($trace) {
                $trace("learning path {$lpid}: gone, rows removed");
            }
        }
        return $changed;
    }
}
