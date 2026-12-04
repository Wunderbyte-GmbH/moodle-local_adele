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
use context_system;
use local_adele\event\user_path_updated;
use local_adele\external\get_learningpath;
use local_adele\external\get_lp_user_path_relation;

/**
 * Reading a path does not mean trusting its authors' markup (local_adele #21).
 *
 * The participant's view renders the node feedback and the course descriptions of a node as HTML.
 * An author writes script, an event handler and a javascript: link into them; the learner gets the
 * text and the harmless markup, nothing that runs - through the web services the view calls
 * (stored XSS). The parameters of the reading services are numbers only (reflected XSS). The
 * fields the view prints as text, and the stored path itself, stay as written.
 *
 * @package     local_adele
 * @category    test
 * @copyright   2026 Wunderbyte GmbH
 * @copyright   2026 Ralf Erlebach
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers      \local_adele\output_guard
 * @covers      \local_adele\learning_paths::get_learning_user_relation
 * @covers      \local_adele\external\get_learningpath
 * @runTestsInSeparateProcesses
 */
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
#[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
final class issue21_output_guard_test extends advanced_testcase {
    /** @var string What a hostile author writes into an HTML field. */
    private const PAYLOAD = '<b>Erst Kurs A</b> <img src="x" onerror="window.adelexss=1">'
        . '<script>window.adelexss=2</script><a href="javascript:window.adelexss=3">Link</a>'
        . '<svg onload="window.adelexss=4"></svg>';

    /**
     * Asserts that an HTML text keeps its harmless markup and nothing that runs.
     *
     * @param string $html
     * @param string $where
     * @return void
     */
    private function assert_harmless(string $html, string $where): void {
        $this->assertStringContainsString('<b>Erst Kurs A</b>', $html, $where . ': markup kept');
        $this->assertStringContainsString('Link', $html, $where . ': text kept');
        foreach (['onerror', 'onload', '<script', 'javascript:', 'adelexss'] as $needle) {
            $this->assertStringNotContainsStringIgnoringCase($needle, $html, $where . ': ' . $needle);
        }
    }

    /**
     * A path of two nodes: node 1 completed by its course, with the author's own text for "before";
     * node 2 after node 1, with the author's own text for the access condition. Both nodes carry a
     * course description by the author. Stored for a learner and recomputed as the plugin does.
     *
     * @return array [learner, editor, course, learning path id]
     */
    private function world(): array {
        global $DB;
        $gen = self::getDataGenerator();
        $course = $gen->create_course(['enablecompletion' => 1]);
        $second = $gen->create_course(['enablecompletion' => 1]);
        $learner = $gen->create_and_enrol($course, 'student');
        $editor = $gen->create_and_enrol($course, 'editingteacher');

        $feedback = static fn(string $condition, array $states): array => [
            'id' => $condition . '_feedback',
            'type' => 'feedback',
            'parentCondition' => [$condition],
            'childCondition' => [],
            'data' => array_merge(['label' => 'feedback', 'childCondition' => $condition, 'visibility' => true,
                'information' => self::PAYLOAD], $states),
        ];
        $condition = static fn(string $label, array $value): array => [
            'id' => 'condition_1',
            'parentCondition' => ['starting_condition'],
            'childCondition' => ['condition_1_feedback'],
            'data' => ['label' => $label, 'value' => $value, 'visibility' => true],
        ];
        $node = static fn(string $id, int $courseid, array $restriction): array => [
            'id' => $id,
            'type' => 'custom',
            'parentCourse' => ['starting_node'],
            'childCourse' => [],
            'data' => [
                'course_node_id' => [(string) $courseid],
                'fullname' => 'Knoten ' . $id,
                'node_id' => $id,
                'course_node_id_description' => [(string) $courseid => ['fullname' => 'Kurs', 'description' => self::PAYLOAD]],
            ],
            'restriction' => ['nodes' => $restriction, 'edges' => []],
            'completion' => ['nodes' => [
                $condition('course_completed', ['min_courses' => 1]),
                $feedback('condition_1', [
                    'feedback_before_checkmark' => false, 'feedback_before' => self::PAYLOAD,
                    'feedback_inbetween_checkmark' => false, 'feedback_inbetween' => self::PAYLOAD,
                    'feedback_after_checkmark' => false, 'feedback_after' => self::PAYLOAD,
                ]),
            ], 'edges' => []],
        ];
        $tree = ['tree' => ['edges' => [], 'nodes' => [
            $node('dndnode_1', (int) $course->id, []),
            $node('dndnode_2', (int) $second->id, [
                $condition('parent_courses', ['courses_id' => ['dndnode_1'], 'min_courses' => 1]),
                $feedback('condition_1', ['feedback_before_checkmark' => false, 'feedback_before' => self::PAYLOAD]),
            ]),
        ]], 'modules' => null];

        $now = time();
        $lpid = (int) $DB->insert_record('local_adele_learning_paths', (object) [
            'name' => 'Pfad 21', 'description' => '', 'json' => json_encode($tree),
            'timecreated' => $now, 'timemodified' => $now, 'createdby' => $editor->id,
        ]);
        $DB->insert_record('local_adele_lp_editors', (object) ['learningpathid' => $lpid, 'userid' => $editor->id]);
        $id = (int) $DB->insert_record('local_adele_path_user', (object) [
            'user_id' => $learner->id, 'course_id' => $course->id, 'learning_path_id' => $lpid,
            'status' => 'active', 'json' => json_encode($tree),
            'timecreated' => $now, 'timemodified' => $now, 'createdby' => $learner->id,
        ]);
        $userpath = $DB->get_record('local_adele_path_user', ['id' => $id]);
        $userpath->json = json_decode($userpath->json, true);
        relation_update::updated_single(user_path_updated::create([
            'objectid' => $id,
            'context' => context_system::instance(),
            'other' => ['userpath' => $userpath],
        ]));
        return [$learner, $editor, $course, $lpid];
    }

