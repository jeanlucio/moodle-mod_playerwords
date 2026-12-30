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
 * Round transition service.
 *
 * @package    mod_playerwords
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_playerwords\local;

use cache;
use cache_store;
use completion_info;
use context_module;
use core_text;

/**
 * Owns every round-state mutation: starting, guessing, hinting, forfeiting, timing out
 * and resetting a round. This is the single source of truth for what happens on each
 * transition, shared by the classic page render and by the AJAX external functions.
 */
class round_service {
    /**
     * Grace window, in seconds, allowed between the configured deadline and when a
     * client-reported timeout is honoured server-side — covers normal network latency
     * between the client's countdown reaching zero and the request arriving.
     */
    private const TIMEOUT_TOLERANCE_SECONDS = 5;

    /**
     * Returns the session-scoped cache backing every round state. Ad-hoc (no
     * db/caches.php definition needed) via MODE_SESSION, so state stays exactly as
     * ephemeral and per-user-session as the $SESSION storage it replaces.
     *
     * @return cache
     */
    private static function get_cache(): cache {
        return cache::make_from_params(cache_store::MODE_SESSION, 'mod_playerwords', 'roundstate');
    }

    /**
     * Gets session state, creating defaults when missing. Also discards a finished
     * round whose attempt row a teacher has since deleted from the attempts report —
     * see state_is_valid() — so the student sees a fresh lobby instead of a stale
     * result screen that no longer corresponds to anything in the database.
     *
     * @param int $cmid Course module id.
     * @param int $userid User id.
     * @return array
     */
    public static function load_state(int $cmid, int $userid): array {
        $cache = self::get_cache();
        $sessionkey = gameplay_service::build_session_key($cmid, $userid);
        $state = $cache->get($sessionkey);

        if ($state === false || !self::state_is_valid($state)) {
            $state = self::default_state();
            $cache->set($sessionkey, $state);
        }

        return $state;
    }

    /**
     * Returns the default (empty) round state shape.
     *
     * @return array
     */
    private static function default_state(): array {
        return [
            'wordid'       => 0,
            'wordtext'     => '',
            'concept'      => '',
            'attemptsused' => 0,
            'starttime'    => 0,
            'hint'         => '',
            'hintrevealed' => false,
            'rows'         => [],
            'finished'      => false,
            'won'           => false,
            'forfeited'     => false,
            'timedout'      => false,
            'roundstarted'  => false,
            'attemptid'     => 0,
            'finishedattemptid' => 0,
        ];
    }

    /**
     * Checks that a *finished* round's backing attempt row still exists.
     *
     * The result screen is rendered entirely from this session state, never
     * re-queried from the database, so if a teacher deletes the attempt via the
     * attempts report (running in their own session, with no way to reach into this
     * student's session), this state would otherwise keep showing that stale result
     * forever — new_round() is the only other thing that clears it, and nothing
     * prompts the student to click it. Treating the state as invalid here makes
     * load_state() reset it to defaults, so the next ensure_round_state() picks a
     * fresh word exactly as if the student had never played, instead of leaving a
     * phantom result on screen for an attempt that no longer exists.
     *
     * @param array $state Session state.
     * @return bool
     */
    private static function state_is_valid(array $state): bool {
        if (!empty($state['finished']) && (int)($state['finishedattemptid'] ?? 0) > 0) {
            global $DB;
            if (!$DB->record_exists('playerwords_attempts', ['id' => (int)$state['finishedattemptid']])) {
                return false;
            }
        }
        return true;
    }

    /**
     * Persists session state.
     *
     * @param int $cmid Course module id.
     * @param int $userid User id.
     * @param array $state Current state.
     * @return void
     */
    public static function save_state(int $cmid, int $userid, array $state): void {
        $sessionkey = gameplay_service::build_session_key($cmid, $userid);
        self::get_cache()->set($sessionkey, $state);
    }

