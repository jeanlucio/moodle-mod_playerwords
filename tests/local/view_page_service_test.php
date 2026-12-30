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
 * Unit tests for view_page_service.
 *
 * @package    mod_playerwords
 * @category   test
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_playerwords\local;

use context_module;

/**
 * Tests for view_page_service::build_page_data() — requires database and session.
 *
 * This is the orchestration entry point used by view.php on every GET: it decides
 * between showing the lobby, a round in progress, a finished round, or a
 * restriction notice (cooldown/round limit). Earlier bugs in this project stemmed
 * exactly from this kind of orchestration logic being duplicated or not persisting
 * state correctly, so each branch is asserted explicitly here.
 *
 * @covers \mod_playerwords\local\view_page_service
 */
final class view_page_service_test extends \advanced_testcase {
    /** @var \stdClass Course used by the tests. */
    private \stdClass $course;

    /** @var \stdClass Student used by the tests. */
    private \stdClass $user;

    #[\Override]
    protected function setUp(): void {
        global $CFG;
        parent::setUp();
        $this->resetAfterTest();
        require_once($CFG->dirroot . '/mod/playerwords/lib.php');
        $this->course = $this->getDataGenerator()->create_course();
        $this->user   = $this->getDataGenerator()->create_user();
    }

    /**
     * Creates a playerwords instance with one approved 4-letter word.
     *
     * @param array $overrides Instance field overrides.
     * @return array{0: \stdClass, 1: \stdClass, 2: context_module} [instance, cm, context]
     */
    private function make_instance(array $overrides = []): array {
        global $DB;

        // NOTE: playerwords_add_instance() recomputes cooldown_seconds/timer_seconds from
        // the transient cooldown_amount/cooldown_unit/timer_minutes form fields, ignoring
        // any cooldown_seconds/timer_seconds value passed directly — override those instead.
        $record = array_merge([
            'course'          => $this->course->id,
            'min_length'      => 4,
            'max_length'      => 4,
            'max_attempts'    => 6,
            'max_rounds'      => 0,
            'cooldown_amount' => 0,
            'cooldown_unit'   => 'minutes',
        ], $overrides);

        $moduleinfo = $this->getDataGenerator()->create_module('playerwords', $record);

        $DB->insert_record('playerwords_words', (object)[
            'playerwordsid' => $moduleinfo->id,
            'word'          => 'boca',
            'concept'       => 'boca',
            'hint'          => 'dica',
            'source'        => 'manual',
            'glossaryid'    => 0,
            'approved'      => 1,
            'timecreated'   => time(),
            'addedby'       => $this->user->id,
        ]);

        $instance = $DB->get_record('playerwords', ['id' => $moduleinfo->id], '*', MUST_EXIST);
        $cm = get_coursemodule_from_instance('playerwords', $instance->id, $this->course->id, false, MUST_EXIST);
        $context = context_module::instance($cm->id);

        return [$instance, $cm, $context];
    }

    /**
     * A fresh visit picks a word and shows the lobby, without starting the timer.
     *
     * @return void
     */
    public function test_build_page_data_shows_lobby_for_fresh_round(): void {
        [$instance, $cm, $context] = $this->make_instance();

        $pagedata = view_page_service::build_page_data($cm, $instance, $context, $this->user->id);
        $ctx = $pagedata['templatecontext'];

        $this->assertTrue($ctx['hastargetword']);
        $this->assertTrue($ctx['showlobby']);
        $this->assertFalse($ctx['roundstarted']);
        $this->assertSame(0, $pagedata['cooldownremaining']);
        $this->assertSame(0, $pagedata['timeleft']);
    }

