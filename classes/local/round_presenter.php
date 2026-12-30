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
 * Round presenter service.
 *
 * @package    mod_playerwords
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_playerwords\local;

use core_text;
use moodle_url;

/**
 * Builds round-related template context fragments, shared by the full-page render
 * and by the AJAX partial responses.
 */
class round_presenter {
    /**
     * Resolves which spelling build_row_letters() should display for one submitted
     * row: the target word's own original spelling once that row has won (every cell
     * 'correct'), or the player's own as-typed spelling otherwise.
     *
     * A row where every position is 'correct' is, by construction, the winning guess
     * (build_letter_feedback() can only mark every position 'correct' when the
     * normalized guess exactly equals the normalized target — the length check in
     * round_service::submit_guess() already guarantees equal length beforehand) — so
     * it is exactly the target word itself, not merely a player-typed approximation of
     * it. Showing the target's own original spelling there instead of the player's
     * own — e.g. "AÇAÍ" even if they typed "acai" — matches what the reveal text below
     * the grid already shows, without revealing anything about the word earlier than
     * the player already established by winning on this exact row. Shared by
     * build_grid_rows() (the full grid) and submit_guess's own immediate per-row
     * response, so both agree on the same row.
     *
     * @param array $rowstate One row's state: word, feedback, and optionally originalword.
     * @param string $wordtext The round's target word, in its own original spelling —
     *     empty for a legacy session predating this field, in which case the row's own
     *     spelling is always used regardless of whether it won.
     * @return string
     */
    public static function resolve_row_display_word(array $rowstate, string $wordtext): string {
        $iscorrectrow = $rowstate['feedback'] !== [] && array_diff($rowstate['feedback'], ['correct']) === [];
        if ($iscorrectrow && $wordtext !== '') {
            return $wordtext;
        }
        return $rowstate['originalword'] ?? $rowstate['word'];
    }

    /**
     * Builds the per-letter cell data for one guessed row.
     *
     * Shows $originalword's own accented/cedilla'd letter rather than $word's
     * normalized one, so a player who typed "café" sees their own accent echoed
     * back instead of "cafe" — the feedback state passed in was already computed
     * against the normalized form, which stays accent-insensitive either way. Falls
     * back to the normalized letter if the two do not line up character-for-character
     * (word_normalizer::normalize() is expected to only ever strip a diacritic off a
     * letter, never merge or drop one, but this avoids a misaligned position on the
     * rare word where that assumption does not hold).
     *
     * @param string $word Normalized guess word for this row.
     * @param string $originalword The letters to actually display: the player's own
     *     as-typed spelling for an ordinary row, or the target word's own original
     *     spelling for the winning row (see build_grid_rows()).
     * @param array $feedback Per-letter state map, indexed by position.
     * @return array
     */
    public static function build_row_letters(string $word, string $originalword, array $feedback): array {
        $chars = preg_split('//u', $word, -1, PREG_SPLIT_NO_EMPTY);
        $originalchars = preg_split('//u', $originalword, -1, PREG_SPLIT_NO_EMPTY);
        $useoriginal = count($originalchars) === count($chars);

        $letters = [];
        foreach ($chars as $index => $letter) {
            $cellstate = $feedback[$index] ?? 'absent';
            $displaychar = $useoriginal ? $originalchars[$index] : $letter;
            $upperletter = core_text::strtoupper($displaychar);
            $letters[] = [
                'letter' => s($upperletter),
                'state' => $cellstate,
                'arialabel' => get_string('cell_state_' . $cellstate, 'mod_playerwords', $upperletter),
            ];
        }
        return $letters;
    }

    /**
     * Builds grid rows for template.
     *
     * The winning row (every cell 'correct') shows the target word's own original
     * spelling rather than the player's own typed one — see build_row_letters().
     *
     * @param array $state Session state.
     * @param string $targetword Target word.
     * @param int $maxattempts Maximum attempts.
     * @return array
     */
    public static function build_grid_rows(array $state, string $targetword, int $maxattempts): array {
        $wordtext = $state['wordtext'] ?? '';

        $rows = [];
        for ($i = 0; $i < $maxattempts; $i++) {
            $rowstate = $state['rows'][$i] ?? null;
            if ($rowstate) {
                $displayword = self::resolve_row_display_word($rowstate, $wordtext);
                $rowletters = self::build_row_letters($rowstate['word'], $displayword, $rowstate['feedback']);
            } else if ($targetword !== '') {
                $rowletters = [];
                $wordlength = core_text::strlen($targetword);
                for ($j = 0; $j < $wordlength; $j++) {
                    $rowletters[] = [
                        'letter' => '',
                        'state' => 'empty',
                        'arialabel' => get_string('cell_state_empty_position', 'mod_playerwords', (object) [
                            'position' => $j + 1,
                            'total' => $wordlength,
                        ]),
                    ];
                }
            } else {
                $rowletters = [];
            }
            $rows[] = ['letters' => $rowletters];
        }

        return $rows;
    }