    /**
     * Marks the current round as finished so the next ensure_round_state() picks a fresh word.
     *
     * @param int $cmid Course module id.
     * @param int $userid User id.
     * @return void
     */
    public static function new_round(int $cmid, int $userid): void {
        $cache = self::get_cache();
        $sessionkey = gameplay_service::build_session_key($cmid, $userid);
        $state = $cache->get($sessionkey);
        if ($state === false) {
            return;
        }
        $state['wordid'] = 0;
        $state['finished'] = false;
        $cache->set($sessionkey, $state);
    }

    /**
     * Returns the epoch when the player's cooldown ends, or 0 if none is active.
     *
     * Computed fresh from the last attempt's timestamp and the activity's current
     * cooldown_seconds setting every time — never cached in session state — so a
     * change to the setting takes effect immediately for cooldowns already ticking,
     * the same way mod_quiz's inter-attempt delay always uses its current setting.
     *
     * Deliberately unfiltered by timefinished, mirroring count_rounds_played(): a
     * still-open reservation (in progress, or abandoned without ever finishing) already
     * starts the cooldown clock from its timecreated. Anchoring on timefinished instead
     * (as this used to) let a student discard the session holding that reservation
     * (logout, private tab, cookie wipe) and start a brand-new round immediately — the
     * cooldown never activates for a round that never finishes, no matter how many are
     * abandoned. This is the cooldown counterpart of the max_rounds bypass
     * count_rounds_played() already guards against.
     *
     * @param \stdClass $instance Activity instance.
     * @param int $userid User id.
     * @return int
     */
    public static function compute_cooldown_until(\stdClass $instance, int $userid): int {
        global $DB;

        if ((int)$instance->cooldown_seconds <= 0) {
            return 0;
        }

        $lastattempttime = $DB->get_field_sql(
            "SELECT MAX(timecreated) FROM {playerwords_attempts}"
            . " WHERE playerwordsid = :pid AND userid = :uid",
            ['pid' => $instance->id, 'uid' => $userid]
        );
        if (empty($lastattempttime)) {
            return 0;
        }

        $until = (int)$lastattempttime + (int)$instance->cooldown_seconds;
        return $until > time() ? $until : 0;
    }

    /**
     * Returns how many seconds are left before the user can start another round, or 0 when no cooldown is active.
     *
     * The browser counts from this instead of from the timestamp, so a device whose clock is wrong waits the same time.
     *
     * @param \stdClass $instance Activity instance.
     * @param int $userid User id.
     * @return int
     */
    public static function compute_cooldown_remaining(\stdClass $instance, int $userid): int {
        return max(0, self::compute_cooldown_until($instance, $userid) - time());
    }

    /**
     * Counts how many rounds a user has completed for this instance.
     *
     * @param \stdClass $instance Activity instance.
     * @param int $userid User id.
     * @return int
     */
    public static function count_rounds_played(\stdClass $instance, int $userid): int {
        global $DB;

        return $DB->count_records('playerwords_attempts', [
            'playerwordsid' => $instance->id,
            'userid'        => $userid,
        ]);
    }

    /**
     * Returns a restriction message if the user cannot start a new round, null otherwise.
     *
     * @param \stdClass $instance Activity instance.
     * @param int $userid User id.
     * @return string|null
     */
    public static function get_round_restriction_notice(\stdClass $instance, int $userid): ?string {
        if ((int)$instance->max_rounds > 0) {
            $roundsplayed = self::count_rounds_played($instance, $userid);
            if ($roundsplayed >= (int)$instance->max_rounds) {
                return get_string('roundlimitreached', 'mod_playerwords', $instance->max_rounds);
            }
        }

        $cooldownuntil = self::compute_cooldown_until($instance, $userid);
        if ($cooldownuntil > 0) {
            return get_string('cooldownactive', 'mod_playerwords', format_time($cooldownuntil - time()));
        }

        return null;
    }

