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
 * The index is derived data, kept with the path (re-audit 2026120101, N04):
 * - Every writer of a path's JSON goes through write() or insert(): the path lock (one lock per
 *   path), then one transaction with the write and the index rows of the JSON as stored, commit,
 *   unlock. Lock order: path lock, then the transaction; nothing else is locked inside.
 * - refresh() and rebuild() take the same lock and always read the JSON stored at that moment - never
 *   a copy read earlier - so concurrent saves, deletes, refreshes and rebuilds serialise per path:
 *   no lost row, no duplicate-key error, no stale rebuild.
 * - The read API (enrol_state::get_learningpaths_with_node_course()) only reads: a hit whose JSON
 *   no longer names the course is left out, never repaired there. Rows of JSON written past
 *   local_adele (other code writing the table directly) are put right by the daily task
 *   rebuild_node_index or by refresh(); until then such a path may be missing, never wrongly
 *   present. After a save through local_adele no row is missing.
 *
 * @package     local_adele
 * @copyright   2026 Wunderbyte GmbH
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class node_index {
    /** @var string The table. */
    const TABLE = 'local_adele_lp_nodes';

    /** @var int Seconds to wait for the lock of a path. */
    const LOCK_TIMEOUT = 30;

    /** @var callable|null Test seam: called with a point name while the lock is held. */
    private static $hook = null;

    /**
     * Install a test seam (PHPUnit and the integration scripts only): called at 'locked' (lock
     * held, before the stored JSON is read) with the path id, and at 'listed' (rebuild: the list of
     * paths read, no lock held) with 0.
     *
     * @param callable|null $hook The callable, null to remove it.
     * @return void
     */
    public static function set_test_hook(?callable $hook): void {
        self::$hook = $hook;
    }

    /**
     * Write a path and its index as one: path lock, transaction, $write, index rows from the JSON
     * as stored then, commit, unlock.
     *
     * @param int $learningpathid The path.
     * @param callable $write Writes the path (update or delete); its return value is returned.
     * @return mixed
     */
    public static function write(int $learningpathid, callable $write) {
        $lock = self::lock($learningpathid);
        try {
            return self::in_transaction(function () use ($learningpathid, $write) {
                $result = $write();
                self::sync($learningpathid);
                return $result;
            });
        } finally {
            $lock->release();
        }
    }

    /**
     * Insert a new path and index it before the commit: nobody sees the path without its rows.
     *
     * @param callable $insert Inserts the path and returns its id.
     * @return int The id.
     */
    public static function insert(callable $insert): int {
        $lock = null;
        try {
            return self::in_transaction(function () use ($insert, &$lock) {
                $id = (int) $insert();
                $lock = self::lock($id);
                self::sync($id);
                return $id;
            });
        } finally {
            if ($lock) {
                $lock->release();
            }
        }
    }

    /**
     * Bring the rows of one path in line with its JSON as stored now; remove them when the path is
     * gone. For code that wrote the JSON past local_adele, the rebuild and tests.
     *
     * @param int $learningpathid The path.
     * @param string|null $json Ignored since 2026120200: the stored JSON is read under the lock.
     * @return int[] The node courses now indexed.
     */
    public static function refresh(int $learningpathid, ?string $json = null): array {
        if ($learningpathid <= 0) {
            return [];
        }
        $lock = self::lock($learningpathid);
        try {
            return self::in_transaction(fn() => self::sync($learningpathid)[1]);
        } finally {
            $lock->release();
        }
    }

    /**
     * Remove the rows of a path (under its lock).
     *
     * @param int $learningpathid The path.
     * @return void
     */
    public static function remove(int $learningpathid): void {
        global $DB;
        $lock = self::lock($learningpathid);
        try {
            $DB->delete_records(self::TABLE, ['learningpathid' => $learningpathid]);
        } finally {
            $lock->release();
        }
    }

    /**
     * Rebuild the whole index: every path and every indexed path id refreshed under its lock from
     * the JSON stored at that moment. For the upgrade and the daily repair, never on a request.
     *
     * @param callable|null $trace Receives one line per changed path.
     * @return int Paths whose rows changed.
     */
    public static function rebuild(?callable $trace = null): int {
        global $DB;
        $ids = array_map('intval', $DB->get_fieldset_sql(
            'SELECT id FROM {local_adele_learning_paths}
              UNION SELECT DISTINCT learningpathid FROM {' . self::TABLE . '}'
        ));
        sort($ids);
        if (self::$hook) {
            (self::$hook)('listed', 0);
        }
        $changed = 0;
        foreach ($ids as $lpid) {
            $lock = self::lock($lpid);
            try {
                [$didchange, $courses, $exists] = self::in_transaction(fn() => self::sync($lpid));
            } finally {
                $lock->release();
            }
            if ($didchange) {
                $changed++;
                if ($trace) {
                    $trace($exists ? "learning path {$lpid}: node courses " . implode(',', $courses)
                        : "learning path {$lpid}: gone, rows removed");
                }
            }
        }
        return $changed;
    }

    /**
     * The rows of a path from its JSON as stored now (caller holds the lock and a transaction).
     *
     * @param int $learningpathid The path.
     * @return array [bool changed, int[] node courses, bool path exists]
     */
    private static function sync(int $learningpathid): array {
        global $DB;
        if (self::$hook) {
            (self::$hook)('locked', $learningpathid);
        }
        $stored = $DB->get_field('local_adele_learning_paths', 'json', ['id' => $learningpathid]);
        $wanted = $stored === false ? [] : array_flip(enrol_state::get_node_courseids_of_path((string) $stored));
        $have = $DB->get_records_menu(self::TABLE, ['learningpathid' => $learningpathid], '', 'courseid, id');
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
        $courses = array_map('intval', array_keys($wanted));
        sort($courses);
        return [(bool) ($gone || $new), $courses, $stored !== false];
    }

    /**
     * Run $work in a delegated transaction: committed when it returns, rolled back when it throws.
     *
     * @param callable $work The work.
     * @return mixed Its return value.
     */
    private static function in_transaction(callable $work) {
        global $DB;
        $transaction = $DB->start_delegated_transaction();
        try {
            $result = $work();
        } catch (\Throwable $e) {
            $transaction->rollback($e);
        }
        $transaction->allow_commit();
        return $result;
    }

    /**
     * The lock of one path.
     *
     * @param int $learningpathid The path.
     * @return \core\lock\lock
     * @throws \moodle_exception When it cannot be had in time.
     */
    private static function lock(int $learningpathid): \core\lock\lock {
        $factory = \core\lock\lock_config::get_lock_factory('local_adele_lp_nodes');
        $lock = $factory->get_lock('path' . $learningpathid, self::LOCK_TIMEOUT);
        if (!$lock) {
            throw new \moodle_exception('error_lpnodes_lock', 'local_adele', '', $learningpathid);
        }
        return $lock;
    }
}