    /**
     * Returns a formatted countdown string, or empty if no cooldown is active.
     *
     * @param int $cooldownuntil Epoch when the cooldown ends, 0 if inactive.
     * @return string
     */
    public static function build_cooldown_text(int $cooldownuntil): string {
        if ($cooldownuntil <= 0) {
            return '';
        }
        $remaining = $cooldownuntil - time();
        return $remaining > 0 ? format_time($remaining) : '';
    }

    /**
     * Returns the Wordle-style feedback message for the end screen.
     *
     * @param array $state Session state.
     * @return string
     */
    public static function build_feedback_message(array $state): string {
        if (empty($state['finished'])) {
            return '';
        }
        if (!empty($state['forfeited'])) {
            return get_string('feedback_forfeited', 'mod_playerwords');
        }
        if (!empty($state['timedout'])) {
            return get_string('feedback_timeout', 'mod_playerwords');
        }
        if (!empty($state['won'])) {
            $keys = [
                'feedback_genius', 'feedback_magnificent', 'feedback_impressive',
                'feedback_splendid', 'feedback_great', 'feedback_phew',
            ];
            $index = min(max(0, (int)$state['attemptsused'] - 1), count($keys) - 1);
            return get_string($keys[$index], 'mod_playerwords');
        }
        return get_string('feedback_lost', 'mod_playerwords');
    }

    /**
     * Whether the grading method is meaningful to surface to the student: grading must be
     * enabled with a numeric point scale (this summary does not attempt to format a Moodle
     * scale grade), and more than one round must be possible — with exactly one round, every
     * grading method produces the same value, so naming it would only be noise.
     *
     * @param \stdClass $instance Activity instance.
     * @return bool
     */
    private static function grading_info_relevant(\stdClass $instance): bool {
        return (float)$instance->grade > 0 && (int)$instance->max_rounds !== 1;
    }

    /**
     * Resolves the localized name of the instance's configured grading method.
     *
     * Public so attempts_history_service can reuse it for the "my attempts" summary,
     * without duplicating the lookup against playerwords_get_grademethod_options().
     *
     * @param \stdClass $instance Activity instance.
     * @return string
     */
    public static function grademethod_name(\stdClass $instance): string {
        global $CFG;
        require_once($CFG->dirroot . '/mod/playerwords/lib.php');

        $options = playerwords_get_grademethod_options();
        return $options[(int)$instance->grademethod] ?? $options[PLAYERWORDS_GRADE_HIGHEST];
    }

    /**
     * Builds the grading-method explanation shown in the lobby before a round starts,
     * mirroring how mod_quiz tells students its grading method whenever more than one
     * attempt is possible (its "gradingmethod" info message on the quiz view page).
     *
     * @param \stdClass $instance Activity instance.
     * @return array
     */
    public static function build_grading_method_info(\stdClass $instance): array {
        if (!self::grading_info_relevant($instance)) {
            return ['showgradingmethodinfo' => false, 'gradingmethodinfo' => ''];
        }

        return [
            'showgradingmethodinfo' => true,
            'gradingmethodinfo' => get_string(
                'gradingmethodinfo',
                'mod_playerwords',
                self::grademethod_name($instance)
            ),
        ];
    }

    /**
     * Resolves the localized name of the instance's configured grade scoring mode.
     *
     * @param \stdClass $instance Activity instance.
     * @return string
     */
    public static function grade_scoring_mode_name(\stdClass $instance): string {
        global $CFG;
        require_once($CFG->dirroot . '/mod/playerwords/lib.php');

        $options = playerwords_get_scoring_mode_options();
        $mode = (int)($instance->gradescoringmode ?? PLAYERWORDS_SCORING_BINARY);
        return $options[$mode] ?? $options[PLAYERWORDS_SCORING_BINARY];
    }