    /**
     * Ensures round target word is loaded in state, picking a new one if needed.
     *
     * Fires the round_started event when a fresh word is picked. Never picks a new word
     * while the current round is finished — that transition belongs exclusively to
     * new_round(); callers must reset the round first if they want to advance past it.
     * Also never picks a new word while get_round_restriction_notice() reports max_rounds
     * or cooldown as active — this is the single point every caller (view render, and the
     * start_round/submit_guess/new_round externals) goes through to pick a word, so the
     * restriction is enforced once here instead of being repeated at each call site.
     *
     * @param array $state Current state.
     * @param \stdClass $instance Activity instance.
     * @param int $cmid Course module id.
     * @param int $userid User id.
     * @return array [$state, $targetword, $roundwordid]
     */
    public static function ensure_round_state(array $state, \stdClass $instance, int $cmid, int $userid): array {
        global $DB;

        if (!empty($state['finished'])) {
            return [$state, '', (int)$state['wordid']];
        }

        $targetword = '';
        $roundwordid = 0;
        $wordremoved = false;

        if ((int)$state['wordid'] > 0) {
            $roundwordid = (int)$state['wordid'];
            $wordrecord = words_repository::get_approved_word_by_id($roundwordid, (int)$instance->id);
            if ($wordrecord) {
                $targetword = word_normalizer::normalize($wordrecord->word);
                $state['hint'] = $wordrecord->hint ?? '';
                $state['concept'] = $wordrecord->concept ?? '';
                // Backward compat: sessions created before roundstarted flag was added.
                if (empty($state['roundstarted']) && !empty($state['starttime'])) {
                    $state['roundstarted'] = true;
                }
            } else {
                // Word was removed or unapproved mid-round; reset so the next load picks a fresh word.
                $state['wordid'] = 0;
                $state['attemptsused'] = 0;
                $state['rows'] = [];
                $wordremoved = true;

                // The reservation made for that word (see start_round()) is not the
                // student's fault — discard it rather than let it silently spend one of
                // their max_rounds without ever having been playable.
                if (!empty($state['attemptid'])) {
                    $DB->delete_records('playerwords_attempts', [
                        'id' => $state['attemptid'],
                        'timefinished' => 0,
                    ]);
                    $state['attemptid'] = 0;
                }
            }
        }

        if (!$wordremoved && $targetword === '') {
            if (self::get_round_restriction_notice($instance, $userid) !== null) {
                return [$state, '', 0];
            }

            $completedround = self::count_rounds_played($instance, $userid);
            $excludewordid = words_repository::get_last_played_word_id($instance, $userid);
            $pickedword = words_repository::pick_round_word($instance, $completedround, $excludewordid);
            if ($pickedword) {
                $targetword = word_normalizer::normalize($pickedword->word);
                $roundwordid = (int)$pickedword->id;
                $state['wordid'] = $roundwordid;
                $state['wordtext'] = $pickedword->word;
                $state['concept'] = $pickedword->concept ?? '';
                $state['attemptsused'] = 0;
                $state['starttime'] = 0;
                $state['hint'] = $pickedword->hint ?? '';
                $state['hintrevealed'] = false;
                $state['rows'] = [];
                $state['finished'] = false;
                $state['won'] = false;
                $state['forfeited'] = false;
                $state['timedout'] = false;
                $state['roundstarted'] = false;
                $state['attemptid'] = 0;

                $event = \mod_playerwords\event\round_started::create([
                    'objectid' => $roundwordid,
                    'context'  => context_module::instance($cmid),
                    'other'    => ['wordlength' => core_text::strlen($targetword)],
                ]);
                $event->trigger();
            }
        }

        return [$state, $targetword, $roundwordid];
    }