    /**
     * The word picked on a fresh visit is persisted to session, so a second call
     * sees the same round instead of picking another word.
     *
     * @return void
     */
    public function test_build_page_data_persists_picked_word_across_calls(): void {
        [$instance, $cm, $context] = $this->make_instance();

        view_page_service::build_page_data($cm, $instance, $context, $this->user->id);
        $state = round_service::load_state($cm->id, $this->user->id);

        $this->assertGreaterThan(0, $state['wordid']);

        $pagedata = view_page_service::build_page_data($cm, $instance, $context, $this->user->id);
        $statesecond = round_service::load_state($cm->id, $this->user->id);

        $this->assertSame($state['wordid'], $statesecond['wordid']);
        $this->assertTrue($pagedata['templatecontext']['hastargetword']);
    }

    /**
     * Once the round is finished, build_page_data reports it as such and computes
     * a real cooldown from the attempt that was just recorded, instead of picking
     * a fresh word.
     *
     * @return void
     */
    public function test_build_page_data_reflects_finished_round_and_computes_cooldown(): void {
        [$instance, $cm, $context] = $this->make_instance(['cooldown_amount' => 2, 'cooldown_unit' => 'minutes']);

        $state = round_service::load_state($cm->id, $this->user->id);
        [$state, $targetword, $roundwordid] = round_service::ensure_round_state($state, $instance, $cm->id, $this->user->id);
        [$state] = round_service::start_round($state, $instance, $this->user->id);
        [$state] = round_service::submit_guess($state, $instance, $cm->id, $this->user->id, $roundwordid, $targetword, $targetword);
        round_service::save_state($cm->id, $this->user->id, $state);

        $pagedata = view_page_service::build_page_data($cm, $instance, $context, $this->user->id);

        $this->assertGreaterThan(0, $pagedata['cooldownremaining']);
        $this->assertLessThan(DAYSECS, $pagedata['cooldownremaining']);
        $this->assertSame(0, $pagedata['timeleft']);
        $this->assertSame(0, $pagedata['timertotal']);
    }

    /**
     * The forfeit button is only meaningful while a round is actively being played:
     * hidden in the lobby (nothing to forfeit yet), shown once the round starts, and
     * hidden again once it finishes (forfeiting an already-finished round makes no sense).
     *
     * @return void
     */
    public function test_build_page_data_shows_forfeit_only_during_active_round(): void {
        [$instance, $cm, $context] = $this->make_instance();

        $lobbypagedata = view_page_service::build_page_data($cm, $instance, $context, $this->user->id);
        $this->assertFalse($lobbypagedata['templatecontext']['showforfeit']);

        $state = round_service::load_state($cm->id, $this->user->id);
        [$state, , $roundwordid] = round_service::ensure_round_state($state, $instance, $cm->id, $this->user->id);
        [$state] = round_service::start_round($state, $instance, $this->user->id);
        round_service::save_state($cm->id, $this->user->id, $state);

        $activepagedata = view_page_service::build_page_data($cm, $instance, $context, $this->user->id);
        $this->assertTrue($activepagedata['templatecontext']['showforfeit']);

        [$state] = round_service::submit_guess($state, $instance, $cm->id, $this->user->id, $roundwordid, 'boca', 'boca');
        round_service::save_state($cm->id, $this->user->id, $state);

        $finishedpagedata = view_page_service::build_page_data($cm, $instance, $context, $this->user->id);
        $this->assertFalse($finishedpagedata['templatecontext']['showforfeit']);
    }

    /**
     * The template context always carries the attempt-history toolbar URL and the
     * how-to-play help content shown in the in-game modal, regardless of round state.
     *
     * @return void
     */
    public function test_build_page_data_includes_toolbar_urls(): void {
        [$instance, $cm, $context] = $this->make_instance();

        $pagedata = view_page_service::build_page_data($cm, $instance, $context, $this->user->id);
        $ctx = $pagedata['templatecontext'];

        $this->assertStringContainsString('myattempts.php', $ctx['myattemptsurl']);
        $this->assertStringContainsString('attemptsreport.php', $ctx['attemptsreporturl']);
        $this->assertFalse($ctx['canviewreports']);
        $this->assertNotEmpty($ctx['helptitle']);
        $this->assertNotEmpty($ctx['introtext']);
        $this->assertNotEmpty($ctx['keyboardtext']);
        $this->assertTrue($ctx['showranking']);
        $this->assertNotEmpty($ctx['rankingtext']);
        $this->assertFalse($ctx['showhud']);
        $this->assertSame('', $ctx['hudtext']);
    }