    /**
     * Resolves the localized name of the instance's configured ranking scoring mode.
     *
     * @param \stdClass $instance Activity instance.
     * @return string
     */
    public static function ranking_scoring_mode_name(\stdClass $instance): string {
        global $CFG;
        require_once($CFG->dirroot . '/mod/playerwords/lib.php');

        $options = playerwords_get_scoring_mode_options();
        $mode = (int)($instance->rankingscoringmode ?? PLAYERWORDS_SCORING_BINARY);
        return $options[$mode] ?? $options[PLAYERWORDS_SCORING_BINARY];
    }

    /**
     * Builds the "ranking points always use a base of 100, and here is how Binary/
     * Linear affect that" explanation shown on the standalone ranking page — the
     * ranking's own base is fixed and independent of the grade, so this is meaningful
     * regardless of whether the activity is graded at all.
     *
     * @param \stdClass $instance Activity instance.
     * @return string
     */
    public static function ranking_scoring_explanation(\stdClass $instance): string {
        global $CFG;
        require_once($CFG->dirroot . '/mod/playerwords/lib.php');

        $mode = (int)($instance->rankingscoringmode ?? PLAYERWORDS_SCORING_BINARY);
        $detailkey = $mode === PLAYERWORDS_SCORING_LINEAR
            ? 'ranking_scoringexplanation_linear'
            : 'ranking_scoringexplanation_binary';

        return get_string('ranking_scoringexplanation', 'mod_playerwords', get_string($detailkey, 'mod_playerwords'));
    }

    /**
     * Builds the "worth up to N points — scoring mode" summary shown in the lobby
     * before a round starts. Unlike build_grading_method_info(), this is not gated on
     * more than one round being possible: the point value and scoring mode are
     * meaningful even when the activity only ever allows a single round.
     *
     * @param \stdClass $instance Activity instance.
     * @return array
     */
    public static function build_grade_summary_info(\stdClass $instance): array {
        if ((float)$instance->grade <= 0) {
            return ['showgradesummary' => false, 'gradesummary' => ''];
        }

        return [
            'showgradesummary' => true,
            'gradesummary' => get_string('lobby_gradesummary', 'mod_playerwords', (object)[
                'points' => format_float((float)$instance->grade, 2),
                'scoringmode' => self::grade_scoring_mode_name($instance),
            ]),
        ];
    }

    /**
     * Builds the ranking template context fields.
     *
     * Always returns the full key set (even when show_ranking is disabled or the round is
     * not finished) so the shape stays stable for both Mustache rendering and the strongly
     * typed AJAX external functions. The inline ranking rows are only ever populated once
     * show_ranking is enabled and the round has finished; the rankingurl link is always present.
     *
     * @param \stdClass $instance Activity instance record.
     * @param \stdClass $cm Course module record.
     * @param int $userid Current user id.
     * @param bool $roundfinished Whether the current round is finished.
     * @return array
     */
    public static function build_ranking_context(
        \stdClass $instance,
        \stdClass $cm,
        int $userid,
        bool $roundfinished
    ): array {
        $base = [
            'showranking'          => !empty($instance->show_ranking),
            'rankingurl'           => (new moodle_url('/mod/playerwords/ranking.php', ['id' => $cm->id]))->out(false),
            'rankingviewfulllabel' => get_string('ranking_viewfull', 'mod_playerwords'),
            'rankingtitle'         => get_string('ranking_title', 'mod_playerwords'),
            'rankingpositionlabel' => get_string('ranking_position', 'mod_playerwords'),
            'rankingplayerlabel'   => get_string('ranking_player', 'mod_playerwords'),
            'rankingpointslabel'   => get_string('ranking_points', 'mod_playerwords'),
            'rankingemptylabel'    => get_string('ranking_empty', 'mod_playerwords'),
            'rankingrows'          => [],
            'rankinghasoutsider'   => false,
            'rankingoutsiderrow'   => [
                'position' => 0,
                'fullname' => '',
                'totalscore' => format_float(0, 2),
                'iscurrentuser' => false,
            ],
            'rankingempty'         => true,
        ];

        if (empty($instance->show_ranking) || !$roundfinished) {
            return $base;
        }

        $ranking = ranking_service::get_ranking($instance, $cm, $userid);
        $base['rankingrows']        = $ranking['rows'];
        $base['rankinghasoutsider'] = $ranking['hasoutsider'];
        $base['rankingoutsiderrow'] = $ranking['outsiderrow'] ?? $base['rankingoutsiderrow'];
        $base['rankingempty']       = $ranking['isempty'];

        return $base;
    }