    /**
     * Starts the round timer, optionally consuming a PlayerHUD item cost.
     *
     * Reserves the attempt row here, the moment the student genuinely commits to the
     * round (not when a word is merely picked for the lobby) — so abandoning it from
     * this point on still spends one of their max_rounds, instead of a closed tab
     * silently granting a free re-roll. finish_round() completes this same row rather
     * than inserting a second one.
     *
     * Revalidates get_round_restriction_notice() again here, not just at the point
     * ensure_round_state() picked the word: a word can sit armed in session state for
     * a while (the student never reaching "Iniciar rodada"), and a second concurrent
     * session for the same user can reach that same armed state — e.g. two open tabs,
     * or the round limit being hit in one session while another already loaded the
     * lobby. Without this check, the second session could still commit the reservation
     * and PlayerHUD cost after the limit/cooldown became active.
     *
     * The restriction check, the PlayerHUD cost charge and the reservation insert are
     * serialised per (playerwordsid, userid) with \core\lock\lock_config: the check
     * above and the insert below are not otherwise atomic, so two concurrent sessions
     * of the same user (two open tabs) could both pass the check — neither has
     * inserted a reservation yet — and then both charge their own PlayerHUD cost and
     * insert their own row, each ending up past max_rounds/cooldown.
     *
     * The guest account is exempt from the lock, the reservation and the PlayerHUD
     * cost: a course's guest-access visitors all share the single guest user record,
     * so nothing here could be safely attributed to one specific person. Guests play a
     * free demo that leaves no {playerwords_attempts} row behind — see finish_round()
     * for the matching exemption on the completion side.
     *
     * @param array $state Current state.
     * @param \stdClass $instance Activity instance.
     * @param int $userid User id.
     * @return array [$state, $notification, $notificationtype, $toast]
     */
    public static function start_round(array $state, \stdClass $instance, int $userid): array {
        global $DB;

        if (isguestuser()) {
            $state['starttime'] = time();
            $state['roundstarted'] = true;
            return [$state, null, null, true];
        }

        $lockfactory = \core\lock\lock_config::get_lock_factory('mod_playerwords');
        $lock = $lockfactory->get_lock('start_round_' . $instance->id . '_' . $userid, 5);
        if (!$lock) {
            // Could not serialise against a concurrent session within the timeout —
            // refuse to start rather than risk two sessions reserving past the limit.
            return [$state, get_string('roundstartbusy', 'mod_playerwords'), 'warning', true];
        }

        try {
            $restrictionnotice = self::get_round_restriction_notice($instance, $userid);
            if ($restrictionnotice !== null) {
                return [$state, $restrictionnotice, 'warning', true];
            }

            $roundcostitem = (int)($instance->hud_round_cost_item ?? 0);
            if ($roundcostitem > 0) {
                $blockinstanceid = hud_service::resolve_block_instance_id($instance);
                $consumed = hud_service::consume_items(
                    $blockinstanceid,
                    $userid,
                    $roundcostitem,
                    max(1, (int)($instance->hud_round_cost_qty ?? 1))
                );
                if (!$consumed) {
                    $itemname = hud_service::get_item_name($blockinstanceid, $roundcostitem);
                    return [
                        $state,
                        get_string('hud_insufficient_round', 'mod_playerwords', $itemname),
                        'warning',
                        true,
                    ];
                }
            }

            $state['starttime'] = time();
            $state['roundstarted'] = true;

            if (empty($state['attemptid'])) {
                $state['attemptid'] = $DB->insert_record('playerwords_attempts', (object)[
                    'playerwordsid' => $instance->id,
                    'userid'        => $userid,
                    'wordid'        => (int)$state['wordid'],
                    'attempts_used' => 0,
                    'time_used'     => 0,
                    'completed'     => 0,
                    'score'         => 0,
                    'rankingpoints' => 0,
                    'timecreated'   => time(),
                    'timefinished'  => 0,
                ]);
            }
        } finally {
            $lock->release();
        }

        return [$state, null, null, true];
    }

    /**
     * Whether a started, timed round's deadline has genuinely passed, with the same
     * tolerance window timeout() applies in the opposite direction: timeout() refuses
     * to close a round up to TIMEOUT_TOLERANCE_SECONDS before the deadline (never trust
     * the client's own countdown alone), so a guess or hint arriving up to that same
     * window after the deadline is still accepted here — normal network latency, not a
     * bypass. An untimed activity (timer_seconds <= 0) or a round that never started
     * never expires by this check.
     *
     * @param array $state Current state.
     * @param \stdClass $instance Activity instance.
     * @return bool
     */
    private static function round_expired(array $state, \stdClass $instance): bool {
        if ((int)$instance->timer_seconds <= 0 || empty($state['roundstarted'])) {
            return false;
        }

        $deadline = (int)$state['starttime'] + (int)$instance->timer_seconds;
        return time() > $deadline + self::TIMEOUT_TOLERANCE_SECONDS;
    }