    /**
     * The help modal omits the ranking tie-break explanation when the teacher has
     * turned ranking off for the activity.
     *
     * @return void
     */
    public function test_build_page_data_hides_ranking_help_when_ranking_disabled(): void {
        [$instance, $cm, $context] = $this->make_instance(['show_ranking' => 0]);

        $pagedata = view_page_service::build_page_data($cm, $instance, $context, $this->user->id);
        $ctx = $pagedata['templatecontext'];

        $this->assertFalse($ctx['showranking']);
        $this->assertSame('', $ctx['rankingtext']);
        $this->assertFalse($ctx['showrankingscoringmode']);
        $this->assertSame('', $ctx['rankingscoringmodetext']);
    }

    /**
     * The help modal always explains the grade's own scoring mode when grading is
     * enabled, regardless of whether it is Binary or Linear — the student needs the
     * comparison to understand what the mode they were not given would have meant.
     *
     * @return void
     */
    public function test_build_page_data_explains_grade_scoring_mode(): void {
        global $CFG;
        require_once($CFG->dirroot . '/mod/playerwords/lib.php');

        [$instance, $cm, $context] = $this->make_instance([
            'grade' => 100,
            'gradescoringmode' => PLAYERWORDS_SCORING_LINEAR,
        ]);

        $pagedata = view_page_service::build_page_data($cm, $instance, $context, $this->user->id);
        $ctx = $pagedata['templatecontext'];

        $this->assertTrue($ctx['showgradescoringmode']);
        $this->assertSame(
            get_string(
                'help_gradescoringmode',
                'mod_playerwords',
                get_string('scoringmode_linear', 'mod_playerwords')
            ),
            $ctx['gradescoringmodetext']
        );
    }

    /**
     * An ungraded activity has no grade scoring mode worth explaining.
     *
     * @return void
     */
    public function test_build_page_data_hides_grade_scoring_mode_when_ungraded(): void {
        [$instance, $cm, $context] = $this->make_instance(['grade' => 0]);

        $pagedata = view_page_service::build_page_data($cm, $instance, $context, $this->user->id);
        $ctx = $pagedata['templatecontext'];

        $this->assertFalse($ctx['showgradescoringmode']);
        $this->assertSame('', $ctx['gradescoringmodetext']);
    }

    /**
     * The help modal always explains the ranking's own scoring mode when ranking is
     * shown — independent of grading being enabled at all, since ranking uses its own
     * fixed-base formula.
     *
     * @return void
     */
    public function test_build_page_data_explains_ranking_scoring_mode(): void {
        global $CFG;
        require_once($CFG->dirroot . '/mod/playerwords/lib.php');

        [$instance, $cm, $context] = $this->make_instance([
            'grade' => 0,
            'rankingscoringmode' => PLAYERWORDS_SCORING_LINEAR,
            'show_ranking' => 1,
        ]);

        $pagedata = view_page_service::build_page_data($cm, $instance, $context, $this->user->id);
        $ctx = $pagedata['templatecontext'];

        $this->assertTrue($ctx['showrankingscoringmode']);
        $this->assertSame(
            get_string(
                'help_rankingscoringmode',
                'mod_playerwords',
                get_string('scoringmode_linear', 'mod_playerwords')
            ),
            $ctx['rankingscoringmodetext']
        );
    }

    /**
     * The help modal shows the PlayerHUD explanation as soon as any of the round cost,
     * hint cost, or win-grant settings is configured — one is enough to trigger it.
     *
     * @return void
     */
    public function test_build_page_data_shows_hud_help_when_win_grant_configured(): void {
        [$instance, $cm, $context] = $this->make_instance(['hud_win_grant_item' => 999999]);

        $pagedata = view_page_service::build_page_data($cm, $instance, $context, $this->user->id);
        $ctx = $pagedata['templatecontext'];

        $this->assertTrue($ctx['showhud']);
        $this->assertNotEmpty($ctx['hudtext']);
    }