    /**
     * Builds the post-round result context: reveal, cooldown and ranking.
     *
     * When $roundfinished is false, every reveal-related field is structurally blank —
     * this method never reads the target word/definition into the response unless the
     * round has actually finished, since that is the security boundary for AJAX callers.
     *
     * @param \stdClass $instance Activity instance record.
     * @param \stdClass $cm Course module record.
     * @param array $state Session state.
     * @param int $userid Current user id.
     * @param bool $roundfinished Whether the current round is finished.
     * @return array
     */
    public static function build_round_result_context(
        \stdClass $instance,
        \stdClass $cm,
        array $state,
        int $userid,
        bool $roundfinished
    ): array {
        $blank = [
            'feedbackmessage'       => '',
            'showreveal'            => false,
            'revealword'            => '',
            'revealwordlabel'       => get_string('revealwordlabel', 'mod_playerwords'),
            'showrevealconcept'     => false,
            'revealconcept'         => '',
            'revealconceptlabel'    => get_string('revealconceptlabel', 'mod_playerwords'),
            'showdefinition'        => false,
            'revealdefinition'      => '',
            'revealdefinitionlabel' => get_string('revealdefinitionlabel', 'mod_playerwords'),
            'cooldownremaining'     => 0,
            'cooldowntext'          => '',
            'cooldowncountdownlabel' => get_string('cooldowncountdownlabel', 'mod_playerwords'),
            'cooldownactive'        => false,
            'newroundlabel'         => get_string('newroundlabel', 'mod_playerwords'),
            'showscoreachieved'     => false,
            'scoreachieved'         => '',
            'scoreachievedlabel'    => get_string('scoreachievedlabel', 'mod_playerwords'),
            'roundsplayedlabel'     => '',
            'huditemgrantedlabel'   => '',
        ] + self::build_ranking_context($instance, $cm, $userid, false);

        if (!$roundfinished) {
            return $blank;
        }

        $concept = $state['concept'] ?? '';
        $wordtext = $state['wordtext'] ?? '';
        $showrevealconcept = $concept !== '' && core_text::strtolower($concept) !== core_text::strtolower($wordtext);

        // Computed fresh from the DB every time (never from session state), so a change
        // to cooldown_seconds or max_rounds takes effect immediately — see
        // round_service::compute_cooldown_until() for why.
        $cooldownuntil = round_service::compute_cooldown_until($instance, $userid);
        $restricted = round_service::get_round_restriction_notice($instance, $userid) !== null;

        return [
            'feedbackmessage'       => self::build_feedback_message($state),
            'showreveal'            => ($wordtext !== ''),
            'revealword'            => $wordtext,
            'revealwordlabel'       => $blank['revealwordlabel'],
            'showrevealconcept'     => $showrevealconcept,
            'revealconcept'         => $concept,
            'revealconceptlabel'    => $blank['revealconceptlabel'],
            'showdefinition'        => !empty($state['hint']),
            'revealdefinition'      => $state['hint'] ?? '',
            'revealdefinitionlabel' => $blank['revealdefinitionlabel'],
            'cooldownremaining'     => max(0, $cooldownuntil - time()),
            'cooldowntext'          => self::build_cooldown_text($cooldownuntil),
            'cooldowncountdownlabel' => $blank['cooldowncountdownlabel'],
            // Hides the new-round button for either reason: an active time-based
            // cooldown, or the round limit having been reached.
            'cooldownactive'        => $restricted,
            'newroundlabel'         => $blank['newroundlabel'],
            'showscoreachieved'     => (float)$instance->grade > 0,
            'scoreachieved'         => format_float((float)($state['score'] ?? 0.0), 2),
            'scoreachievedlabel'    => $blank['scoreachievedlabel'],
            'roundsplayedlabel'     => self::build_rounds_played_label($instance, $userid),
            'huditemgrantedlabel'   => self::build_hud_grant_label($instance, $state),
        ] + self::build_ranking_context($instance, $cm, $userid, true);
    }

