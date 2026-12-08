<?php
// This file is part of Moodle - https://moodle.org/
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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

/**
 * Privacy API provider for mod_playerwords.
 *
 * Personal data stored:
 *   - playerwords_attempts: one record per round per user (userid).
 *   - playerwords_words: addedby (userid of the teacher/user who added the word),
 *     plus the playerwordsid, word, hint, source and timecreated of that same row.
 *
 * Every column of playerwords_words that is not declared in get_metadata() has an
 * explicit reason to be excluded: concept mirrors word verbatim for manual/AI-sourced
 * rows and otherwise carries glossary content on rows imported with addedby=0 (never
 * attributable to a real user, and mod_glossary's own privacy provider already covers
 * the source glossary entry); glossaryid only has a meaning on those same addedby=0
 * rows; approved is a moderation flag a manager sets, which may never be the addedby
 * user at all (see words_repository::approve_words_bulk()); timemodified likewise can
 * be updated by a manager approving or editing someone else's word (see
 * words_repository::update_word()), so it is not reliably a trace of the addedby
 * user's own action.
 *
 * @package    mod_playerwords
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_playerwords\privacy;

use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\transform;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use mod_playerwords\local\intro_service;
use mod_playerwords\local\ranking_preferences;

/**
 * Privacy provider implementation.
 */
