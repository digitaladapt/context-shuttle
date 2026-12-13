<?php

declare(strict_types=1);

namespace App\Alarms;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * The one place an alarm's schedule is decided.
 *
 * A schedule is three shapes ({@see Recurrence}) and, for each, the answer
 * to two questions the store asks of it: when is this alarm first due, and
 * — once it has fired — when is it due next. Both answers are computed
 * against a *now* the caller supplies (the store passes the tick's now; the
 * tool passes the clock's), so the same definition drives both the moment
 * of setting and every advance afterward, and the schedule cannot drift
 * between them.
 *
 * The recurring rules, precisely:
 *
 * - **interval** fires at `anchor + k·every` for k ≥ 1 — one full interval
 *   after the anchor, never at the anchor itself (setting "every 8 hours"
 *   is a thought you are having now; the first fire is 8 hours out), and
 *   always on the anchor's phase. A store that was down for three slots
 *   does not backfill them: the next slot after *now* is the due one, so a
 *   missed alarm is missed once, not delivered three times.
 * - **daily** fires at the next occurrence of the wall clock strictly after
 *   *now*, in the deployment's timezone — today's if it is still ahead,
 *   otherwise tomorrow's. A wall time a daylight-saving jump skips does not
 *   exist; PHP resolves it forward (02:30 on the spring-forward day is
 *   03:30), and that normalization is accepted rather than refused because
 *   a daily schedule must survive one odd night a year.
 *
 * A `once` schedule has no next: `nextAfter()` returns null, and the store
 * reads that as the alarm's terminal state.
 */
final readonly class AlarmDefinition
{
    /**
     * The interval floor: below one minute an alarm is a busy-wait, and the
     * beat engine (this family's reason for existing) already wakes more
     * often than that.
     */
    public const int MIN_EVERY_SECONDS = 60;

    /**
     * The interval ceiling: thirty days. Longer than a month is a calendar
     * appointment's job, not an alarm's — and a caller that wants one is
     * better served by the calendar family than by an alarm ticking for a
     * month to fire once.
     */
    public const int MAX_EVERY_SECONDS = 2_592_000;

    private const string TIME_OF_DAY = '/^([01][0-9]|2[0-3]):[0-5][0-9]$/';

    private function __construct(
        public Recurrence $recurrence,
        public ?DateTimeImmutable $at,
        public ?int $everySeconds,
        public ?string $timeOfDay,
    ) {
    }

    public static function once(DateTimeImmutable $at): self
    {
        return new self(Recurrence::Once, $at, null, null);
    }

    public static function interval(int $everySeconds, ?DateTimeImmutable $anchor): self
    {
        if ($everySeconds < self::MIN_EVERY_SECONDS || $everySeconds > self::MAX_EVERY_SECONDS) {
            throw new InvalidArgumentException(\sprintf('every_seconds is between %d and %d — one minute to thirty days — got %d. Longer than a month is a calendar\'s job, not an alarm\'s.', self::MIN_EVERY_SECONDS, self::MAX_EVERY_SECONDS, $everySeconds));
        }

        return new self(Recurrence::Interval, $anchor, $everySeconds, null);
    }

    public static function daily(string $timeOfDay): self
    {
        $trimmed = trim($timeOfDay);

        if (1 !== preg_match(self::TIME_OF_DAY, $trimmed)) {
            throw new InvalidArgumentException(\sprintf('time_of_day is a 24-hour wall clock "HH:MM" in the deployment timezone, e.g. "08:00" — got \'%s\'.', $timeOfDay));
        }

        return new self(Recurrence::Daily, null, null, $trimmed);
    }

    /**
     * When this alarm is first due after being set at `$now`.
     */
    public function firstDue(DateTimeImmutable $now, DateTimeZone $zone): DateTimeImmutable
    {
        return match ($this->recurrence) {
            Recurrence::Once => $this->at ?? throw new InvalidArgumentException('A once-alarm needs its moment.'),
            Recurrence::Interval => $this->nextIntervalSlot($this->at ?? $now, $now, fromAnchor: false),
            Recurrence::Daily => $this->nextDailyOccurrence($now, $zone),
        };
    }

    /**
     * When this alarm is due next, having just fired its `$fired` slot at
     * `$now`. Null is terminal: a once-alarm is done.
     */
    public function nextAfter(DateTimeImmutable $fired, DateTimeImmutable $now, DateTimeZone $zone): ?DateTimeImmutable
    {
        return match ($this->recurrence) {
            Recurrence::Once => null,
            Recurrence::Interval => $this->nextIntervalSlot($fired, $now, fromAnchor: true),
            Recurrence::Daily => $this->nextDailyOccurrence($now, $zone),
        };
    }

    /**
     * The first slot on `$anchor`'s phase strictly after `$now`. With
     * `$fromAnchor` false the anchor itself is skipped (setting counts as
     * the anchor's moment); with it true the slot just fired is where
     * counting resumes — both collapse to "the next slot after now",
     * phase-locked, never backfilled.
     */
    private function nextIntervalSlot(DateTimeImmutable $anchor, DateTimeImmutable $now, bool $fromAnchor): DateTimeImmutable
    {
        $step = '+'.((string) ($this->everySeconds ?? 0)).' seconds';

        $slot = $fromAnchor ? $anchor : $anchor->modify($step);

        while ($slot <= $now) {
            $slot = $slot->modify($step);
        }

        return $slot;
    }

    /**
     * The next occurrence of the wall clock strictly after `$now`, in
     * `$zone` — today's if it is still ahead, else tomorrow's.
     */
    private function nextDailyOccurrence(DateTimeImmutable $now, DateTimeZone $zone): DateTimeImmutable
    {
        $candidate = new DateTimeImmutable(
            $now->setTimezone($zone)->format('Y-m-d').' '.$this->timeOfDay,
            $zone,
        );

        return $candidate > $now ? $candidate : $candidate->modify('+1 day');
    }
}
