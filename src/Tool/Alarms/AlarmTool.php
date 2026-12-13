<?php

declare(strict_types=1);

namespace App\Tool\Alarms;

use App\Alarms\AlarmDefinition;
use App\Alarms\AlarmName;
use App\Alarms\AlarmStore;
use App\Alarms\Recurrence;
use App\Calendar\Domain\TimeZoneRule;
use App\Messages\ConversationName;
use App\Messages\ConversationNameException;
use App\Messages\MessageBody;
use DateTimeImmutable;
use Exception;
use InvalidArgumentException;
use Symfony\Component\Clock\ClockInterface;

/**
 * The alarms family: set, list, cancel — the model-facing half of the alarm
 * clock, over {@see AlarmStore}.
 *
 * The family's one purpose is durable obligation. A resident's context is
 * rebuilt every epoch and its memory is only what it wrote down; an alarm
 * is the guarantee that survives both, because it lives in a SQLite file
 * the resident never has to remember. The message it fires should say what
 * to do and why — the alarm guarantees the moment, the caller decides what
 * the moment means.
 *
 * What the tool decides, and what it passes through:
 *
 * - **The parameter grammar per repeat shape.** `once` takes `at` only;
 *   `interval` takes `every_seconds` (and optionally `at` as the anchor);
 *   `daily` takes `time_of_day` only. A parameter that does not belong to
 *   the chosen shape is refused, not ignored — a caller passing both
 *   `time_of_day` and `every_seconds` is confused about what it is
 *   building, and silently dropping half of that confusion buries it.
 * - **`at` is read strictly.** ISO 8601, with or without an offset;
 *   offsetless values are read in the deployment's timezone, the calendar
 *   family's rule. A date that does not exist (February 30th) is refused
 *   rather than rolled, and a wall clock a daylight-saving jump skips is
 *   refused the same way the calendar's write path refuses it — a moment
 *   that does not exist is not an alarm target. A past `at` for `once` is
 *   refused too: the caller almost certainly mis-derived the time, and
 *   firing "immediately" would hide that. For `interval` a past `at` is
 *   the anchor, which is legitimate — phase-locked catch-up is the
 *   schedule's own semantics.
 * - **The message body and conversation** are the message family's rules,
 *   reused verbatim (normalize-then-check, `default` when unnamed), because
 *   a fired alarm *is* a message and must not diverge from what a message
 *   may be.
 */
final class AlarmTool
{
    public function __construct(
        private readonly AlarmStore $store,
        private readonly ClockInterface $clock,
        private readonly TimeZoneRule $timeZone,
    ) {
    }

    /**
     * Set an alarm: schedule a message to be delivered later, repeatedly if
     * you choose. Setting an active alarm's name again replaces it — set
     * means "make it so", not "add another".
     *
     * @return array<string, mixed> the stored alarm, with `updated` naming
     *                              replace-vs-create and
     *                              `message_truncated` when the body was cut
     */
    public function alarmSet(
        string $name,
        string $message,
        ?string $repeat = null,
        ?string $at = null,
        ?int $every_seconds = null,
        ?string $time_of_day = null,
        ?string $conversation = null,
    ): array {
        $recurrence = Recurrence::fromParameter($repeat);
        $alarmName = AlarmName::from($name);

        $normalized = MessageBody::normalize($message);

        try {
            $conversationName = ConversationName::from($conversation);
        } catch (ConversationNameException $exception) {
            throw new InvalidArgumentException($exception->getMessage(), previous: $exception);
        }

        $now = $this->clock->now();

        $definition = match ($recurrence) {
            Recurrence::Once => $this->once($at, $every_seconds, $time_of_day, $now),
            Recurrence::Interval => $this->interval($at, $every_seconds, $time_of_day),
            Recurrence::Daily => $this->daily($at, $every_seconds, $time_of_day),
        };

        $row = $this->store->set($alarmName, $normalized['body'], $conversationName, $definition, $now);
        $row['message_truncated'] = $normalized['truncated'];

        return $row;
    }

    /**
     * List the alarms: active ones in firing order, then the finished
     * ones, with status and fire counts.
     *
     * @return array{count: int, active: int, alarms: list<array<string, mixed>>}
     */
    public function alarmList(): array
    {
        return $this->store->listing();
    }

    /**
     * Cancel an alarm by name. It stops firing and is remembered as
     * cancelled; its name can be reused by a later set.
     *
     * @return array<string, mixed> the cancelled row, with its fire count
     */
    public function alarmCancel(string $name): array
    {
        return $this->store->cancel(AlarmName::from($name), $this->clock->now());
    }