    /**
     * When the round limit is reached before a word is even picked, the
     * restriction notice is surfaced instead of a target word.
     *
     * @return void
     */
    public function test_build_page_data_shows_restriction_notice_when_round_limit_reached(): void {
        global $DB;

        [$instance, $cm, $context] = $this->make_instance(['max_rounds' => 1]);

        $DB->insert_record('playerwords_attempts', (object)[
            'playerwordsid' => $instance->id,
            'userid'        => $this->user->id,
            'wordid'        => 1,
            'attempts_used' => 1,
            'time_used'     => 5,
            'completed'     => 1,
            'score'         => 100,
            'timecreated'   => time(),
            'timefinished'  => time(),
        ]);

        $pagedata = view_page_service::build_page_data($cm, $instance, $context, $this->user->id);
        $ctx = $pagedata['templatecontext'];

        $this->assertArrayHasKey('nogamewords', $ctx);
        $this->assertStringContainsString('1', $ctx['nogamewords']);
        $this->assertSame(0, $pagedata['cooldownremaining']);
    }

    /**
     * The restriction branch (round limit/cooldown reached before a word is even
     * picked) must report the round as finished so the header timer badge stays
     * hidden, even though no round was actually finished in this session — a
     * regression guard for the badge showing a stray "0" whenever a timer is
     * configured and the player is blocked from starting a new round.
     *
     * @return void
     */
    public function test_build_page_data_restriction_notice_hides_timer_badge(): void {
        global $DB;

        [$instance, $cm, $context] = $this->make_instance(['max_rounds' => 1, 'timer_seconds' => 60]);

        $DB->insert_record('playerwords_attempts', (object)[
            'playerwordsid' => $instance->id,
            'userid'        => $this->user->id,
            'wordid'        => 1,
            'attempts_used' => 1,
            'time_used'     => 5,
            'completed'     => 1,
            'score'         => 100,
            'timecreated'   => time(),
            'timefinished'  => time(),
        ]);

        $pagedata = view_page_service::build_page_data($cm, $instance, $context, $this->user->id);
        $ctx = $pagedata['templatecontext'];

        $this->assertTrue($ctx['roundfinished']);
    }

    /**
     * A user's very first page load of any PlayerWords activity is flagged to
     * auto-show the how-to-play intro, and that first load immediately marks the
     * site-wide preference so it is never repeated — including on the very same
     * lobby, matching intro_service's own contract.
     *
     * @return void
     */
    public function test_build_page_data_flags_autoshow_intro_once_on_lobby(): void {
        [$instance, $cm, $context] = $this->make_instance();

        $this->assertFalse(intro_service::has_seen_intro($this->user->id));

        $first = view_page_service::build_page_data($cm, $instance, $context, $this->user->id);
        $this->assertTrue($first['shouldautoshowintro']);
        $this->assertTrue(intro_service::has_seen_intro($this->user->id));

        $second = view_page_service::build_page_data($cm, $instance, $context, $this->user->id);
        $this->assertFalse($second['shouldautoshowintro']);
    }

    /**
     * The auto-show flag is site-wide, not per-activity: a user who already saw
     * the intro on one activity must not see it again on a second, different one.
     *
     * @return void
     */
    public function test_build_page_data_autoshow_intro_does_not_repeat_across_activities(): void {
        [$instancea, $cma, $contexta] = $this->make_instance();
        [$instanceb, $cmb, $contextb] = $this->make_instance();

        $firstactivity = view_page_service::build_page_data($cma, $instancea, $contexta, $this->user->id);
        $this->assertTrue($firstactivity['shouldautoshowintro']);

        $secondactivity = view_page_service::build_page_data($cmb, $instanceb, $contextb, $this->user->id);
        $this->assertFalse($secondactivity['shouldautoshowintro']);
    }

