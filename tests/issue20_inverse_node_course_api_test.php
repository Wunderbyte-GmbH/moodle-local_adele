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

use advanced_testcase;

/**
 * The inverse read API (#20): learning paths with a course as a node course; host embeddings and
 * names of several paths at once.
 *
 * @package    local_adele
 * @category   test
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_adele\enrol_state::get_learningpaths_with_node_course
 * @covers     \local_adele\enrol_state::get_node_courseids_of_path
 * @covers     \local_adele\enrol_state::get_host_embeddings_for_paths
 * @covers     \local_adele\enrol_state::get_learningpath_names
 * @covers     \local_adele\node_index
 */
final class issue20_inverse_node_course_api_test extends advanced_testcase {
    /**
     * A path with the given node courses, the first one as starting node.
     *
     * @param array $nodes Per node: the course ids of the node (a stack has several).
     * @param string $name The name.
     * @return int The path id.
     */
    private function path(array $nodes, string $name): int {
        global $DB;
        $tree = [];
        foreach (array_values($nodes) as $i => $courseids) {
            $tree[] = ['id' => 'dndnode_' . ($i + 1), 'type' => 'custom',
                'parentCourse' => $i === 0 ? ['starting_node'] : ['dndnode_' . $i],
                'data' => ['course_node_id' => array_map('intval', $courseids)]];
        }
        $id = (int) $DB->insert_record('local_adele_learning_paths', (object) [
            'name' => $name, 'description' => '', 'timecreated' => time(), 'timemodified' => time(),
            'createdby' => get_admin()->id, 'json' => json_encode(['tree' => ['nodes' => $tree, 'edges' => []]]),
        ]);
        // Written past local_adele's API: the index is refreshed by hand, as the contract says.
        node_index::refresh($id);
        return $id;
    }

    /**
     * The JSON of a path with the given node courses.
     *
     * @param array $nodes Per node: course ids.
     * @return string
     */
    private function json(array $nodes): string {
        $tree = [];
        foreach (array_values($nodes) as $i => $courseids) {
            $tree[] = ['id' => 'dndnode_' . ($i + 1), 'type' => 'custom',
                'parentCourse' => $i === 0 ? ['starting_node'] : ['dndnode_' . $i],
                'data' => ['course_node_id' => array_map('intval', $courseids), 'course_node_name' => ['x']]];
        }
        return json_encode(['tree' => ['nodes' => $tree, 'edges' => []]]);
    }

    /**
     * Saved, changed, duplicated and deleted through local_adele's own API: the index follows.
     *
     * @return void
     */
    public function test_index_follows_the_api(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $gen = $this->getDataGenerator();
        $z = (int) $gen->create_course()->id;
        $y = (int) $gen->create_course()->id;
        $saved = learning_paths::save_learning_path(['learningpathid' => 0, 'name' => 'Gespeichert',
            'description' => '', 'image' => '', 'json' => $this->json([[$z]]), 'userid' => get_admin()->id]);
        $lpid = (int) $saved->id;
        $this->assertSame([$lpid], enrol_state::get_learningpaths_with_node_course($z));

        learning_paths::save_learning_path(['learningpathid' => $lpid, 'name' => 'Gespeichert', 'description' => '',
            'image' => '', 'json' => $this->json([[$y]])]);
        $this->assertSame([], enrol_state::get_learningpaths_with_node_course($z));
        $this->assertSame([$lpid], enrol_state::get_learningpaths_with_node_course($y));

        learning_paths::update_learning_path(['id' => $lpid, 'json' => $this->json([[$z], [$y]])]);
        $this->assertSame([$lpid], enrol_state::get_learningpaths_with_node_course($z));

        learning_paths::delete_learning_path(['learningpathid' => $lpid, 'name' => 'Gespeichert']);
        $this->assertSame([], enrol_state::get_learningpaths_with_node_course($z));
        $this->assertSame(0, $DB->count_records(node_index::TABLE, ['learningpathid' => $lpid]));
    }