    /**
     * Every text the view renders as HTML, from a path JSON.
     *
     * @param array $json
     * @return array label => html
     */
    private function html_fields(array $json): array {
        $fields = [];
        $walk = static function ($value, string $label) use (&$walk, &$fields): void {
            if (is_array($value)) {
                foreach ($value as $key => $inner) {
                    if (!(is_string($key) && substr($key, -6) === '_timed')) {
                        $walk($inner, $label . '.' . $key);
                    }
                }
            } else if (is_string($value) && $value !== '') {
                $fields[$label] = $value;
            }
        };
        foreach ($json['tree']['nodes'] as $node) {
            foreach (($node['data']['course_node_id_description'] ?? []) as $key => $course) {
                $fields[$node['id'] . '.course.' . $key] = $course['description'];
            }
            foreach (['completion', 'restriction'] as $part) {
                $walk($node['data']['completion']['feedback'][$part] ?? [], $node['id'] . '.data.' . $part);
            }
        }
        foreach (($json['user_path_relation'] ?? []) as $nodeid => $relation) {
            foreach (['completion', 'restriction'] as $part) {
                $walk($relation['feedback'][$part] ?? [], $nodeid . '.relation.' . $part);
            }
        }
        return $fields;
    }

    /**
     * The learner's own path, through the web service of the participant's view: every HTML field
     * harmless - and the payload did reach them (the test is not empty).
     *
     * @covers \local_adele\output_guard
     * @covers \local_adele\learning_paths::get_learning_user_relation
     */
    public function test_learner_reads_the_path_without_the_authors_scripts(): void {
        global $DB;
        $this->resetAfterTest();
        [$learner, , $course, $lpid] = $this->world();
        $stored = $DB->get_field('local_adele_path_user', 'json', ['user_id' => $learner->id]);
        $this->assertStringContainsString('onerror', $stored, 'The author\'s text reached the stored path.');

        $this->setUser($learner);
        $relation = get_lp_user_path_relation::execute($lpid, (int) $learner->id, \context_course::instance($course->id)->id);
        $fields = $this->html_fields(json_decode($relation['json'], true));
        $withpayload = array_filter($fields, static fn($html) => strpos($html, 'Erst Kurs A') !== false);
        $this->assertGreaterThanOrEqual(5, count($withpayload), implode(', ', array_keys($fields)));
        $this->assertArrayHasKey('dndnode_1.course.' . $course->id, $withpayload);
        $restriction = array_filter(array_keys($withpayload), static fn($k) => strpos($k, 'dndnode_2.relation.restriction') === 0);
        $this->assertNotEmpty($restriction, 'The access texts of node 2 carry the payload.');
        foreach ($withpayload as $label => $html) {
            $this->assert_harmless($html, $label);
        }
        $this->assertStringNotContainsString('onerror', $relation['json']);

        // Reading changes nothing stored.
        $this->assertSame($stored, $DB->get_field('local_adele_path_user', 'json', ['user_id' => $learner->id]));
    }