    /**
     * Reveals the hint, optionally consuming a PlayerHUD item cost.
     *
     * The guest account is exempt from the PlayerHUD cost — see start_round() for why.
     *
     * @param array $state Current state.
     * @param \stdClass $instance Activity instance.
     * @param int $cmid Course module id.
     * @param int $userid User id.
     * @return array [$state, $notification, $notificationtype, $toast]
     */
    public static function reveal_hint(array $state, \stdClass $instance, int $cmid, int $userid): array {
        if (!empty($state['finished'])) {
            return [$state, get_string('roundfinished', 'mod_playerwords'), 'warning', true];
        }

        // Requires roundstarted: see submit_guess() for why — a word armed at page-load
        // time, before the "Iniciar rodada" button is ever clicked, must not be endable
        // or hintable, let alone spend a PlayerHUD cost on a round never actually
        // committed to.
        if (empty($state['roundstarted'])) {
            return [$state, get_string('roundnotstarted', 'mod_playerwords'), 'warning', true];
        }

        // See submit_guess() for why this is re-checked here too, not just in timeout()
        // itself.
        if (self::round_expired($state, $instance)) {
            $roundwordid = (int)$state['wordid'];
            $state = self::finish_round($state, $instance, $cmid, $userid, $roundwordid, false, false, true);
            return [$state, get_string('roundtimeout', 'mod_playerwords'), 'warning', true];
        }

        if (empty($instance->hints_enabled)) {
            return [$state, get_string('hintsdisabled', 'mod_playerwords'), 'warning', true];
        }

        $hintcostitem = (int)($instance->hud_hint_cost_item ?? 0);
        if (!isguestuser() && $hintcostitem > 0) {
            $blockinstanceid = hud_service::resolve_block_instance_id($instance);
            $consumed = hud_service::consume_items(
                $blockinstanceid,
                $userid,
                $hintcostitem,
                max(1, (int)($instance->hud_hint_cost_qty ?? 1))
            );
            if (!$consumed) {
                $itemname = hud_service::get_item_name($blockinstanceid, $hintcostitem);
                return [$state, get_string('hud_insufficient_hint', 'mod_playerwords', $itemname), 'warning', true];
            }
        }

        $state['hintrevealed'] = true;

        return [$state, null, null, true];
    }

