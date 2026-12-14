# Changelog — mod_playerwords

All notable changes to this plugin are documented here.
Format follows [Keep a Changelog](https://keepachangelog.com/en/1.0.0/).

---

## [v1.2.0] — 2026-12-14

### Added
- The AI word generator tells teachers that what they type is sent to an AI provider, and asks them
  not to include personal data of students. The field points to the notice, so screen readers read
  it with it.

## [v1.1.0] — 2026-12-09

### Changed
- A student's name and points no longer reach classmates in the ranking before the student knows.
  Until they are told, classmates see them as "Anonymous student", in the same place and with the
  same points. The first time the student opens the game after entering the ranking, a notice says
  what classmates see and offers to stay anonymous; the ranking page lets them change it later. The
  choice is shared by every PlayerWords activity of the site. Students already in the ranking are
  told on their next visit. The help of "Show ranking" explains this to the teacher.
- Generating words with AI now shows the site's AI usage policy before the first request, as
  Moodle's own AI features do, and the server refuses a request from a user who has not accepted it.
- The activity description in the activity chooser no longer leans on the Wordle name.

### Fixed
- Where a course or activity turns off "Allow AI tools for this course" (Moodle 5.1 and later), the
  AI tools are no longer offered and the server refuses AI requests, whatever AI source the site
  uses, the AI Hub included. Before, only Moodle's AI providers followed the setting.
- A delete confirmation that cannot open now shows the error instead of doing nothing.

## [v1.0.9] — 2026-11-12

### Fixed
- The course page and the activity page no longer fail with a "missing completion conditions"
  error when "Receive a passing grade" is ticked together with the activity's own completion
  rule (attempts).
- Saving Moodle's "Default activity completion" page no longer erases the attempts rule from
  the defaults of every new activity.
- A term or hint that the AI answers with a list or an object instead of text is no longer saved
  as the word "Array": a term left empty is dropped as before, and a hint falls back to the
  definition field.

### Changed
- The activity icon is a new joystick drawing, in the plugin's own colours.

## [v1.0.8] — 2026-10-15

### Fixed
- The name of a PlayerHUD item no longer shows entities such as `&amp;` in the lobby cost
  and in the "you received" text: an item called "Tom & Jerry" is now shown as typed.
- The course and word-list columns each had a second index identical to the one Moodle already
  creates for the foreign key, so the database held two identical indexes on each. The upgrade
  removes the duplicate and leaves exactly one index on each column.

## [v1.0.7] — 2026-10-02

### Fixed
- Changing the "Grading method", or the "Maximum rounds per student" used by "Average over all
  required rounds", now recalculates every student's grade right away. Previously the grades
  already in the gradebook stayed calculated the old way until each student played another
  round.
- Grades sent to the gradebook now carry their submission date: the time the student finished
  the round that produced the grade (for the average methods, the latest round). Moodle's
  reports, and plugins that read the gradebook such as late-penalty tools, no longer mistake a
  later recalculation for a new submission.

## [v1.0.6] — 2026-09-25

### Confirmed
- Tested and confirmed compatible with Moodle 5.3.

## [v1.0.5] — 2026-09-08

### Fixed
- A page load requested the activity's own stylesheet manually, on top of the copy Moodle
  already loads automatically for every plugin — a harmless but unnecessary duplicate request,
  flagged by a Moodle Plugin Directory review.
- Round state (the current word, guesses so far, hint, timer) moved from the raw session
  object to Moodle's Cache API in session mode, the platform's recommended approach for this
  kind of per-student data — no change in behaviour for players.

---

## [v1.0.4] — 2026-08-31

### Fixed
- Uninstalling the activity left every `mod_playerwords_*` entry behind in the site's user
  preferences table (including the site-wide "seen intro" flag) instead of removing them,
  because the pre-uninstall cleanup hook was defined under a function name core never calls.

---

## [v1.0.3] — 2026-08-28

### Fixed
- A pass grade set on the activity was accepted by the form but never actually applied to the
  gradebook item, because core's grade update function silently drops that field. Grades below
  the configured pass mark could show as passed everywhere the gradebook reports pass/fail
  status.

---

## [v1.0.2] — 2026-08-22

### Fixed
- Item spends to start a round or reveal the hint were recorded in PlayerHUD's ledger without
  attribution to PlayerWords, showing up in a student's history and reports as a generic
  transaction instead of tied to the activity.
- The PlayerHUD integration could throw a fatal error on a site running `block_playerhud` older
  than v1.7.1, instead of falling back to no integration as intended. The plugin's own settings
  page now also tells an outdated PlayerHUD apart from a missing one, pointing the admin at the
  real fix (upgrade the block) instead of a misleading "not installed" message.

---

## [v1.0.1] — 2026-08-22

### Fixed
- Restored `db/upgrade.php`, with no upgrade steps yet — the Moodle Plugins directory
  submission validator requires this file to exist in the plugin archive even when there
  is no migration to run.

---

## [v1.0.0] — 2026-08-22

### Added
- Initial stable release: a Wordle-style vocabulary activity for Moodle. Students guess a
  hidden word within a configurable number of attempts, one letter box at a time — click any
  box to fix that letter without retyping the whole word, move between boxes with the
  Left/Right arrow keys, and type from a physical keyboard even before clicking in — with
  colour-coded and symbol feedback (colourblind-safe) and an on-screen virtual keyboard,
  including a long-press accent picker on vowel keys.
- Word sources: manual entry (letters-only, duplicate-checked against the whole pool
  regardless of source), automatic import from the course Glossary (with per-activity
  stopword filtering and multi-word concept splitting into individual guessable words,
  flagged in the management table), and AI-assisted generation via `local_aihub` (BYOK) or
  Moodle's `core_ai` subsystem, respecting the per-course "Enable AI tools" toggle. A live,
  AJAX-updated eligible-word count and an inactive-word warning help teachers keep the pool
  playable.
- A toggleable hidden-hint system: hint reveal can be turned off entirely for the activity,
  or left on (optionally at a PlayerHUD item cost).
- Optional restriction of guesses to the activity's own approved word pool, rejecting any
  other letter combination without spending an attempt.
- Optional integration with `block_playerhud`: an item can be required to start a round or to
  reveal the hint, and an item can be granted for each round won, with an anti-farming rule
  that withholds the bonus XP on activities configured for unlimited rounds. A configured cost
  is shown up front and the action disabled before the click, never just rejected after; a
  cost pointing at a deleted or foreign-course item is waived rather than locking the student
  out.
- Configurable round rules: attempt limit, word length range, optional timer, round limit
  (with a rounds-played counter) with a configurable cooldown between rounds, word mode
  (random with no immediate repeat, or a shared sequence for the whole class), and
  accent-insensitive matching with true-spelling reveal at the end of the round.
- Grading: four grading methods (highest, average, first attempt, last attempt) combined with
  binary or linear scoring, fully integrated with the Moodle gradebook and locked once a real
  grade exists.
- Top-5 ranking leaderboard (respecting separate groups) and per-student attempt history, with
  a paginated, sortable, filterable all-students report for whoever manages the activity.
- Custom activity completion rule (minimum attempts).
- First-visit onboarding: the how-to-play modal opens automatically once, site-wide, the very
  first time a student encounters the activity, and is always reachable again from the
  toolbar.
- Accessibility: WCAG AA colour contrast, non-colour visual indicators on the guess grid,
  `aria-label`s describing every cell (including its position while still empty), and a live
  region announcing state changes for screen readers.
- Backup and restore (moodle2), full Privacy API compliance, and Portuguese (pt_br)
  translation alongside English.
