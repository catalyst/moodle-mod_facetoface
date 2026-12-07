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

defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/mod/facetoface/backup/moodle2/restore_facetoface_stepslib.php'); // Because it exists (must).

/**
 * Facetoface restore task that provides all the settings and steps to perform one
 * complete restore of the activity
 *
 * Copyright (C) 2007-2011 Catalyst IT (http://www.catalyst.net.nz)
 * Copyright (C) 2011-2013 Totara LMS (http://www.totaralms.com)
 * Copyright (C) 2014 onwards Catalyst IT (http://www.catalyst-eu.net)
 *
 * @package    mod_facetoface
 * @copyright  2014 onwards Catalyst IT <http://www.catalyst-eu.net>
 * @author     Stacey Walker <stacey@catalyst-eu.net>
 * @author     Alastair Munro <alastair.munro@totaralms.com>
 * @author     Aaron Barnes <aaron.barnes@totaralms.com>
 * @author     Francois Marier <francois@catalyst.net.nz>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class restore_facetoface_activity_task extends restore_activity_task {
    /**
     * Define (add) particular settings this activity can have
     */
    protected function define_my_settings() {
        // No particular settings for this activity.
    }

    /**
     * Define steps
     */
    protected function define_my_steps() {
        $this->add_step(new restore_facetoface_activity_structure_step('facetoface_structure', 'facetoface.xml'));
    }

    /**
     * Define the contents in the activity that must be
     * processed by the link decoder
     */
    public static function define_decode_contents() {
        return [];
    }

    /**
     * Define the decoding rules for links belonging
     * to the activity to be executed by the link decoder
     */
    public static function define_decode_rules() {
        $rules = [];
        $rules[] = new restore_decode_rule('FACETOFACEVIEWBYID', '/mod/facetoface/view.php?id=$1', 'course_module');
        $rules[] = new restore_decode_rule('FACETOFACEINDEX', '/mod/facetoface/index.php?id=$1', 'course');
        return $rules;
    }

    /**
     * Define the restore log rules that will be applied
     * by the {@link restore_logs_processor} when restoring
     * facetoface logs. It must return one array
     * of {@link restore_log_rule} objects
     */
    public static function define_restore_log_rules() {
        return [];
    }

    /**
     * Define the restore log rules that will be applied
     * by the {@link restore_logs_processor} when restoring
     * course logs. It must return one array
     * of {@link restore_log_rule} objects
     *
     * Note this rules are applied when restoring course logs
     * by the restore final task, but are defined here at
     * activity level. All them are rules not linked to any module instance (cmid = 0)
     */
    public static function define_restore_log_rules_for_course() {
        $rules = [];
        $rules[] = new restore_log_rule('facetoface', 'view all', 'index.php?id={course}', null);
        return $rules;
    }

    /**
     * Repair session references and descriptions in restored course calendar events.
     */
    protected function after_restore() {
        global $CFG, $DB;

        if (!$this->get_setting_value('calendarevents')) {
            return;
        }

        require_once($CFG->dirroot . '/mod/facetoface/lib.php');

        $facetofaceid = $this->get_activityid();
        $facetoface = $DB->get_record('facetoface', ['id' => $facetofaceid], '*', MUST_EXIST);

        // Restrict session mappings to this restore operation and restored activity.
        $sql = "SELECT m.itemid AS oldid, m.newitemid AS newid
                  FROM {backup_ids_temp} m
                  JOIN {facetoface_sessions} s ON s.id = m.newitemid
                 WHERE m.backupid = :backupid
                   AND m.itemname = :itemname
                   AND s.facetoface = :facetofaceid";
        $mappings = $DB->get_records_sql($sql, [
            'backupid' => $this->get_restoreid(),
            'itemname' => 'facetoface_session',
            'facetofaceid' => $facetofaceid,
        ]);
        if (!$mappings) {
            return;
        }

        $events = $DB->get_records('event', [
            'instance' => $facetofaceid,
            'modulename' => 'facetoface',
            'courseid' => $facetoface->course,
            'eventtype' => 'facetofacesession',
        ], '', 'id, uuid, description');
        if (!$events) {
            return;
        }

        $sessions = facetoface_get_sessions($facetofaceid);
        $descriptions = [];

        foreach ($events as $event) {
            // Core remaps event.instance but retains the original session ID in uuid.
            $oldid = (string) $event->uuid;
            if (!isset($mappings[$oldid])) {
                continue;
            }
            $newid = (string) $mappings[$oldid]->newid;
            if (!isset($sessions[$newid])) {
                continue;
            }

            if (!isset($descriptions[$newid])) {
                $descriptions[$newid] = facetoface_get_calendar_event_description(
                    $sessions[$newid], $facetoface, 'course'
                );
            }
            $description = $descriptions[$newid];
            if ($oldid === $newid && (string) $event->description === $description) {
                continue;
            }

            // Preserve event IDs, timing and all other restored metadata.
            $DB->update_record('event', (object) [
                'id' => $event->id,
                'uuid' => $newid,
                'description' => $description,
            ]);
        }
    }
}
