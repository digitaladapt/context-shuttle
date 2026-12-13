<?php

declare(strict_types=1);

namespace App\Tests\Unit\Alarms;

use App\Alarms\AlarmStore;
use App\Calendar\Domain\TimeZoneRule;
use App\Messages\MessageStore;
use App\Tool\Alarms\AlarmTool;
use DateTimeZone;
use InvalidArgumentException;
use Override;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

/**
 * Unit tests for the alarm tools, against throwaway SQLite files so the
 * real stores' behaviour is exercised without a network or a kernel.
 *
 * The assertions cover the grammar the tool owns (which parameters belong
 * to which repeat shape, what `at` accepts) and the store's contract
 * (replace-not-duplicate, cancel-then-refuse, fire-into-the-message-store)
 * — the behaviours a resident's obligations depend on, checked from the
 * caller's side of both surfaces.
 *
 * @internal
 *
 * @covers \App\Tool\Alarms\AlarmTool
 */
final class AlarmToolTest extends TestCase
{
    private const string TZ = 'America/New_York';

    private ?MockClock $clock = null;
    private ?AlarmTool $tool = null;
    private ?MessageStore $messages = null;
    private string $path = '';
    private string $messagesPath = '';

    #[Override]
    protected function setUp(): void
    {
        $dir = sys_get_temp_dir();
        $this->path = $dir.'/resident-alarms-tool-test-'.getmypid().'.sqlite';
        $this->messagesPath = $dir.'/resident-alarms-tool-messages-test-'.getmypid().'.sqlite';

        $this->clock = new MockClock('2026-03-01 12:00:00', new DateTimeZone(self::TZ));
        $this->messages = new MessageStore($dir, $this->messagesPath);
        $this->tool = new AlarmTool(
            new AlarmStore($dir, $this->path, $this->messages, new TimeZoneRule(self::TZ)),
            $this->clock,
            new TimeZoneRule(self::TZ),
        );

        parent::setUp();
    }

    #[Override]
    protected function tearDown(): void
    {
        foreach ([$this->path, $this->messagesPath] as $file) {
            foreach (['', '-wal', '-shm'] as $suffix) {
                @unlink($file.$suffix);
            }
        }

        parent::tearDown();
    }

    public function test_set_once_stores_and_confirms(): void
    {
        $result = $this->tool->alarmSet(
            name: 'dentist',
            message: 'Dentist appointment today at 15:00.',
            at: '2026-03-02T10:00',
        );

        self::assertTrue($result['stored']);
        self::assertFalse($result['updated']);
        self::assertSame('once', $result['repeat']);
        self::assertSame('active', $result['status']);
        self::assertSame(0, $result['fires']);
        self::assertSame('2026-03-02T10:00:00-05:00', $result['next_fire_at']);
        self::assertFalse($result['message_truncated']);
    }

    public function test_set_interval_computes_the_first_fire_from_now(): void
    {
        $result = $this->tool->alarmSet(
            name: 'mail-sort',
            message: 'Check the unprocessed folder and sort mail.',
            repeat: 'interval',
            every_seconds: 8 * 3600,
        );

        // Now is 2026-03-01 12:00 local; the first fire is 20:00.
        self::assertSame('interval', $result['repeat']);
        self::assertSame(28800, $result['every_seconds']);
        self::assertSame('2026-03-01T20:00:00-05:00', $result['next_fire_at']);
    }

    public function test_set_interval_honours_a_past_anchor(): void
    {
        $result = $this->tool->alarmSet(
            name: 'mail-sort',
            message: 'Sort mail.',
            repeat: 'interval',
            every_seconds: 3600,
            at: '2026-02-01T00:00',
        );

        // Anchor 2026-02-01 00:00 local, hourly: the next slot after now
        // (2026-03-01 12:00) is 13:00 — phase-locked, not backfilled.
        self::assertSame('2026-03-01T13:00:00-05:00', $result['next_fire_at']);
    }

    public function test_set_daily_takes_the_next_occurrence(): void
    {
        $result = $this->tool->alarmSet(
            name: 'morning-briefing',
            message: 'Time to prepare the morning briefing.',
            repeat: 'daily',
            time_of_day: '08:00',
        );

        // 12:00 local now; today's 08:00 has passed, so tomorrow's.
        self::assertSame('daily', $result['repeat']);
        self::assertSame('08:00', $result['time_of_day']);
        self::assertSame('2026-03-02T08:00:00-05:00', $result['next_fire_at']);
    }