    /**
     * Builds the "you received X× item" text shown after a won round, when the activity
     * has a win-grant item configured. Blank when there is nothing to announce (no grant
     * configured, or the round was not actually won) — and always blank for the guest
     * account, which round_service::finish_round() never actually grants anything to.
     *
     * @param \stdClass $instance Activity instance record.
     * @param array $state Session state.
     * @return string
     */
    private static function build_hud_grant_label(\stdClass $instance, array $state): string {
        $grantitem = (int)($instance->hud_win_grant_item ?? 0);
        if ($grantitem <= 0 || empty($state['won']) || isguestuser()) {
            return '';
        }

        $itemname = hud_service::get_item_name_plain(hud_service::resolve_block_instance_id($instance), $grantitem);
        if ($itemname === '') {
            return '';
        }

        return get_string('hud_grantedlabel', 'mod_playerwords', (object)[
            'qty'  => max(1, (int)($instance->hud_win_grant_qty ?? 1)),
            'item' => $itemname,
        ]);
    }

    /**
     * Builds the "X of Y× item" balance/cost text for a PlayerHUD-gated action, and
     * whether the user currently has enough to afford it. Shared by the lobby's
     * start-round cost and the round panel's hint cost — same shape, same decision
     * (own balance vs configured requirement), different action.
     *
     * @param int $blockinstanceid Block instance ID the item must belong to.
     * @param int $itemid PlayerHUD item id, 0 disables the check.
     * @param int $requiredqty Quantity required by the activity's configuration.
     * @param int $userid Current user id.
     * @return array {applies: bool, label: string, canafford: bool}
     */
    private static function build_hud_cost_info(int $blockinstanceid, int $itemid, int $requiredqty, int $userid): array {
        $blank = ['applies' => false, 'label' => '', 'canafford' => true];

        if ($itemid <= 0) {
            return $blank;
        }

        $itemname = hud_service::get_item_name_plain($blockinstanceid, $itemid);
        if ($itemname === '') {
            return $blank;
        }

        $requiredqty = max(1, $requiredqty);
        $availableqty = hud_service::get_available_quantity($blockinstanceid, $userid, $itemid);

        $label = get_string('hud_balancecost', 'mod_playerwords', (object)[
            'available' => $availableqty,
            'required'  => $requiredqty,
            'item'      => $itemname,
        ]);

        return [
            'applies' => true,
            'label' => $label,
            'canafford' => ($availableqty >= $requiredqty),
        ];
    }

    /**
     * Builds the "rounds played" counter text (e.g. "3 / 10" or "3 / ∞"), shown in the
     * lobby before starting and again in the post-round report, so students always know
     * how many rounds they have used against the activity's configured round limit.
     *
     * @param \stdClass $instance Activity instance record.
     * @param int $userid Current user id.
     * @return string
     */
    private static function build_rounds_played_label(\stdClass $instance, int $userid): string {
        $maxrounds = (int)$instance->max_rounds;
        $maxlabel = $maxrounds > 0 ? (string)$maxrounds : "\u{221E}";

        return get_string('roundsplayed', 'mod_playerwords', (object)[
            'played' => round_service::count_rounds_played($instance, $userid),
            'max'    => $maxlabel,
        ]);
    }

    /**
     * Builds the pre-round lobby context.
     *
     * The guest account never sees a PlayerHUD start cost — round_service::start_round()
     * waives it entirely for guests, so showing one here (and possibly blocking canstart
     * on a balance the guest doesn't have) would misrepresent what actually happens.
     *
     * @param \stdClass $instance Activity instance record.
     * @param array $state Session state.
     * @param int $userid Current user id.
     * @return array
     */
    public static function build_lobby_context(\stdClass $instance, array $state, int $userid): array {
        $hudstartcost = false;
        $hudstartcostlabel = '';
        $canstart = true;
        $roundcostitem = (int)($instance->hud_round_cost_item ?? 0);
        if ($roundcostitem > 0 && empty($state['finished']) && empty($state['roundstarted']) && !isguestuser()) {
            $info = self::build_hud_cost_info(
                hud_service::resolve_block_instance_id($instance),
                $roundcostitem,
                (int)($instance->hud_round_cost_qty ?? 1),
                $userid
            );
            $hudstartcost = $info['applies'];
            $hudstartcostlabel = $info['label'];
            $canstart = $info['canafford'];
        }

        return [
            'timerenabled' => ((int)$instance->timer_seconds > 0),
            'lobbytimerinfo' => (
                (int)$instance->timer_seconds > 0
                    ? get_string('lobby_timerinfo', 'mod_playerwords', format_time((int)$instance->timer_seconds))
                    : ''
            ),
            'hudstartcost' => $hudstartcost,
            'hudstartcostlabel' => $hudstartcostlabel,
            'canstart' => $canstart,
            'startlabel' => get_string('startround', 'mod_playerwords'),
            'roundsplayedlabel' => self::build_rounds_played_label($instance, $userid),
        ] + self::build_grade_summary_info($instance) + self::build_grading_method_info($instance);
    }