    /**
     * Written past the API: a stale row is never answered and never repaired by the reader (the
     * API only reads, N04); a missing row is missing until refresh() or the daily rebuild.
     * Unknown and deleted courses are the node course of no path.
     *
     * @return void
     */
    public function test_drift_deleted_course_and_rebuild(): void {
        global $DB;
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $z = (int) $gen->create_course()->id;
        $y = (int) $gen->create_course()->id;
        $a = $this->path([[$z]], 'A');

        // Stale: the JSON no longer names Z. Left out, and left as it is.
        $DB->set_field('local_adele_learning_paths', 'json', $this->json([[$y]]), ['id' => $a]);
        $this->assertSame([], enrol_state::get_learningpaths_with_node_course($z));
        $this->assertTrue(
            $DB->record_exists(node_index::TABLE, ['learningpathid' => $a, 'courseid' => $z]),
            'The reader does not write: the stale row is still there.'
        );
        $this->assertSame([], enrol_state::get_learningpaths_with_node_course($y), 'Missing until refreshed.');
        $this->assertSame(1, node_index::rebuild());
        $this->assertFalse($DB->record_exists(node_index::TABLE, ['learningpathid' => $a, 'courseid' => $z]));
        $this->assertSame([$a], enrol_state::get_learningpaths_with_node_course($y));
        // Missing: a course added past the API.
        $x = (int) $gen->create_course()->id;
        $DB->set_field('local_adele_learning_paths', 'json', $this->json([[$y], [$x]]), ['id' => $a]);
        $this->assertSame([], enrol_state::get_learningpaths_with_node_course($x));
        $this->assertSame([$y, $x], node_index::refresh($a), 'Sorted; Y was created before X.');
        $this->assertSame([$a], enrol_state::get_learningpaths_with_node_course($x));
        $this->assertSame(0, node_index::rebuild(), 'A rebuild finds nothing more.');

        // A path deleted past the API: never answered; its rows go with the rebuild.
        $b = $this->path([[$y]], 'B');
        $DB->delete_records('local_adele_learning_paths', ['id' => $b]);
        $this->assertSame([$a], enrol_state::get_learningpaths_with_node_course($y));
        $this->assertSame(1, node_index::rebuild());
        $this->assertSame(0, $DB->count_records(node_index::TABLE, ['learningpathid' => $b]));

        // Unknown and deleted course.
        $this->assertSame([], enrol_state::get_learningpaths_with_node_course(987654321));
        delete_course($y, false);
        $this->assertSame([], enrol_state::get_learningpaths_with_node_course($y));
        $this->assertSame(
            [$y, $x],
            enrol_state::get_node_courseids_of_learningpath($a),
            'The path still names the deleted course; the inverse question has no answer for it.'
        );
    }

    /**
     * The read API writes nothing (N04): not on a stale row, not on a missing one, not on a deleted
     * course - the index table and the path table are byte for byte as before.
     *
     * @return void
     */
    public function test_read_api_never_writes(): void {
        global $DB;
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $z = (int) $gen->create_course()->id;
        $y = (int) $gen->create_course()->id;
        $a = $this->path([[$z]], 'A');
        $b = $this->path([[$y]], 'B');
        $DB->set_field('local_adele_learning_paths', 'json', $this->json([[$y]]), ['id' => $a]);
        $DB->set_field('local_adele_learning_paths', 'json', $this->json([[$y], [$z]]), ['id' => $b]);
        $fingerprint = fn() => sha1(json_encode([
            array_values($DB->get_records(node_index::TABLE, null, 'id')),
            array_values($DB->get_records('local_adele_learning_paths', null, 'id')),
        ]));
        $before = $fingerprint();
        $this->assertSame([], enrol_state::get_learningpaths_with_node_course($z));
        $this->assertSame([$b], enrol_state::get_learningpaths_with_node_course($y));
        $this->assertSame([], enrol_state::get_learningpaths_with_node_course(987654321));
        $this->assertSame($before, $fingerprint());
    }

    /**
     * A path and its rows are one write: if the write fails, neither changes (N04); a save through
     * the API leaves no row missing - not even for a moment after the commit.
     *
     * @return void
     */
    public function test_write_is_atomic(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $gen = $this->getDataGenerator();
        $z = (int) $gen->create_course()->id;
        $y = (int) $gen->create_course()->id;
        $a = $this->path([[$z]], 'A');
        $this->preventResetByRollback();
        try {
            node_index::write($a, function () use ($DB, $a, $y) {
                $DB->set_field('local_adele_learning_paths', 'json', $this->json([[$y]]), ['id' => $a]);
                throw new \coding_exception('the write fails');
            });
            $this->fail('The failure must reach the caller.');
        } catch (\coding_exception $e) {
            $this->assertStringContainsString('the write fails', $e->getMessage());
        }
        $this->assertSame([$z], enrol_state::get_node_courseids_of_learningpath($a), 'The JSON is as before.');
        $this->assertSame([$a], enrol_state::get_learningpaths_with_node_course($z), 'The rows are as before.');
        // Saved through the API: found at once.
        $saved = learning_paths::save_learning_path(['learningpathid' => 0, 'name' => 'Neu', 'description' => '',
            'image' => '', 'json' => $this->json([[$y]]), 'userid' => get_admin()->id]);
        $this->assertSame([(int) $saved->id], enrol_state::get_learningpaths_with_node_course($y));
    }