    /**
     * Validates and applies one guess.
     *
     * Requires roundstarted: a client that calls this before start_round() — skipping
     * the "Iniciar rodada" button, which is the only place a configured PlayerHUD round
     * cost is actually charged — must not be able to play the round for free.
     *
     * @param array $state Current state.
     * @param \stdClass $instance Activity instance.
     * @param int $cmid Course module id.
     * @param int $userid User id.
     * @param int $roundwordid Current word id.
     * @param string $targetword Current normalized target word.
     * @param string $guess Raw guess text.
     * @return array [$state, $feedback|null, $notification, $notificationtype, $toast]
     */
    public static function submit_guess(
        array $state,
        \stdClass $instance,
        int $cmid,
        int $userid,
        int $roundwordid,
        string $targetword,
        string $guess
    ): array {
        if (!empty($state['finished']) || (int)$state['attemptsused'] >= (int)$instance->max_attempts) {
            return [$state, null, get_string('roundfinished', 'mod_playerwords'), 'warning', true];
        }

        if (empty($state['roundstarted'])) {
            return [$state, null, get_string('roundnotstarted', 'mod_playerwords'), 'warning', true];
        }

        // The client is expected to call mod_playerwords_end_round(reason=timeout)
        // itself once its own countdown reaches zero, but nothing forces it to — a
        // client that simply never fires that call (or a reload after the deadline,
        // since the timer is only ever armed client-side when timeleft > 0) would
        // otherwise keep this round playable, and winnable, indefinitely past its
        // configured time limit: without this check, a guess arriving well past the
        // deadline was still evaluated for correctness below and could still register
        // as a win. Closing the round here, the same way timeout() itself would, makes
        // the server the one actually enforcing the limit.
        if (self::round_expired($state, $instance)) {
            $state = self::finish_round($state, $instance, $cmid, $userid, $roundwordid, false, false, true);
            return [$state, null, get_string('roundtimeout', 'mod_playerwords'), 'warning', true];
        }

        if ($targetword === '') {
            return [$state, null, get_string('nogamewords', 'mod_playerwords'), 'warning', true];
        }

        $normalizedguess = word_normalizer::normalize($guess);
        $targetlength = core_text::strlen($targetword);
        $guesslength = core_text::strlen($normalizedguess);

        if (!preg_match('/^[\p{L}]+$/u', $normalizedguess)) {
            return [$state, null, get_string('error_invalidchars', 'mod_playerwords'), 'warning', true];
        }

        if ($guesslength !== $targetlength) {
            $message = get_string('guesslengthmismatch', 'mod_playerwords', $targetlength);
            return [$state, null, $message, 'warning', true];
        }

        if (!empty($instance->restrict_guess_pool) && !words_repository::word_in_pool($instance->id, $normalizedguess)) {
            return [$state, null, get_string('guessnotinpool', 'mod_playerwords'), 'warning', true];
        }

        $state['attemptsused']++;
        $feedback = gameplay_service::build_letter_feedback($normalizedguess, $targetword);
        $state['rows'][] = [
            'word'         => $normalizedguess,
            // Kept only so round_presenter::build_row_letters() can show the player's
            // own accented spelling back to them (e.g. "café") instead of the
            // accent-stripped form comparison/feedback above already uses — matching
            // is, and stays, accent-insensitive either way.
            'originalword' => trim($guess),
            'feedback'     => $feedback,
        ];

        $iscompleted = ($normalizedguess === $targetword);
        $outofattempts = ((int)$state['attemptsused'] >= (int)$instance->max_attempts);
        $outoftime = false;
        if ((int)$instance->timer_seconds > 0) {
            $elapsed = time() - (int)$state['starttime'];
            $outoftime = $elapsed >= (int)$instance->timer_seconds;
        }

        if (!($iscompleted || $outofattempts || $outoftime)) {
            return [$state, $feedback, null, null, true];
        }

        $state = self::finish_round($state, $instance, $cmid, $userid, $roundwordid, $iscompleted, false, false);

        $notification = $iscompleted
            ? get_string('roundwon', 'mod_playerwords')
            : get_string('roundlost', 'mod_playerwords');

        return [$state, $feedback, $notification, $iscompleted ? 'success' : 'warning', true];
    }

    /**
     * Handles a forfeit: marks the round as lost without an extra attempt.
     *
     * Requires roundstarted: see submit_guess() for why — a word armed at page-load
     * time, before the "Iniciar rodada" button is ever clicked, must not be endable at
     * all, let alone spend one of the student's max_rounds for a round they never
     * actually played.
     *
     * @param array $state Current state.
     * @param \stdClass $instance Activity instance.
     * @param int $cmid Course module id.
     * @param int $userid User id.
     * @return array [$state, $notification, $notificationtype, $toast]
     */
    public static function forfeit(array $state, \stdClass $instance, int $cmid, int $userid): array {
        if (empty($state['wordid']) || !empty($state['finished'])) {
            return [$state, get_string('roundfinished', 'mod_playerwords'), 'warning', true];
        }

        if (empty($state['roundstarted'])) {
            return [$state, get_string('roundnotstarted', 'mod_playerwords'), 'warning', true];
        }

        $roundwordid = (int)$state['wordid'];
        $state = self::finish_round($state, $instance, $cmid, $userid, $roundwordid, false, true, false);

        return [$state, get_string('roundforfeited', 'mod_playerwords'), 'warning', true];
    }