    /**
     * The auto-show flag is still surfaced on the finished-round branch of
     * build_page_data, not only on the fresh-lobby branch — otherwise a user whose
     * very first visit happens to already have a finished round recorded (e.g. an
     * imported attempt) would never see the intro automatically.
     *
     * @return void
     */
    public function test_build_page_data_flags_autoshow_intro_on_finished_round_branch(): void {
        [$instance, $cm, $context] = $this->make_instance();

        $state = round_service::load_state($cm->id, $this->user->id);
        [$state, $targetword, $roundwordid] = round_service::ensure_round_state($state, $instance, $cm->id, $this->user->id);
        [$state] = round_service::start_round($state, $instance, $this->user->id);
        [$state] = round_service::submit_guess($state, $instance, $cm->id, $this->user->id, $roundwordid, $targetword, $targetword);
        round_service::save_state($cm->id, $this->user->id, $state);

        $pagedata = view_page_service::build_page_data($cm, $instance, $context, $this->user->id);

        $this->assertTrue($pagedata['shouldautoshowintro']);
        $this->assertTrue(intro_service::has_seen_intro($this->user->id));
    }

    /**
     * The auto-show flag is still surfaced on the round-restriction branch of
     * build_page_data (round limit already reached before a word is even picked).
     *
     * @return void
     */
    public function test_build_page_data_flags_autoshow_intro_on_restriction_branch(): void {
        global $DB;

        [$instance, $cm, $context] = $this->make_instance(['max_rounds' => 1]);

        $DB->insert_record('playerwords_attempts', (object)[
            'playerwordsid' => $instance->id,
            'userid'        => $this->user->id,
            'wordid'        => 1,
            'attempts_used' => 1,
            'time_used'     => 5,
            'completed'     => 1,
            'score'         => 100,
            'timecreated'   => time(),
            'timefinished'  => time(),
        ]);

        $pagedata = view_page_service::build_page_data($cm, $instance, $context, $this->user->id);

        $this->assertTrue($pagedata['shouldautoshowintro']);
        $this->assertTrue(intro_service::has_seen_intro($this->user->id));
    }

    /**
     * The help modal content always carries the review hint pointing back to the
     * toolbar help icon, regardless of round state.
     *
     * @return void
     */
    public function test_build_page_data_includes_review_hint_in_help_context(): void {
        [$instance, $cm, $context] = $this->make_instance();

        $pagedata = view_page_service::build_page_data($cm, $instance, $context, $this->user->id);

        $this->assertNotEmpty($pagedata['templatecontext']['reviewhint']);
    }

    /**
     * A student — who cannot manage the activity — never sees the inactive-words
     * warning, even when the pool genuinely has an inactive word.
     *
     * @return void
     */
    public function test_build_page_data_hides_inactive_words_for_non_manager(): void {
        global $DB;

        [$instance, $cm, $context] = $this->make_instance(['min_length' => 4, 'max_length' => 4]);
        $DB->insert_record('playerwords_words', (object)[
            'playerwordsid' => $instance->id,
            'word'          => 'planeta',
            'concept'       => 'planeta',
            'hint'          => '',
            'source'        => 'manual',
            'glossaryid'    => 0,
            'approved'      => 1,
            'timecreated'   => time(),
            'addedby'       => $this->user->id,
        ]);

        $pagedata = view_page_service::build_page_data($cm, $instance, $context, $this->user->id);

        $this->assertFalse($pagedata['templatecontext']['showwordsstatus']);
        $this->assertFalse($pagedata['templatecontext']['hasinactivewords']);
    }