    private function once(?string $at, ?int $every_seconds, ?string $time_of_day, DateTimeImmutable $now): AlarmDefinition
    {
        $this->refuseUnwanted('every_seconds', $every_seconds, 'once', "'at'");
        $this->refuseUnwanted('time_of_day', $time_of_day, 'once', "'at'");

        if ($this->isBlank($at)) {
            throw new InvalidArgumentException("repeat 'once' needs 'at' — the moment it fires, e.g. \"2026-03-02T08:00\".");
        }

        $instant = $this->parseAt((string) $at);

        if ($instant <= $now) {
            throw new InvalidArgumentException(\sprintf("repeat 'once' needs a future 'at' — '%s' is already past (it is now %s).", $at, $this->timeZone->render($now)));
        }

        return AlarmDefinition::once($instant);
    }

    private function interval(?string $at, ?int $every_seconds, ?string $time_of_day): AlarmDefinition
    {
        $this->refuseUnwanted('time_of_day', $time_of_day, 'interval', "'every_seconds' (and optionally 'at' as the anchor)");

        if (null === $every_seconds) {
            throw new InvalidArgumentException("repeat 'interval' needs 'every_seconds' — seconds between fires, e.g. 28800 for every 8 hours.");
        }

        return AlarmDefinition::interval(
            $every_seconds,
            $this->isBlank($at) ? null : $this->parseAt((string) $at),
        );
    }

    private function daily(?string $at, ?int $every_seconds, ?string $time_of_day): AlarmDefinition
    {
        $this->refuseUnwanted('at', $at, 'daily', "'time_of_day'");
        $this->refuseUnwanted('every_seconds', $every_seconds, 'daily', "'time_of_day'");

        if ($this->isBlank($time_of_day)) {
            throw new InvalidArgumentException("repeat 'daily' needs 'time_of_day' — the wall clock it fires at each day, e.g. \"08:00\".");
        }

        return AlarmDefinition::daily($time_of_day);
    }

    /**
     * A parameter that does not belong to the chosen repeat shape is
     * refused, never ignored.
     */
    private function refuseUnwanted(string $parameter, int|string|null $value, string $repeat, string $instead): void
    {
        if (null === $value || $this->isBlank((string) $value)) {
            return;
        }

        throw new InvalidArgumentException(\sprintf("repeat '%s' takes %s, not '%s' — pass '%s' only with the repeat shape it belongs to.", $repeat, $instead, $parameter, $parameter));
    }

    /**
     * `at`, read strictly: ISO 8601 date-time, with or without an offset;
     * offsetless in the deployment's timezone. Dates that do not exist are
     * refused rather than rolled forward, and a local wall clock a DST jump
     * skips is refused the way the calendar's write path refuses it — the
     * round-trip check is the same one {@see \App\Calendar\Write\When} uses.
     */
    private function parseAt(string $raw): DateTimeImmutable
    {
        $trimmed = trim($raw);

        if (1 !== preg_match('/^(\d{4}-\d{2}-\d{2})[T ](\d{2}:\d{2})(:\d{2})?(Z|[+-]\d{2}:?\d{2})?$/', $trimmed, $parts)) {
            throw new InvalidArgumentException(\sprintf("'at' is an ISO 8601 date-time, e.g. \"2026-03-02T08:00\" or \"2026-03-02T08:00:00-05:00\" — got '%s'. Without an offset it is read in the deployment's timezone.", $trimmed));
        }

        $offset = $parts[4] ?? '';
        try {
            $instant = new DateTimeImmutable($trimmed, '' === $offset ? $this->timeZone->zone() : null);
        } catch (Exception $exception) {
            throw new InvalidArgumentException(\sprintf("'%s' could not be read as a date-time.", $trimmed), previous: $exception);
        }

        $errors = DateTimeImmutable::getLastErrors();
        if (false !== $errors && ($errors['error_count'] > 0 || $errors['warning_count'] > 0)) {
            throw new InvalidArgumentException(\sprintf("'at' must be a real date-time — '%s' does not exist (a date like February 30th is refused, not rolled to the next day).", $trimmed));
        }

        if ('' === $offset) {
            $wall = $parts[1].' '.$parts[2].($parts[3] ?? ':00');
            if ($instant->setTimezone($this->timeZone->zone())->format('Y-m-d H:i:s') !== $wall) {
                throw new InvalidArgumentException(\sprintf("'at' must be a real local time — '%s' does not exist in %s; that clock time is skipped by a daylight-saving change. Pick a time on either side of it.", $trimmed, $this->timeZone->name()));
            }
        }

        return $instant;
    }

    private function isBlank(?string $value): bool
    {
        return null === $value || '' === trim($value);
    }
}