    /**
     * Handles a timer expiry: identical to forfeit but records a timedout flag.
     *
     * Requires roundstarted, checked before the deadline itself is computed: with
     * starttime still at its default of 0, $deadline would sit in the remote past and
     * the tolerance check below would pass unconditionally, defeating the very
     * anti-forgery purpose it documents.
     *
     * @param array $state Current state.
     * @param \stdClass $instance Activity instance.
     * @param int $cmid Course module id.
     * @param int $userid User id.
     * @return array [$state, $notification, $notificationtype, $toast]
     */
    public static function timeout(array $state, \stdClass $instance, int $cmid, int $userid): array {
        if (empty($state['wordid']) || !empty($state['finished'])) {
            return [$state, get_string('roundfinished', 'mod_playerwords'), 'warning', true];
        }

        if (empty($state['roundstarted'])) {
            return [$state, get_string('roundnotstarted', 'mod_playerwords'), 'warning', true];
        }

        // The client fires this the moment its own countdown reaches zero — never trust
        // that alone. Re-check the deadline server-side (with a small tolerance for
        // normal network latency) so neither clock drift nor a premature/forged call can
        // end a round before its configured time has actually run out. submit_guess()
        // already re-derives $outoftime the same way for the guess-triggered path; this
        // is the equivalent guard for the explicit "time's up" signal.
        $deadline = (int)$state['starttime'] + (int)$instance->timer_seconds;
        if ((int)$instance->timer_seconds <= 0 || time() < $deadline - self::TIMEOUT_TOLERANCE_SECONDS) {
            return [$state, get_string('roundnottimedout', 'mod_playerwords'), 'warning', true];
        }

        $roundwordid = (int)$state['wordid'];
        $state = self::finish_round($state, $instance, $cmid, $userid, $roundwordid, false, false, true);

        return [$state, get_string('roundtimeout', 'mod_playerwords'), 'warning', true];
    }

    /**
     * Closes a started round if its deadline has already passed, the same way
     * timeout() would. Used by view_page_service so a page reload after the deadline
     * renders the round as finished immediately, instead of it only closing on the
     * player's next guess/hint attempt (round_expired() is also checked at the top of
     * submit_guess() and reveal_hint(), which is the actual security boundary — this is
     * purely about not rendering a stale playable form on a read-only GET).
     *
     * @param array $state Current state.
     * @param \stdClass $instance Activity instance.
     * @param int $cmid Course module id.
     * @param int $userid User id.
     * @return array Updated state.
     */
    public static function close_if_expired(array $state, \stdClass $instance, int $cmid, int $userid): array {
        if (self::round_expired($state, $instance)) {
            $roundwordid = (int)$state['wordid'];
            return self::finish_round($state, $instance, $cmid, $userid, $roundwordid, false, false, true);
        }
        return $state;
    }