    public function test_setting_an_active_name_replaces_not_duplicating(): void
    {
        $first = $this->tool->alarmSet('briefing', 'First message.', repeat: 'daily', time_of_day: '08:00');
        self::assertFalse($first['updated']);
        self::assertSame(1, $first['id']);

        $second = $this->tool->alarmSet('briefing', 'Second message.', repeat: 'daily', time_of_day: '09:00');
        self::assertTrue($second['updated']);
        self::assertSame($first['id'], $second['id']);
        self::assertSame('Second message.', $second['message']);

        $list = $this->tool->alarmList();
        self::assertSame(1, $list['active']);
    }

    public function test_a_fired_name_is_free_again(): void
    {
        // A once-alarm in the immediate future, then let it fire.
        $this->tool->alarmSet('one-shot', 'Do the thing.', at: '2026-03-01T12:01');
        $this->clock->sleep(120);

        $store = new AlarmStore(
            sys_get_temp_dir(),
            $this->path,
            $this->messages,
            new TimeZoneRule(self::TZ),
        );
        $sweep = $store->tick($this->clock->now());
        self::assertSame(1, $sweep['count']);

        // Re-setting the fired name creates a new active alarm, and the
        // history (the fired row) is still listed.
        $again = $this->tool->alarmSet('one-shot', 'Do it again.', at: '2026-03-01T18:00');
        self::assertFalse($again['updated']);
        self::assertNotSame(1, $again['id']);

        $list = $this->tool->alarmList();
        self::assertSame(2, $list['count']);
        self::assertSame(1, $list['active']);
    }

    public function test_a_fired_alarm_lands_in_the_message_store_as_its_sender(): void
    {
        $this->tool->alarmSet(
            name: 'mail-sort',
            message: 'Check the unprocessed folder.',
            repeat: 'interval',
            every_seconds: 60,
            conversation: 'default',
        );

        $store = new AlarmStore(
            sys_get_temp_dir(),
            $this->path,
            $this->messages,
            new TimeZoneRule(self::TZ),
        );

        // The interval floor is 60s, so sleep just past the first slot.
        $this->clock->sleep(61);
        $sweep = $store->tick($this->clock->now());

        self::assertSame(1, $sweep['count']);
        self::assertSame('mail-sort', $sweep['fired'][0]['name']);

        $page = $this->messages->after(
            \App\Messages\ConversationName::from('default'),
            0,
            50,
        );
        self::assertSame(1, $page['count']);
        self::assertSame('alarm:mail-sort', $page['messages'][0]['sender']);
        self::assertSame('Check the unprocessed folder.', $page['messages'][0]['body']);
    }

    public function test_tick_fires_only_what_is_due_and_advances_the_rest(): void
    {
        $store = new AlarmStore(
            sys_get_temp_dir(),
            $this->path,
            $this->messages,
            new TimeZoneRule(self::TZ),
        );

        $this->tool->alarmSet('due-now', 'Due.', at: '2026-03-01T12:01');
        $this->tool->alarmSet('not-yet', 'Later.', at: '2026-03-01T18:00');
        $this->tool->alarmSet('recurring', 'Again and again.', repeat: 'interval', every_seconds: 60);

        $this->clock->sleep(90);
        $sweep = $store->tick($this->clock->now());

        self::assertSame(2, $sweep['count'], 'due-now and recurring are both due');
        $names = array_column($sweep['fired'], 'name');
        self::assertContains('due-now', $names);
        self::assertContains('recurring', $names);
        self::assertNotContains('not-yet', $names);

        // The once-alarm is finished; the interval is one interval out again.
        $list = $this->tool->alarmList();
        $byName = array_column($list['alarms'], null, 'name');
        self::assertSame('fired', $byName['due-now']['status']);
        self::assertSame(1, $byName['due-now']['fires']);
        self::assertSame('active', $byName['recurring']['status']);
        self::assertSame(1, $byName['recurring']['fires']);
        self::assertSame(0, $byName['not-yet']['fires']);
    }