    /**
     * Whoever can manage the activity sees the inactive-words warning, naming the
     * word and its exclusion reason, alongside the active-word count.
     *
     * @return void
     */
    public function test_build_page_data_shows_inactive_words_for_manager(): void {
        global $DB;

        [$instance, $cm, $context] = $this->make_instance(['min_length' => 4, 'max_length' => 4]);
        $DB->insert_record('playerwords_words', (object)[
            'playerwordsid' => $instance->id,
            'word'          => 'planeta',
            'concept'       => 'planeta',
            'hint'          => '',
            'source'        => 'manual',
            'glossaryid'    => 0,
            'approved'      => 1,
            'timecreated'   => time(),
            'addedby'       => $this->user->id,
        ]);

        $teacher = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($teacher->id, $this->course->id, 'editingteacher');
        $this->setUser($teacher);

        $pagedata = view_page_service::build_page_data($cm, $instance, $context, $teacher->id);
        $ctx = $pagedata['templatecontext'];

        $this->assertTrue($ctx['showwordsstatus']);
        // Only "boca" (from make_instance()'s own default word) counts as active;
        // "planeta" is outside the 4-4 range configured for this test.
        $this->assertStringContainsString('1', $ctx['activewordscount']);
        $this->assertTrue($ctx['hasinactivewords']);
        $this->assertTrue($ctx['haslengthissues']);
        $this->assertStringContainsString('planeta', $ctx['lengthissuestext']);
        $this->assertFalse($ctx['hascharsetissues']);
    }

    /**
     * The active-word count is shown to a manager even when the pool has no
     * inactive words at all — it is a standing reassurance, not tied to a warning.
     *
     * @return void
     */
    public function test_build_page_data_shows_active_count_without_any_inactive_words(): void {
        [$instance, $cm, $context] = $this->make_instance();

        $teacher = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($teacher->id, $this->course->id, 'editingteacher');
        $this->setUser($teacher);

        $pagedata = view_page_service::build_page_data($cm, $instance, $context, $teacher->id);
        $ctx = $pagedata['templatecontext'];

        $this->assertTrue($ctx['showwordsstatus']);
        $this->assertStringContainsString('1', $ctx['activewordscount']);
        $this->assertFalse($ctx['hasinactivewords']);
    }

    /**
     * A viewer with mod/playerwords:viewreports (teacher, editingteacher, manager)
     * sees the toolbar's report link enabled — the all-students attempts report lives
     * at its own dedicated page (attemptsreport.php), separate from the personal
     * my-attempts view.
     *
     * @return void
     */
    public function test_build_page_data_shows_report_link_for_viewer_with_capability(): void {
        [$instance, $cm, $context] = $this->make_instance();

        $teacher = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($teacher->id, $this->course->id, 'editingteacher');
        $this->setUser($teacher);

        $pagedata = view_page_service::build_page_data($cm, $instance, $context, $teacher->id);
        $ctx = $pagedata['templatecontext'];

        $this->assertTrue($ctx['canviewreports']);
        $this->assertStringContainsString('attemptsreport.php', $ctx['attemptsreporturl']);
    }

    /**
     * Regression test for the capability split: mod/playerwords:addinstance — "may
     * create an activity in this course" — must NOT, by itself, turn on the
     * word-management affordances (the "manage words" button and the inactive-words
     * status panel). Before the split, addinstance was the only gate here, so a
     * course-wide "add activity" grant doubled as an activity-level word-management
     * grant. This role deliberately holds addinstance and nothing else, proving
     * build_page_data() now checks mod/playerwords:managewords specifically.
     *
     * @return void
     */
    public function test_build_page_data_addinstance_alone_does_not_show_manage_affordances(): void {
        [$instance, $cm, $context] = $this->make_instance();

        $user = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($user->id, $this->course->id, 'student');

        $roleid = create_role(
            'Addinstance only',
            'addinstanceonly',
            'Holds mod/playerwords:addinstance but not mod/playerwords:managewords'
        );
        $coursecontext = \context_course::instance($this->course->id);
        assign_capability('mod/playerwords:addinstance', CAP_ALLOW, $roleid, $coursecontext->id, true);
        role_assign($roleid, $user->id, $coursecontext->id);

        $this->setUser($user);
        $this->assertTrue(has_capability('mod/playerwords:addinstance', $coursecontext));

        $pagedata = view_page_service::build_page_data($cm, $instance, $context, $user->id);
        $ctx = $pagedata['templatecontext'];

        $this->assertFalse($ctx['canmanagewords']);
        $this->assertFalse($ctx['showwordsstatus']);
    }

