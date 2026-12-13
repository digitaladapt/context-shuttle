<?php

declare(strict_types=1);

namespace App\Alarms;

use InvalidArgumentException;

/**
 * The one place an alarm name is decided.
 *
 * A name is the alarm's handle — what `alarm_cancel` cancels, what
 * `alarm_list` lists, and the address it fires from (`alarm:<name>` in the
 * message store) — so it must be typeable twice the same way: lowercase
 * letters, digits, dot, underscore and hyphen, starting with a letter or
 * digit, at most 48 characters. The grammar is the conversation-name
 * grammar (a name here addresses a log there); the cap is shorter, because
 * `alarm:` plus the name must fit inside the message family's 64-byte
 * sender address — a name that fires truncated would cancel cleanly and
 * still arrive misnamed.
 *
 * Unlike a conversation name there is no default: an alarm with no name
 * cannot be cancelled or listed, so the name is required, and a blank one
 * is refused rather than defaulted.
 */
final readonly class AlarmName
{
    private const string PATTERN = '/^[a-z0-9][a-z0-9._-]{0,47}$/';

    private function __construct(
        public string $value,
    ) {
    }

    /**
     * Validate a caller-supplied name. Blank is an error, not a default —
     * the error states the pattern so the caller can fix the name rather
     * than guess.
     */
    public static function from(?string $raw): self
    {
        $trimmed = trim((string) $raw);

        if ('' === $trimmed) {
            throw new InvalidArgumentException('An alarm needs a name: lowercase letters, digits, dot, underscore or hyphen, starting with a letter or digit, up to 48 characters.');
        }

        if (1 !== preg_match(self::PATTERN, $trimmed)) {
            throw new InvalidArgumentException('An alarm name is lowercase letters, digits, dot, underscore or hyphen, starting with a letter or digit, up to 48 characters — got \''.$trimmed.'\'.');
        }

        return new self($trimmed);
    }
}
