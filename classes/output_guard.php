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
 * Cleans the HTML of a learning path before it goes to a reader (local_adele #21).
 *
 * The participant's view (mod/adele:readinstance, the default user role) renders a few fields of
 * the path as HTML (Vue v-html): the feedback texts of a node (completion.feedback - templates
 * written by the path's authors with placeholders filled in by relation_update) and the course
 * descriptions an author enters for a node (course_node_id_description[*].description). Reading
 * must not mean trusting what an author wrote: these fields leave the server through
 * clean_text(FORMAT_HTML) - Moodle's HTML Purifier - so markup stays and scripts, event handlers
 * and javascript: links do not. So are the templates those texts are made of (feedback_* and
 * information of a condition), which travel with the path. Fields the view renders as text
 * ({{ }}, e.g. *_timed, name, description of a node) are left as they are; the view escapes them.
 *
 * @package     local_adele
 * @copyright   2026 Wunderbyte GmbH
 * @copyright   2026 Ralf Erlebach
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class output_guard {
    /** @var string[] The template fields of a condition's feedback node. */
    private const TEMPLATES = ['feedback_before', 'feedback_inbetween', 'feedback_after', 'information'];

    /**
     * The path JSON with its HTML fields cleaned; anything that is not a path JSON unchanged.
     *
     * @param string|null $json A learning path or a person's path (local_adele_path_user.json).
     * @return string|null
     */
    public static function clean_path_json(?string $json): ?string {
        if ($json === null || $json === '') {
            return $json;
        }
        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            return $json;
        }
        $changed = false;
        foreach (($decoded['tree']['nodes'] ?? []) as $index => $node) {
            if (!is_array($node) || !isset($node['data']) || !is_array($node['data'])) {
                continue;
            }
            $data = $node['data'];
            if (isset($data['course_node_id_description']) && is_array($data['course_node_id_description'])) {
                foreach ($data['course_node_id_description'] as $key => $course) {
                    if (is_array($course) && isset($course['description']) && is_string($course['description'])) {
                        $data['course_node_id_description'][$key]['description'] = self::clean($course['description']);
                    }
                }
            }
            if (isset($data['completion']['feedback']) && is_array($data['completion']['feedback'])) {
                $data['completion']['feedback'] = self::clean_feedback($data['completion']['feedback']);
            }
            if ($data !== $node['data']) {
                $decoded['tree']['nodes'][$index]['data'] = $data;
                $changed = true;
            }
            // The authors' templates the texts above are made of travel with the path. The reader's
            // view does not render them, it gets them cleaned all the same.
            foreach (['restriction', 'completion'] as $graph) {
                foreach (($node[$graph]['nodes'] ?? []) as $cindex => $condition) {
                    if (!is_array($condition) || !isset($condition['data']) || !is_array($condition['data'])) {
                        continue;
                    }
                    $cleaned = self::clean_templates($condition['data']);
                    if ($cleaned !== $condition['data']) {
                        $decoded['tree']['nodes'][$index][$graph]['nodes'][$cindex]['data'] = $cleaned;
                        $changed = true;
                    }
                }
            }
        }
        foreach (($decoded['user_path_relation'] ?? []) as $nodeid => $relation) {
            if (is_array($relation) && isset($relation['feedback']) && is_array($relation['feedback'])) {
                $cleaned = self::clean_feedback($relation['feedback']);
                if ($cleaned !== $relation['feedback']) {
                    $decoded['user_path_relation'][$nodeid]['feedback'] = $cleaned;
                    $changed = true;
                }
            }
        }
        return $changed ? json_encode($decoded) : $json;
    }

    /**
     * The feedback of a node: every text under completion and restriction cleaned, except the
     * *_timed texts (rendered as text).
     *
     * @param array $feedback
     * @return array
     */
    private static function clean_feedback(array $feedback): array {
        foreach (['completion', 'restriction'] as $part) {
            if (isset($feedback[$part]) && is_array($feedback[$part])) {
                $feedback[$part] = self::clean_tree($feedback[$part]);
            } else if (isset($feedback[$part]) && is_string($feedback[$part])) {
                $feedback[$part] = self::clean($feedback[$part]);
            }
        }
        return $feedback;
    }

    /**
     * The feedback templates of a condition (feedback_before, feedback_inbetween, feedback_after,
     * information) cleaned.
     *
     * @param array $data The data of a condition or feedback node.
     * @return array
     */
    private static function clean_templates(array $data): array {
        foreach ($data as $key => $value) {
            if (is_string($value) && in_array($key, self::TEMPLATES, true)) {
                $data[$key] = self::clean($value);
            }
        }
        return $data;
    }

    /**
     * All strings of a nested array cleaned, except under keys ending in _timed.
     *
     * @param array $values
     * @return array
     */
    private static function clean_tree(array $values): array {
        foreach ($values as $key => $value) {
            if (is_string($key) && substr($key, -6) === '_timed') {
                continue;
            }
            if (is_array($value)) {
                $values[$key] = self::clean_tree($value);
            } else if (is_string($value)) {
                $values[$key] = self::clean($value);
            }
        }
        return $values;
    }

    /**
     * One HTML text cleaned; a text without markup is returned as it is.
     *
     * @param string $html
     * @return string
     */
    private static function clean(string $html): string {
        if (strpbrk($html, '<>&') === false) {
            return $html;
        }
        return clean_text($html, FORMAT_HTML);
    }
}