    /**
     * The rebuild indexes the JSON stored when it reaches a path - not a copy read before (N04):
     * a save that lands after the rebuild read its list is what the index shows.
     *
     * @return void
     */
    public function test_rebuild_reads_the_json_stored_now(): void {
        global $DB;
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $z = (int) $gen->create_course()->id;
        $y = (int) $gen->create_course()->id;
        $a = $this->path([[$z]], 'A');
        node_index::set_test_hook(function (string $point, int $lpid) use ($DB, $a, $y) {
            if ($point === 'listed') {
                // Saved after the rebuild read its list, before it reaches the path.
                $DB->set_field('local_adele_learning_paths', 'json', $this->json([[$y]]), ['id' => $a]);
            }
        });
        try {
            node_index::rebuild();
        } finally {
            node_index::set_test_hook(null);
        }
        $this->assertSame([$a], enrol_state::get_learningpaths_with_node_course($y));
        $this->assertSame([], enrol_state::get_learningpaths_with_node_course($z));
        $this->assertSame([$y], array_map('intval', $DB->get_fieldset_select(
            node_index::TABLE,
            'courseid',
            'learningpathid = ?',
            [$a]
        )));
    }

    /**
     * Every path with the course in any node, deduplicated, whether or not anybody is subscribed;
     * a course whose id is only a substring of another id is not matched; deleted paths are gone.
     *
     * @return void
     */
    public function test_paths_with_node_course(): void {
        global $DB;
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $z = (int) $gen->create_course()->id;
        $other = (int) $gen->create_course()->id;
        $a = $this->path([[$z], [$other], [$z, $other]], 'A');
        $b = $this->path([[$other], [$z]], 'B');
        $c = $this->path([[$other]], 'C');
        // An id that contains Z's id as a substring must not match by the LIKE alone.
        $d = $this->path([[(int) ($z . '0')], [(int) ('9' . $z)]], 'D');

        $this->assertSame([$a, $b], enrol_state::get_learningpaths_with_node_course($z));
        $this->assertSame([$a, $b, $c], enrol_state::get_learningpaths_with_node_course($other));
        $this->assertSame([], enrol_state::get_learningpaths_with_node_course(0));
        unset($d);

        $DB->delete_records('local_adele_learning_paths', ['id' => $b]);
        $this->assertSame([$a], enrol_state::get_learningpaths_with_node_course($z));
    }

    /**
     * The node list agrees with mod_adele's reading of all nodes (option 3) for every path.
     *
     * @return void
     */
    public function test_node_list_agrees_with_host_policy(): void {
        global $DB;
        $this->resetAfterTest();
        if (!class_exists(\mod_adele\local\host_policy::class)) {
            $this->markTestSkipped('mod_adele is required.');
        }
        $gen = $this->getDataGenerator();
        $ids = [];
        for ($i = 0; $i < 4; $i++) {
            $ids[] = (int) $gen->create_course()->id;
        }
        $this->path([[$ids[0]], [$ids[1], $ids[2]], [$ids[0]]], 'P1');
        $this->path([[$ids[3]]], 'P2');
        foreach ($DB->get_records('local_adele_learning_paths') as $lp) {
            $ours = enrol_state::get_node_courseids_of_path($lp->json);
            $theirs = \mod_adele\local\host_policy::get_node_courseids($lp, '3');
            sort($ours);
            sort($theirs);
            $this->assertSame($theirs, $ours, $lp->name);
        }
    }

    /**
     * Host embeddings of several paths equal the single-path reading; names in one call.
     *
     * @return void
     */
    public function test_batch_embeddings_and_names(): void {
        global $DB;
        $this->resetAfterTest();
        if (!class_exists(\mod_adele\local\host_policy::class)) {
            $this->markTestSkipped('mod_adele is required.');
        }
        $gen = $this->getDataGenerator();
        $z = (int) $gen->create_course()->id;
        $h1 = (int) $gen->create_course()->id;
        $h2 = (int) $gen->create_course()->id;
        $a = $this->path([[$z]], 'Pfad A');
        $b = $this->path([[$z]], 'Pfad B');
        $none = $this->path([[$z]], 'Pfad ohne Host');
        foreach ([[$a, $h1, '1'], [$a, $h2, '2,3'], [$b, $h2, '3']] as [$lpid, $course, $list]) {
            $DB->insert_record('adele', (object) ['course' => $course, 'name' => 'LP', 'intro' => '', 'introformat' => 1,
                'learningpathid' => $lpid, 'participantslist' => $list, 'hostenrolmentmode' => 'visible', 'userlist' => 1,
                'view' => 1, 'timecreated' => time(), 'timemodified' => time()]);
        }
        $batch = enrol_state::get_host_embeddings_for_paths([$a, $b, $none, $a]);
        $this->assertSame([$a, $b], array_keys($batch));
        foreach ([$a, $b] as $lpid) {
            $this->assertEquals(enrol_state::get_host_embeddings($lpid), $batch[$lpid]);
        }
        $this->assertSame(
            [$a => 'Pfad A', $none => 'Pfad ohne Host'],
            enrol_state::get_learningpath_names([$none, $a, 999999])
        );
    }
}