    /**
     * The path itself: the learner (subscribed, not an editor) reads it cleaned; its editor gets
     * what was written, to go on editing it.
     *
     * @covers \local_adele\output_guard
     * @covers \local_adele\external\get_learningpath
     */
    public function test_path_for_reader_and_editor(): void {
        $this->resetAfterTest();
        [$learner, $editor, $course, $lpid] = $this->world();
        $contextid = \context_course::instance($course->id)->id;

        $this->setUser($learner);
        $read = get_learningpath::execute((int) $learner->id, $lpid, $contextid);
        $fields = $this->html_fields(json_decode($read['json'], true));
        $this->assertArrayHasKey('dndnode_1.course.' . $course->id, $fields);
        foreach ($fields as $label => $html) {
            if (strpos($html, 'Erst Kurs A') !== false) {
                $this->assert_harmless($html, $label);
            }
        }
        $this->assertStringNotContainsString('onerror', $read['json']);

        $this->setUser($editor);
        $edit = get_learningpath::execute((int) $editor->id, $lpid, $contextid);
        $this->assertStringContainsString('onerror', $edit['json'], 'The editor works on what was written.');
    }

    /**
     * Only one's own path (AK3): another learner of the same course gets neither the first
     * learner's path nor the path itself by sending their ids.
     *
     * @covers \local_adele\external\get_learningpath
     * @covers \local_adele\external\get_lp_user_path_relation
     */
    public function test_other_learner_reads_nothing_by_id(): void {
        $this->resetAfterTest();
        [$learner, , $course, $lpid] = $this->world();
        $other = self::getDataGenerator()->create_and_enrol($course, 'student');
        $contextid = \context_course::instance($course->id)->id;
        $this->setUser($other);
        foreach (
            [
                fn() => get_lp_user_path_relation::execute($lpid, (int) $learner->id, $contextid),
                fn() => get_learningpath::execute((int) $learner->id, $lpid, $contextid),
            ] as $index => $call
        ) {
            try {
                $call();
                $this->fail('Call ' . $index . ' must be refused.');
            } catch (\required_capability_exception $e) {
                $this->assertStringContainsString('nopermissions', $e->errorcode);
            }
        }
    }

    /**
     * What the view prints as text is not touched, and a path without markup leaves unchanged
     * (same string).
     *
     * @covers \local_adele\output_guard
     */
    public function test_text_fields_and_plain_paths_unchanged(): void {
        $this->resetAfterTest();
        $json = json_encode(['tree' => ['nodes' => [[
            'id' => 'dndnode_1',
            'data' => [
                'fullname' => 'A <b>',
                'description' => 'x < y & z',
                'course_node_id_description' => ['5' => ['fullname' => 'K', 'description' => 'Nur Text']],
                'completion' => ['feedback' => [
                    'status' => 'before',
                    'restriction' => ['before_timed' => 'Ab 1 < 2 <b>', 'before' => ['c' => 'Kurs A abschließen']],
                    'completion' => ['before' => ['Text']],
                ]],
            ],
        ]]], 'user_path_relation' => []]);
        $this->assertSame($json, output_guard::clean_path_json($json));
        $this->assertNull(output_guard::clean_path_json(null));
        $this->assertSame('', output_guard::clean_path_json(''));
        $this->assertSame('not json', output_guard::clean_path_json('not json'));

        $dirty = json_decode($json, true);
        $dirty['tree']['nodes'][0]['data']['completion']['feedback']['completion']['before'] = [self::PAYLOAD];
        $cleaned = json_decode(output_guard::clean_path_json(json_encode($dirty)), true)['tree']['nodes'][0]['data'];
        $this->assert_harmless($cleaned['completion']['feedback']['completion']['before'][0], 'before');
        $this->assertSame('Ab 1 < 2 <b>', $cleaned['completion']['feedback']['restriction']['before_timed']);
        $this->assertSame('A <b>', $cleaned['fullname']);
        $this->assertSame('x < y & z', $cleaned['description']);
    }

    /**
     * Reflected XSS: the services of the participant's view take numbers only, nothing they could
     * echo as markup.
     *
     * @covers \local_adele\external\get_lp_user_path_relation
     * @covers \local_adele\external\get_learningpath
     */
    public function test_reader_services_take_numbers_only(): void {
        $services = [
            get_lp_user_path_relation::class,
            get_learningpath::class,
            \local_adele\external\get_lp_user_path_relations::class,
            \local_adele\external\get_group_overview::class,
            \local_adele\external\update_user_path_relation::class,
        ];
        foreach ($services as $service) {
            foreach ($service::execute_parameters()->keys as $name => $value) {
                $this->assertContains($value->type, [PARAM_INT, PARAM_BOOL], $service . '::' . $name);
            }
        }
    }
}