    /**
     * Records a finished round for the test student, the moment they enter the ranking.
     *
     * @param \stdClass $instance Activity instance.
     * @param int $userid User id.
     * @return void
     */
    private function finish_round(\stdClass $instance, int $userid): void {
        global $DB;

        $DB->insert_record('playerwords_attempts', (object)[
            'playerwordsid' => $instance->id,
            'userid'        => $userid,
            'wordid'        => 1,
            'attempts_used' => 3,
            'time_used'     => 20,
            'completed'     => 1,
            'score'         => 100,
            'rankingpoints' => 100,
            'timecreated'   => time(),
            'timefinished'  => time(),
        ]);
    }

    /**
     * A student who has not finished a round is not in the ranking yet, so nothing is said and nothing is recorded.
     *
     * @return void
     */
    public function test_build_page_data_no_ranking_notice_before_first_round(): void {
        [$instance, $cm, $context] = $this->make_instance();

        $ctx = view_page_service::build_page_data($cm, $instance, $context, (int)$this->user->id)['templatecontext'];

        $this->assertFalse($ctx['showrankingnotice']);
        $this->assertFalse(ranking_preferences::has_choice((int)$this->user->id));
    }

    /**
     * The first visit after entering the ranking tells the student once and records that the name is shown; the
     * next visit says nothing.
     *
     * @return void
     */
    public function test_build_page_data_tells_student_about_ranking_once(): void {
        [$instance, $cm, $context] = $this->make_instance();
        $this->finish_round($instance, (int)$this->user->id);

        $ctx = view_page_service::build_page_data($cm, $instance, $context, (int)$this->user->id)['templatecontext'];

        $this->assertTrue($ctx['showrankingnotice']);
        $this->assertSame(get_string('rankingnotice', 'mod_playerwords'), $ctx['rankingnoticetext']);
        $this->assertSame((int)$cm->id, $ctx['rankingnoticecmid']);
        $this->assertFalse(ranking_preferences::is_anonymous((int)$this->user->id));

        $again = view_page_service::build_page_data($cm, $instance, $context, (int)$this->user->id)['templatecontext'];
        $this->assertFalse($again['showrankingnotice']);
    }

    /**
     * A student who already chose to stay anonymous in another activity is not told again, and stays anonymous.
     *
     * @return void
     */
    public function test_build_page_data_keeps_an_earlier_choice(): void {
        [$instance, $cm, $context] = $this->make_instance();
        $this->finish_round($instance, (int)$this->user->id);
        ranking_preferences::set_anonymous((int)$this->user->id, true);

        $ctx = view_page_service::build_page_data($cm, $instance, $context, (int)$this->user->id)['templatecontext'];

        $this->assertFalse($ctx['showrankingnotice']);
        $this->assertTrue(ranking_preferences::is_anonymous((int)$this->user->id));
    }

    /**
     * With the ranking off nobody sees the student, so the notice is not shown and no choice is recorded.
     *
     * @return void
     */
    public function test_build_page_data_no_ranking_notice_when_ranking_off(): void {
        [$instance, $cm, $context] = $this->make_instance(['show_ranking' => 0]);
        $this->finish_round($instance, (int)$this->user->id);

        $ctx = view_page_service::build_page_data($cm, $instance, $context, (int)$this->user->id)['templatecontext'];

        $this->assertFalse($ctx['showrankingnotice']);
        $this->assertFalse(ranking_preferences::has_choice((int)$this->user->id));
    }

    /**
     * Staff never appear in the ranking, so a teacher who played a round is not told about it.
     *
     * @return void
     */
    public function test_build_page_data_no_ranking_notice_for_staff(): void {
        [$instance, $cm, $context] = $this->make_instance();
        $teacher = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($teacher->id, $this->course->id, 'editingteacher');
        $this->finish_round($instance, (int)$teacher->id);

        $ctx = view_page_service::build_page_data($cm, $instance, $context, (int)$teacher->id)['templatecontext'];

        $this->assertFalse($ctx['showrankingnotice']);
    }
}
