<?php

declare(strict_types=1);

namespace App\Alarms;

use InvalidArgumentException;

/**
 * The three ways an alarm can recur.
 *
 * The vocabulary is deliberately closed: `once` (fires at a moment, then
 * done), `interval` (fires every N seconds on a phase anchored somewhere),
 * and `daily` (fires at a wall-clock time every day). Cron expressions are
 * the obvious fourth and are refused by omission — an alarm here is an
 * obligation a resident sets about itself in conversation, and the moment
 * the schedule language needs a parser, the caller needs to reason about
 * schedules instead of just stating them.
 */
enum Recurrence: string
{
    case Once = 'once';
    case Interval = 'interval';
    case Daily = 'daily';

    /**
     * The `repeat` parameter: omitted or blank means `once`, anything else
     * must name a shape, and an unknown shape is refused with the three
     * that exist.
     */
    public static function fromParameter(?string $raw): self
    {
        $trimmed = strtolower(trim((string) $raw));

        return match ($trimmed) {
            '', 'once' => self::Once,
            'interval' => self::Interval,
            'daily' => self::Daily,
            default => throw new InvalidArgumentException(\sprintf("repeat is 'once', 'interval' or 'daily' — got '%s'. 'once' fires at 'at' then done; 'interval' fires every 'every_seconds'; 'daily' fires at 'time_of_day' each day.", $trimmed)),
        };
    }
}
