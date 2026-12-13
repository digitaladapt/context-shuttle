# ALARMS — the alarm-clock tool family

**Status:** shipped · always registered — the store is this gateway's own

## What this is

Three tools — `alarm_set`, `alarm_list`, `alarm_cancel` — plus a REST
surface (`GET /alarms`, `POST /alarms/tick`) over a native SQLite alarm
store. An alarm is **a message with a schedule attached**: when it comes
due, its message is posted to its conversation in the message store, from
sender `alarm:<name>`, and everything downstream of a message — delivery
to a resident's context as a user turn, re-reading after a compaction,
the visitor page — carries alarms for free.

Design origin: the resident project's needs (a personal assistant that
keeps its obligations without holding them in context — sort mail every
eight hours, brief the operator each morning, remind about a one-shot
errand). The alarm clock is what turns a resident from a fancy cron job
into something that can be trusted with chores: the *moment* is
guaranteed by the store, not by the resident remembering.

## The one design sentence

An alarm is how a caller guarantees a *moment*; the message family is how
anything reaches anyone; the alarm store is only the clock between them.
The fired message is not a digest and not a notification — it is a
first-class message in the log, attributed `alarm:<name>`, so a resident
reading its conversation back (`get_messages`) meets its own past
obligations alongside everyone else's words.

## The schedule vocabulary

Three shapes, closed by design — the moment the schedule language needs
a parser, a caller needs to reason about schedules instead of just
stating them:

| `repeat` | Takes | Fires |
|---|---|---|
| `once` | `at` | at that moment, then done |
| `interval` | `every_seconds` (and optionally `at` as anchor) | every interval on the anchor's phase |
| `daily` | `time_of_day` | at that wall clock every day, deployment-local |

The rules that matter:

- **Setting is not firing.** An interval's first fire is one full
  interval out. A `once` alarm whose `at` is already past is refused —
  the caller almost certainly mis-derived the time, and firing
  "immediately" would hide that.
- **Phase-locked, never backfilled.** An interval schedule counts from
  its anchor; a store that was down for three slots fires the *next* slot
  once, not the three missed ones. A missed alarm is missed once; a
  backfilled alarm is three messages about one obligation.
- **The deployment's timezone is the only timezone.** `time_of_day` and
  offsetless `at` values are read in `TZ`; every instant the family
  emits is rendered in it — the calendar family's rule (`TimeZoneRule`),
  reused rather than re-derived. A wall clock a DST jump skips is
  refused for `at` the same way the calendar's write path refuses it; a
  daily schedule at such a wall clock normalizes forward for the one odd
  night a year, because a daily alarm must survive it.
- **The grammar refuses confusion.** A parameter that does not belong to
  the chosen shape is refused, not ignored — a caller passing both
  `time_of_day` and `every_seconds` is confused about what it is
  building, and silently dropping half of that confusion buries it.

## What the store owns

- **Set means *make it so*.** Setting an active alarm's name replaces it
  — same row, same fire count, new message and schedule — rather than
  refusing as a duplicate. A resident adjusting its own obligation
  ("brief at 9 instead of 8") should not have to cancel-then-set, a
  dance whose failure mode is the silent gap where no alarm exists.
- **Cancel keeps history.** A cancelled alarm stays visible in
  `alarm_list` (with its fire count) and its name is free again — the
  partial unique index enforces uniqueness among *active* alarms only.
  Nothing is ever deleted: the alarm table reads as the record of every
  obligation this deployment ever had, kept or dropped.
- **Firing is transactional per sweep.** The tick holds an immediate
  write transaction across its whole pass, so two concurrent ticks
  cannot both fire one alarm. Within the sweep, a fire posts its message
  *before* advancing the row, so the crash window between the two can
  duplicate a message but never lose a fire — for an obligation clock,
  a duplicate is the honest failure; a lost alarm is exactly the failure
  this family exists to prevent.
- **The tick belongs to the harness.** There is deliberately no tool for
  it. A caller that could tick the clock would be a caller deciding when
  its own obligations come due — the one thing an alarm exists to decide
  for it. The beat engine calls `POST /alarms/tick` once per cycle,
  exactly as it polls the message outbox. An empty sweep is a 200:
  "nothing due" is the clock's steady state.

Storage follows the message store's pattern: no ORM, no migrations,
schema ensured idempotently on first use, never probed at boot (a
directory that cannot be written must not stop the gateway from serving
its other tools). `ALARMS_DB` names the path; default
`var/alarms.sqlite`. Instants are stored UTC ISO 8601 and rendered in
`TZ` on the way out.

## What passes through to the message family

The fired alarm *is* a message, so the message family's rules apply
verbatim: the body is normalized (UTF-8-scrubbed, control characters
stripped, capped at 4000 bytes on a character boundary, refused when
blank) and the conversation name is an address (`default` when unnamed).
A fired alarm lands in the same store, the same id space, and the same
conversations `send_message` writes — a cursor from `get_messages` pages
past fired alarms, and the REST surface shows them.

## The intervals

- **Floor: one minute** (`every_seconds ≥ 60`). Below that an alarm is a
  busy-wait, and the beat engine already wakes more often than that.
- **Ceiling: thirty days.** Longer than a month is a calendar
  appointment's job, not an alarm's — and the calendar family exists.

## Verification

- `tests/Unit/Alarms/AlarmDefinitionTest.php` — the schedule arithmetic:
  first-fire-out, phase-lock, no backfill, daily next-occurrence, the
  DST night, bounds and the closed repeat vocabulary.
- `tests/Unit/Alarms/AlarmToolTest.php` — the grammar and the store,
  from the caller's side: replace-not-duplicate, cancel-then-refuse,
  fire-into-the-message-store-as-`alarm:<name>`, fired-names-free-again,
  ordering, truncation, refusals.
- `tests/Integration/AlarmsRestTest.php` — the whole kernel: family
  registration, a tool-set alarm firing on the REST tick and appearing
  in `GET /messages` (one store, one id space, three surfaces), the
  listing mirroring the tools' store, and bad grammar as 422.

## What is deliberately not here

- **Cron expressions.** An alarm is an obligation a resident states in
  conversation; the three shapes cover "at a moment", "every so often",
  and "each day at". Richer calendars are the calendar family's job.
- **Snooze.** A snoozed alarm is a new alarm with a different moment;
  the caller can set one, and a button that hides that exchange behind
  the store would take a decision the caller should see itself making.
- **Wakeup side effects.** The tick fires messages; it does not wake
  models, run tools, or start runs. What a fired message *causes* is the
  consuming side's business (the beat engine delivers it to the
  resident's context; the resident decides what to do about it) — the
  alarm guarantees the moment, not the reaction.