class provider implements
    \core_privacy\local\metadata\provider,
    \core_privacy\local\request\core_userlist_provider,
    \core_privacy\local\request\plugin\provider,
    \core_privacy\local\request\user_preference_provider {
    #[\Override]
    public static function get_metadata(collection $collection): collection {
        $collection->add_database_table(
            'playerwords_attempts',
            [
                'userid'        => 'privacy:metadata:playerwords_attempts:userid',
                'playerwordsid' => 'privacy:metadata:playerwords_attempts:playerwordsid',
                'wordid'        => 'privacy:metadata:playerwords_attempts:wordid',
                'attempts_used' => 'privacy:metadata:playerwords_attempts:attempts_used',
                'time_used'     => 'privacy:metadata:playerwords_attempts:time_used',
                'completed'     => 'privacy:metadata:playerwords_attempts:completed',
                'score'         => 'privacy:metadata:playerwords_attempts:score',
                'rankingpoints' => 'privacy:metadata:playerwords_attempts:rankingpoints',
                'timecreated'   => 'privacy:metadata:playerwords_attempts:timecreated',
                'timefinished'  => 'privacy:metadata:playerwords_attempts:timefinished',
            ],
            'privacy:metadata:playerwords_attempts'
        );

        $collection->add_database_table(
            'playerwords_words',
            [
                'addedby'       => 'privacy:metadata:playerwords_words:addedby',
                'playerwordsid' => 'privacy:metadata:playerwords_words:playerwordsid',
                'word'          => 'privacy:metadata:playerwords_words:word',
                'hint'          => 'privacy:metadata:playerwords_words:hint',
                'source'        => 'privacy:metadata:playerwords_words:source',
                'timecreated'   => 'privacy:metadata:playerwords_words:timecreated',
            ],
            'privacy:metadata:playerwords_words'
        );

        $collection->add_user_preference(
            intro_service::get_preference_name(),
            'privacy:metadata:preference:seenintro'
        );
        $collection->add_user_preference(
            ranking_preferences::PREFERENCE,
            'privacy:metadata:preference:rankinganonymous'
        );

        return $collection;
    }

    #[\Override]
    public static function export_user_preferences(int $userid): void {
        if (intro_service::has_seen_intro($userid)) {
            writer::export_user_preference(
                'mod_playerwords',
                intro_service::get_preference_name(),
                transform::yesno(true),
                get_string('privacy:metadata:preference:seenintro', 'mod_playerwords')
            );
        }
        if (ranking_preferences::has_choice($userid)) {
            writer::export_user_preference(
                'mod_playerwords',
                ranking_preferences::PREFERENCE,
                transform::yesno(ranking_preferences::is_anonymous($userid)),
                get_string('privacy:metadata:preference:rankinganonymous', 'mod_playerwords')
            );
        }
    }

    #[\Override]
    public static function get_contexts_for_userid(int $userid): contextlist {
        $contextlist = new contextlist();

        $sql = "SELECT ctx.id
                  FROM {context} ctx
                  JOIN {course_modules} cm ON cm.id = ctx.instanceid
                       AND ctx.contextlevel = :ctxlevel1
                  JOIN {modules} m1 ON m1.id = cm.module AND m1.name = :modname1
                  JOIN {playerwords} pw ON pw.id = cm.instance
                  JOIN {playerwords_attempts} pa ON pa.playerwordsid = pw.id
                 WHERE pa.userid = :userid1";
        $contextlist->add_from_sql(
            $sql,
            ['ctxlevel1' => CONTEXT_MODULE, 'modname1' => 'playerwords', 'userid1' => $userid]
        );

        $sql = "SELECT ctx.id
                  FROM {context} ctx
                  JOIN {course_modules} cm ON cm.id = ctx.instanceid
                       AND ctx.contextlevel = :ctxlevel2
                  JOIN {modules} m2 ON m2.id = cm.module AND m2.name = :modname2
                  JOIN {playerwords} pw ON pw.id = cm.instance
                  JOIN {playerwords_words} pww ON pww.playerwordsid = pw.id
                 WHERE pww.addedby = :userid2";
        $contextlist->add_from_sql(
            $sql,
            ['ctxlevel2' => CONTEXT_MODULE, 'modname2' => 'playerwords', 'userid2' => $userid]
        );

        return $contextlist;
    }

    #[\Override]
    public static function get_users_in_context(userlist $userlist): void {
        global $DB;

        $context = $userlist->get_context();
        if (!$context instanceof \context_module) {
            return;
        }

        $cm = get_coursemodule_from_id('playerwords', $context->instanceid, 0, false, IGNORE_MISSING);
        if (!$cm) {
            return;
        }
        $instanceid = (int)$cm->instance;

        $params = ['pid' => $instanceid];

        $userlist->add_from_sql(
            'userid',
            "SELECT pa.userid FROM {playerwords_attempts} pa WHERE pa.playerwordsid = :pid",
            $params
        );

        $addedbyids = $DB->get_fieldset_sql(
            'SELECT DISTINCT addedby FROM {playerwords_words} WHERE playerwordsid = :pid AND addedby > 0',
            $params
        );
        foreach ($addedbyids as $userid) {
            $userlist->add_user((int) $userid);
        }
    }

    /**
     * Bulk-resolves the playerwords instance id for every context_module context in the
     * list in a single query, instead of calling get_coursemodule_from_id() once per
     * context — shared by export_user_data() and delete_data_for_user(), the two
     * places that need to walk every context in an approved_contextlist.
     *
     * @param approved_contextlist $contextlist Approved contexts.
     * @return array<int,int> Course module id => playerwords instance id.
     */
    private static function get_instance_ids_by_cmid(approved_contextlist $contextlist): array {
        global $DB;

        $cmids = [];
        foreach ($contextlist->get_contexts() as $context) {
            if ($context instanceof \context_module) {
                $cmids[] = $context->instanceid;
            }
        }
        if (empty($cmids)) {
            return [];
        }

        [$insql, $inparams] = $DB->get_in_or_equal($cmids, SQL_PARAMS_NAMED);
        $records = $DB->get_records_sql(
            "SELECT cm.id, cm.instance
               FROM {course_modules} cm
               JOIN {modules} m ON m.id = cm.module AND m.name = :modname
              WHERE cm.id $insql",
            array_merge(['modname' => 'playerwords'], $inparams)
        );

        $map = [];
        foreach ($records as $record) {
            $map[(int)$record->id] = (int)$record->instance;
        }
        return $map;
    }

    /**
     * Bulk-loads every attempt row for $userid across all given instance ids in a single
     * query, grouped by playerwordsid — the export_user_data() counterpart to
     * get_instance_ids_by_cmid(), avoiding one get_records_select() per context.
     *
     * @param int $userid User id.
     * @param int[] $instanceids Playerwords instance ids to load attempts for.
     * @return array<int,\stdClass[]> Playerwordsid => attempt records, timecreated ASC.
     */
    private static function get_attempts_by_instanceid(int $userid, array $instanceids): array {
        global $DB;

        if (empty($instanceids)) {
            return [];
        }

        [$insql, $inparams] = $DB->get_in_or_equal($instanceids, SQL_PARAMS_NAMED);
        $records = $DB->get_records_select(
            'playerwords_attempts',
            "userid = :userid AND playerwordsid $insql",
            array_merge(['userid' => $userid], $inparams),
            'timecreated ASC'
        );

        $grouped = [];
        foreach ($records as $record) {
            $grouped[(int)$record->playerwordsid][] = $record;
        }
        return $grouped;
    }

    /**
     * Bulk-loads every word row added by $userid across all given instance ids in a
     * single query, grouped by playerwordsid — the export_user_data() counterpart to
     * get_attempts_by_instanceid() for the playerwords_words table.
     *
     * @param int $userid User id.
     * @param int[] $instanceids Playerwords instance ids to load words for.
     * @return array<int,\stdClass[]> Playerwordsid => word records, timecreated ASC.
     */
    private static function get_words_by_instanceid(int $userid, array $instanceids): array {
        global $DB;

        if (empty($instanceids)) {
            return [];
        }

        [$insql, $inparams] = $DB->get_in_or_equal($instanceids, SQL_PARAMS_NAMED);
        $records = $DB->get_records_select(
            'playerwords_words',
            "addedby = :addedby AND playerwordsid $insql",
            array_merge(['addedby' => $userid], $inparams),
            'timecreated ASC',
            'id, playerwordsid, word, hint, source, timecreated'
        );

        $grouped = [];
        foreach ($records as $record) {
            $grouped[(int)$record->playerwordsid][] = $record;
        }
        return $grouped;
    }

    #[\Override]
    public static function export_user_data(approved_contextlist $contextlist): void {
        if (empty($contextlist->count())) {
            return;
        }

        $userid = $contextlist->get_user()->id;
        $instanceidsbycmid = self::get_instance_ids_by_cmid($contextlist);
        $instanceids = array_values($instanceidsbycmid);
        $attemptsbyinstanceid = self::get_attempts_by_instanceid($userid, $instanceids);
        $wordsbyinstanceid = self::get_words_by_instanceid($userid, $instanceids);

        foreach ($contextlist->get_contexts() as $context) {
            if (!$context instanceof \context_module) {
                continue;
            }

            $instanceid = $instanceidsbycmid[$context->instanceid] ?? null;
            if ($instanceid === null) {
                continue;
            }

            $attempts = $attemptsbyinstanceid[$instanceid] ?? [];
            if (!empty($attempts)) {
                $rows = array_values(array_map(function (\stdClass $a): array {
                    return [
                        'wordid'        => (int)$a->wordid,
                        'attempts_used' => (int)$a->attempts_used,
                        'time_used'     => (int)$a->time_used,
                        'completed'     => transform::yesno($a->completed),
                        'score'         => (float)$a->score,
                        'rankingpoints' => (float)$a->rankingpoints,
                        'timecreated'   => transform::datetime($a->timecreated),
                        'timefinished'  => $a->timefinished > 0 ? transform::datetime($a->timefinished) : null,
                    ];
                }, $attempts));

                writer::with_context($context)->export_data(
                    [
                        get_string('pluginname', 'mod_playerwords'),
                        get_string('privacy:attempts', 'mod_playerwords'),
                    ],
                    (object)['attempts' => $rows]
                );
            }

            $words = $wordsbyinstanceid[$instanceid] ?? [];
            if (!empty($words)) {
                $rows = array_values(array_map(function (\stdClass $w): array {
                    return [
                        'word'        => $w->word,
                        'hint'        => $w->hint,
                        'source'      => $w->source,
                        'timecreated' => transform::datetime($w->timecreated),
                    ];
                }, $words));

                writer::with_context($context)->export_data(
                    [
                        get_string('pluginname', 'mod_playerwords'),
                        get_string('privacy:words', 'mod_playerwords'),
                    ],
                    (object)['words' => $rows]
                );
            }
        }
    }

    #[\Override]
    public static function delete_data_for_all_users_in_context(\context $context): void {
        global $DB;

        if (!$context instanceof \context_module) {
            return;
        }

        $cm = get_coursemodule_from_id('playerwords', $context->instanceid);
        if (!$cm) {
            return;
        }

        $DB->delete_records('playerwords_attempts', ['playerwordsid' => (int)$cm->instance]);
        $DB->set_field('playerwords_words', 'addedby', 0, ['playerwordsid' => (int)$cm->instance]);
    }

    #[\Override]
    public static function delete_data_for_user(approved_contextlist $contextlist): void {
        global $DB;

        if (empty($contextlist->count())) {
            return;
        }

        $userid = $contextlist->get_user()->id;
        $instanceidsbycmid = self::get_instance_ids_by_cmid($contextlist);

        foreach ($contextlist->get_contexts() as $context) {
            if (!$context instanceof \context_module) {
                continue;
            }

            $instanceid = $instanceidsbycmid[$context->instanceid] ?? null;
            if ($instanceid === null) {
                continue;
            }

            $DB->delete_records('playerwords_attempts', [
                'userid'        => $userid,
                'playerwordsid' => $instanceid,
            ]);
            $DB->set_field_select(
                'playerwords_words',
                'addedby',
                0,
                'addedby = :addedby AND playerwordsid = :pid',
                ['addedby' => $userid, 'pid' => $instanceid]
            );
        }
    }

    #[\Override]
    public static function delete_data_for_users(approved_userlist $userlist): void {
        global $DB;

        $context = $userlist->get_context();
        if (!$context instanceof \context_module) {
            return;
        }

        $cm = get_coursemodule_from_id('playerwords', $context->instanceid);
        if (!$cm) {
            return;
        }

        $userids = $userlist->get_userids();
        if (empty($userids)) {
            return;
        }

        [$insql, $inparams] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'uid');

        $DB->delete_records_select(
            'playerwords_attempts',
            "userid $insql AND playerwordsid = :pid",
            array_merge($inparams, ['pid' => (int)$cm->instance])
        );
        $DB->set_field_select(
            'playerwords_words',
            'addedby',
            0,
            "addedby $insql AND playerwordsid = :pid",
            array_merge($inparams, ['pid' => (int)$cm->instance])
        );
    }
}