    /**
     * Applies the shared "round just finished" bookkeeping.
     *
     * The single place all finish paths (guess completion, forfeit, timeout) go through:
     * flags, cooldown, score, attempt record, round_completed event and grade update.
     *
     * The guest account never reaches the persistence block below: no attempt row, no
     * round_completed event, no grade update, no PlayerHUD grant, no completion update.
     * $state still gets 'finished'/'won'/etc. so the UI can show the round's outcome —
     * see start_round() for why guests are exempt in the first place.
     *
     * @param array $state Current state.
     * @param \stdClass $instance Activity instance.
     * @param int $cmid Course module id.
     * @param int $userid User id.
     * @param int $roundwordid Word id being played.
     * @param bool $completed Whether the player guessed correctly.
     * @param bool $forfeited Whether the player gave up.
     * @param bool $timedout Whether the timer expired.
     * @return array Updated state.
     */
    private static function finish_round(
        array $state,
        \stdClass $instance,
        int $cmid,
        int $userid,
        int $roundwordid,
        bool $completed,
        bool $forfeited,
        bool $timedout
    ): array {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/playerwords/lib.php');

        $state['finished'] = true;
        $state['endtime'] = time();
        $state['won'] = $completed;
        $state['forfeited'] = $forfeited;
        $state['timedout'] = $timedout;
        // Cooldown is never stored here: it is always computed fresh from the attempt
        // record this method is about to insert, via compute_cooldown_until(). That way
        // a later change to cooldown_seconds applies immediately, the same way mod_quiz's
        // inter-attempt delay always reflects its current setting.

        if (isguestuser()) {
            $state['attemptid'] = 0;
            return $state;
        }

        $timeused = max(0, time() - (int)$state['starttime']);
        $score = gameplay_service::calculate_round_score(
            $instance,
            (int)$state['attemptsused'],
            $timeused,
            $completed
        );
        $rankingpoints = gameplay_service::calculate_ranking_points(
            $instance,
            (int)$state['attemptsused'],
            $completed
        );
        $state['score'] = $score;

        // The round reservation made by start_round() is completed here instead of
        // inserting a second row. A missing reservation only happens for session state
        // left over from before this reserve-on-start split — insert fresh then, exactly
        // as before, so old in-flight sessions keep working.
        $attemptid = (int)($state['attemptid'] ?? 0);
        if ($attemptid > 0) {
            $DB->update_record('playerwords_attempts', (object)[
                'id'            => $attemptid,
                'wordid'        => $roundwordid,
                'attempts_used' => (int)$state['attemptsused'],
                'time_used'     => $timeused,
                'completed'     => $completed ? 1 : 0,
                'score'         => $score,
                'rankingpoints' => $rankingpoints,
                'timefinished'  => time(),
            ]);
        } else {
            $attemptid = $DB->insert_record('playerwords_attempts', (object)[
                'playerwordsid' => $instance->id,
                'userid'        => $userid,
                'wordid'        => $roundwordid,
                'attempts_used' => (int)$state['attemptsused'],
                'time_used'     => $timeused,
                'completed'     => $completed ? 1 : 0,
                'score'         => $score,
                'rankingpoints' => $rankingpoints,
                'timecreated'   => time(),
                'timefinished'  => time(),
            ]);
        }
        $state['attemptid'] = 0;
        $state['finishedattemptid'] = $attemptid;

        $event = \mod_playerwords\event\round_completed::create([
            'objectid' => $attemptid,
            'context'  => context_module::instance($cmid),
            'other'    => [
                'completed'    => $completed,
                'score'        => $score,
                'attemptsused' => (int)$state['attemptsused'],
                'timeused'     => $timeused,
                'wordid'       => $roundwordid,
            ],
        ]);
        $event->trigger();

        playerwords_update_grades($instance, $userid);

        // Grants only on a genuine win, never on forfeit/timeout/a wrong final guess.
        // Items are still granted on an unlimited-rounds activity, but their XP is
        // withheld — the same anti-farming rule block_playerhud itself applies to its
        // own infinite drops, replicated here since this grant never goes through a
        // real drop (see hud_service::grant_items() for why).
        if ($completed) {
            $grantitem = (int)($instance->hud_win_grant_item ?? 0);
            if ($grantitem > 0) {
                hud_service::grant_items(
                    hud_service::resolve_block_instance_id($instance),
                    $userid,
                    $grantitem,
                    max(1, (int)($instance->hud_win_grant_qty ?? 1)),
                    (int)$instance->max_rounds === 0
                );
            }
        }

        // Automatic completion (e.g. the "require attempts" custom rule) is only
        // recomputed and persisted when something explicitly asks for it — Moodle has
        // no cron sweep for this, unlike grading. Trigger it here so the activity page's
        // completion badge reflects a finished round immediately, the same way
        // mod_choice calls update_state() right after recording a response.
        $cm = get_coursemodule_from_id('playerwords', $cmid, 0, false, MUST_EXIST);
        $course = get_course($instance->course);
        $completioninfo = new completion_info($course);
        if ($completioninfo->is_enabled($cm)) {
            $completioninfo->update_state($cm, COMPLETION_COMPLETE, $userid);
        }

        return $state;
    }
}
