<?php

declare(strict_types=1);

namespace App\Tests\Unit\Alarms;

use App\Alarms\AlarmDefinition;
use App\Alarms\Recurrence;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Override;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the schedule arithmetic — the part of the alarms family
 * that must be exactly right, because every fired message rides on it.
 *
 * The three properties pinned here are the ones the design note states:
 * an interval's first fire is one full interval out (setting is not
 * firing), the schedule is phase-locked to its anchor (a missed slot is
 * not backfilled — the next slot after now fires once), and a daily
 * alarm takes the next occurrence of its wall clock strictly after now.
 *
 * @internal
 *
 * @covers \App\Alarms\AlarmDefinition
 */
final class AlarmDefinitionTest extends TestCase
{
    private const string TZ = 'America/New_York';

    private ?DateTimeZone $zone = null;

    #[Override]
    protected function setUp(): void
    {
        $this->zone = new DateTimeZone(self::TZ);

        parent::setUp();
    }

    public function test_a_once_alarm_has_no_next(): void
    {
        $at = self::at('2026-03-02T08:00:00');
        $definition = AlarmDefinition::once($at);

        self::assertSame($at, $definition->firstDue(self::at('2026-03-01T00:00:00'), $this->zone));
        self::assertNull($definition->nextAfter($at, $at->modify('+1 second'), $this->zone));
    }

    public function test_an_intervals_first_fire_is_one_full_interval_out(): void
    {
        $now = self::at('2026-03-01T12:00:00');
        $definition = AlarmDefinition::interval(8 * 3600, null);

        self::assertSame('2026-03-01T20:00:00', self::local($definition->firstDue($now, $this->zone)));
    }

    public function test_an_interval_is_phase_locked_to_its_anchor(): void
    {
        $anchor = self::at('2026-03-01T06:00:00');
        $definition = AlarmDefinition::interval(8 * 3600, $anchor);

        $now = self::at('2026-03-02T07:30:00'); // one full day, one slot missed
        self::assertSame('2026-03-02T14:00:00', self::local($definition->firstDue($now, $this->zone)));

        $fired = self::at('2026-03-02T14:00:00');
        $afterFire = $definition->nextAfter($fired, $fired->modify('+1 second'), $this->zone);
        self::assertSame('2026-03-02T22:00:00', self::local($afterFire));
    }

    public function test_a_past_anchor_phase_locks_without_backfill(): void
    {
        $anchor = self::at('2026-01-01T00:00:00');
        $definition = AlarmDefinition::interval(3600, $anchor);

        $now = self::at('2026-01-02T00:30:30');
        self::assertSame('2026-01-02T01:00:00', self::local($definition->firstDue($now, $this->zone)));
    }

    public function test_daily_takes_the_next_occurrence_strictly_after_now(): void
    {
        $definition = AlarmDefinition::daily('08:00');

        // 07:59 today — today's fire is still ahead.
        $before = self::at('2026-03-02T07:59:00');
        self::assertSame('2026-03-02T08:00:00', self::local($definition->firstDue($before, $this->zone)));

        // 08:00 exactly — "strictly after" means tomorrow's.
        $exactly = self::at('2026-03-02T08:00:00');
        self::assertSame('2026-03-03T08:00:00', self::local($definition->firstDue($exactly, $this->zone)));

        // After today's fire, next is tomorrow's — the ordinary advance.
        $after = self::at('2026-03-02T08:00:01');
        $next = $definition->nextAfter(self::at('2026-03-02T08:00:00'), $after, $this->zone);
        self::assertSame('2026-03-03T08:00:00', self::local($next));
    }

    public function test_daily_survives_the_dst_night_by_normalizing_forward(): void
    {
        // 2026-03-08: America/New_York springs forward, 02:00 → 03:00.
        $definition = AlarmDefinition::daily('02:30');

        $now = self::at('2026-03-08T01:00:00');
        $due = $definition->firstDue($now, $this->zone);

        // 02:30 local does not exist that night; PHP resolves it to 03:30,
        // and the schedule accepts that rather than refusing — a daily
        // alarm must survive one odd night a year.
        self::assertSame('2026-03-08 03:30:00', $due->setTimezone($this->zone)->format('Y-m-d H:i:s'));
    }

    public function test_interval_bounds_are_enforced(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('one minute to thirty days');

        AlarmDefinition::interval(59, null);
    }

    public function test_a_daily_time_must_be_a_wall_clock(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('24-hour wall clock');

        AlarmDefinition::daily('8 o\'clock');
    }

    public function test_the_repeat_vocabulary_is_closed(): void
    {
        self::assertSame(Recurrence::Once, Recurrence::fromParameter(null));
        self::assertSame(Recurrence::Once, Recurrence::fromParameter('  '));
        self::assertSame(Recurrence::Daily, Recurrence::fromParameter('DAILY'));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("repeat is 'once', 'interval' or 'daily'");

        Recurrence::fromParameter('cron');
    }

    private static function at(string $local): DateTimeImmutable
    {
        return new DateTimeImmutable($local, new DateTimeZone(self::TZ));
    }

    private static function local(DateTimeImmutable $instant): string
    {
        return $instant->format('Y-m-d\TH:i:s');
    }
}