    public function test_a_missed_interval_fires_once_not_per_missed_slot(): void
    {
        $store = new AlarmStore(
            sys_get_temp_dir(),
            $this->path,
            $this->messages,
            new TimeZoneRule(self::TZ),
        );

        // Every minute, then let three slots pass.
        $this->tool->alarmSet('heartbeat', 'Beat.', repeat: 'interval', every_seconds: 60);
        $this->clock->sleep(60 * 4);

        $sweep = $store->tick($this->clock->now());

        self::assertSame(1, $sweep['count'], 'one fire for four missed slots');
        $list = $this->tool->alarmList();
        $byName = array_column($list['alarms'], null, 'name');
        self::assertSame(1, $byName['heartbeat']['fires']);
    }

    public function test_cancel_stops_the_schedule_and_frees_the_name(): void
    {
        $this->tool->alarmSet('briefing', 'Morning.', repeat: 'daily', time_of_day: '08:00');

        $cancelled = $this->tool->alarmCancel('briefing');
        self::assertTrue($cancelled['cancelled']);
        self::assertSame('cancelled', $cancelled['status']);

        $list = $this->tool->alarmList();
        self::assertSame(0, $list['active']);
        self::assertSame(1, $list['count'], 'cancelled history is kept, not deleted');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('No active alarm');

        $this->tool->alarmCancel('briefing');
    }

    public function test_the_grammar_refuses_parameters_from_the_wrong_shape(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("not 'time_of_day'");

        $this->tool->alarmSet(
            name: 'confused',
            message: 'A daily alarm with an interval.',
            repeat: 'interval',
            every_seconds: 3600,
            time_of_day: '08:00',
        );
    }

    public function test_once_without_at_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("needs 'at'");

        $this->tool->alarmSet(name: 'nope', message: 'When?');
    }

    public function test_a_past_once_at_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('already past');

        $this->tool->alarmSet(name: 'late', message: 'Too late.', at: '2026-02-01T08:00');
    }

    public function test_a_dst_skipped_wall_clock_is_refused(): void
    {
        // 2026-03-08 02:30 does not exist in America/New_York.
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('skipped by a daylight-saving change');

        $this->tool->alarmSet(name: 'spring-forward', message: 'Impossible time.', at: '2026-03-08T02:30');
    }

    public function test_a_nonexistent_date_is_refused_not_rolled(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('does not exist');

        $this->tool->alarmSet(name: 'feb-30', message: 'Never.', at: '2026-02-30T08:00');
    }

    public function test_at_accepts_an_explicit_offset(): void
    {
        $result = $this->tool->alarmSet(
            name: 'offset',
            message: 'Absolute time.',
            at: '2026-03-02T13:00:00+02:00',
        );

        // 13:00+02:00 is 06:00 local (-05:00).
        self::assertSame('2026-03-02T06:00:00-05:00', $result['next_fire_at']);
    }

    public function test_names_follow_the_grammar(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('alarm name');

        $this->tool->alarmSet(name: 'Not A Name', message: 'Bad handle.');
    }

    public function test_a_blank_message_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('nothing to store');

        $this->tool->alarmSet(name: 'empty', message: "  \n\t ", at: '2026-03-02T08:00');
    }

    public function test_a_long_message_is_truncated_on_a_character_boundary(): void
    {
        $long = str_repeat('é', 2500); // 5000 bytes, 2500 characters

        $result = $this->tool->alarmSet(name: 'long', message: $long, at: '2026-03-02T08:00');

        self::assertTrue($result['message_truncated']);
        self::assertSame(2000, \strlen($result['message']) / 2);
    }

    public function test_fires_in_due_order(): void
    {
        $store = new AlarmStore(
            sys_get_temp_dir(),
            $this->path,
            $this->messages,
            new TimeZoneRule(self::TZ),
        );

        // Due, due, not due — firing order is next_fire_at ascending.
        $this->tool->alarmSet('later-due', 'Second.', at: '2026-03-01T12:02');
        $this->tool->alarmSet('earlier-due', 'First.', at: '2026-03-01T12:01');

        $this->clock->sleep(150);
        $sweep = $store->tick($this->clock->now());

        self::assertSame(
            ['earlier-due', 'later-due'],
            array_column($sweep['fired'], 'name'),
        );
    }
}