    /**
     * Builds the active-round panel context: status line, hint control, grid, plus
     * whichever of round_play/round_result applies for the current state.
     *
     * The guest account never sees a PlayerHUD hint cost, for the same reason
     * build_lobby_context() hides the round-start cost — round_service::reveal_hint()
     * waives it entirely for guests.
     *
     * @param \stdClass $instance Activity instance record.
     * @param \stdClass $cm Course module record.
     * @param array $state Session state.
     * @param string $targetword Current normalized target word.
     * @param int $userid Current user id.
     * @return array
     */
    public static function build_round_panel_context(
        \stdClass $instance,
        \stdClass $cm,
        array $state,
        string $targetword,
        int $userid
    ): array {
        $roundfinished = !empty($state['finished']);

        $hudhintcost = false;
        $hudhintcostlabel = '';
        $canaffordhint = true;
        $hintcostitem = (int)($instance->hud_hint_cost_item ?? 0);
        if (
            $hintcostitem > 0
            && !empty($instance->hints_enabled)
            && !empty($state['hint'])
            && empty($state['hintrevealed'])
            && !isguestuser()
        ) {
            $info = self::build_hud_cost_info(
                hud_service::resolve_block_instance_id($instance),
                $hintcostitem,
                (int)($instance->hud_hint_cost_qty ?? 1),
                $userid
            );
            $hudhintcost = $info['applies'];
            $hudhintcostlabel = $info['label'];
            $canaffordhint = $info['canafford'];
        }

        $timeleft = 0;
        if (
            !$roundfinished
            && (int)$instance->timer_seconds > 0
            && !empty($state['roundstarted'])
            && !empty($state['starttime'])
        ) {
            $timeleft = max(0, (int)$instance->timer_seconds - (time() - (int)$state['starttime']));
        }

        return [
            'attemptslabel' => get_string('attemptslabel', 'mod_playerwords'),
            'attemptsused' => (int)$state['attemptsused'],
            'maxattempts' => (int)$instance->max_attempts,
            'timerenabled' => ((int)$instance->timer_seconds > 0),
            'timerlabel' => get_string('timerlabel', 'mod_playerwords'),
            'timeleft' => $timeleft,
            'hintlabel' => get_string('hintlabel', 'mod_playerwords'),
            'hintvalue' => !empty($state['hintrevealed']) ? ($state['hint'] ?? '') : '',
            'showhint' => !empty($state['hintrevealed']) && !empty($state['hint']),
            'canhint' => !empty($instance->hints_enabled)
                && !empty($state['hint'])
                && empty($state['hintrevealed'])
                && empty($state['finished']),
            'hintbuttonlabel' => get_string('hintbuttonlabel', 'mod_playerwords'),
            'hudhintcost' => $hudhintcost,
            'hudhintcostlabel' => $hudhintcostlabel,
            'canaffordhint' => $canaffordhint,
            'rows' => self::build_grid_rows($state, $targetword, (int)$instance->max_attempts),
            'roundfinished' => $roundfinished,
            'guesslabel' => get_string('guesslabel', 'mod_playerwords'),
            'guessplaceholder' => get_string('guessplaceholder', 'mod_playerwords'),
            'guessmaxlength' => ($targetword !== '') ? core_text::strlen($targetword) : (int)$instance->max_length,
            'submitguess' => get_string('submitguess', 'mod_playerwords'),
            'forfeitlabel' => get_string('forfeitbutton', 'mod_playerwords'),
            'forfeitconfirm' => get_string('forfeitconfirm', 'mod_playerwords'),
            'keyboardlabel' => get_string('keyboard_label', 'mod_playerwords'),
            'keyboardenterlabel' => get_string('keyboard_enter', 'mod_playerwords'),
            'keyboardentertext' => get_string('keyboard_enter_text', 'mod_playerwords'),
            'keyboardbackspacelabel' => get_string('keyboard_backspace', 'mod_playerwords'),
        ] + self::build_round_result_context($instance, $cm, $state, $userid, $roundfinished);
    }
}
