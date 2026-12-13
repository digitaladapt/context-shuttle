<?php

declare(strict_types=1);

namespace App\Alarms;

use App\Calendar\Domain\TimeZoneRule;
use App\Messages\ConversationName;
use App\Messages\MessageStore;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PDO;
use PDOException;
use RuntimeException;
use Throwable;

/**
 * The alarm store: one SQLite file, an alarm as a message with a schedule
 * attached.
 *
 * That sentence is the design. When an alarm comes due it does not ring a
 * bell of its own — it appends its message to its conversation in the
 * message store, from sender `alarm:<name>`, and everything downstream of
 * a message (delivery to a resident's context, re-reading after a
 * compaction, the visitor page) carries alarms for free. An alarm is how a
 * caller guarantees a *moment*; the message family is how anything reaches
 * anyone; this store is only the clock between them.
 *
 * Storage follows the message store's pattern exactly: no ORM, no
 * migrations, schema ensured idempotently on first use and never probed at
 * boot (a directory that cannot be written must not stop the gateway from
 * serving its other tools). Instants are stored as UTC ISO 8601 — one
 * format, one zone, lexicographically chronological — and rendered in the
 * deployment's timezone on the way out, the calendar family's rule.
 *
 * Rows are mutable where a message row never is, because a schedule is not
 * a log: firing advances `next_fire_at`, cancelling marks `status`, setting
 * the same name again replaces the row. What is *not* mutable is history —
 * `fires` counts, `last_fired_at` records, and nothing is ever deleted, so
 * the alarm table reads as the record of every obligation this deployment
 * ever had, kept or dropped.
 *
 * Concurrency: SQLite in WAL mode. The sweep ({@see tick()}) holds an
 * immediate write transaction across its whole pass, so two concurrent
 * ticks cannot both fire one alarm — the second finds the rows already
 * advanced. The one window that remains is a process dying mid-sweep:
 * message appends commit independently of the alarm transaction, so a
 * rollback re-fires next tick what was already posted. For an obligation
 * clock, a duplicate is the honest failure — the reverse order could lose
 * a fire, and a lost alarm is exactly the failure this family exists to
 * prevent.
 */
final class AlarmStore
{
    private ?PDO $pdo = null;

    public function __construct(
        private readonly string $projectDir,
        private readonly string $path,
        private readonly MessageStore $messages,
        private readonly TimeZoneRule $timeZone,
    ) {
    }

    /**
     * Create or replace the active alarm named `$name`.
     *
     * Set means *make it so*: an active alarm with this name is replaced —
     * same row, same fire count, new message, conversation and schedule —
     * rather than refused as a duplicate. A caller adjusting its own
     * obligation ("brief me at 9 instead of 8") should not have to
     * cancel-then-set, a dance whose failure mode is the silent gap where
     * no alarm exists. Cancelled and fired names are free again; only the
     * active one is replaced, and the partial unique index enforces that.
     *
     * @return array<string, mixed> the stored row as callers see it, with
     *                              `updated` naming replace-vs-create
     */
    public function set(AlarmName $name, string $message, ConversationName $conversation, AlarmDefinition $definition, DateTimeImmutable $now): array
    {
        $nowUtc = self::utc($now);
        $nextUtc = self::utc($definition->firstDue($now, $this->timeZone->zone()));
        $atUtc = null !== $definition->at ? self::utc($definition->at) : null;

        $pdo = $this->pdo();

        try {
            $pdo->exec('BEGIN IMMEDIATE');

            $find = $pdo->prepare("SELECT id FROM alarm WHERE name = :name AND status = 'active'");
            $find->execute(['name' => $name->value]);
            $existing = $find->fetchColumn();
            $updated = false !== $existing;

            if ($updated) {
                $write = $pdo->prepare(
                    'UPDATE alarm
                     SET message = :message, conversation = :conversation, kind = :kind, at = :at,
                         every_seconds = :every_seconds, time_of_day = :time_of_day,
                         next_fire_at = :next_fire_at, updated_at = :updated_at
                     WHERE id = :id',
                );
                $write->execute([
                    'message' => $message,
                    'conversation' => $conversation->value,
                    'kind' => $definition->recurrence->value,
                    'at' => $atUtc,
                    'every_seconds' => $definition->everySeconds,
                    'time_of_day' => $definition->timeOfDay,
                    'next_fire_at' => $nextUtc,
                    'updated_at' => $nowUtc,
                    'id' => (int) $existing,
                ]);
                $id = (int) $existing;
            } else {
                $write = $pdo->prepare(
                    'INSERT INTO alarm
                         (name, message, conversation, kind, at, every_seconds, time_of_day,
                          next_fire_at, fires, last_fired_at, status, created_at, updated_at)
                     VALUES
                         (:name, :message, :conversation, :kind, :at, :every_seconds, :time_of_day,
                          :next_fire_at, 0, NULL, \'active\', :now, :now)',
                );
                $write->execute([
                    'name' => $name->value,
                    'message' => $message,
                    'conversation' => $conversation->value,
                    'kind' => $definition->recurrence->value,
                    'at' => $atUtc,
                    'every_seconds' => $definition->everySeconds,
                    'time_of_day' => $definition->timeOfDay,
                    'next_fire_at' => $nextUtc,
                    'now' => $nowUtc,
                ]);
                $id = (int) $pdo->lastInsertId();
            }

            $pdo->exec('COMMIT');
        } catch (Throwable $exception) {
            $this->rollBack($pdo);

            throw $exception;
        }

        $row = $this->row($id);
        $row['stored'] = true;
        $row['updated'] = $updated;

        return $row;
    }

    /**
     * Cancel the active alarm named `$name`. It stops firing and is
     * remembered as cancelled — `alarm_list` still shows it, and the name
     * is free for a later set.
     *
     * @return array<string, mixed> the cancelled row, with its fire count
     */
    public function cancel(AlarmName $name, DateTimeImmutable $now): array
    {
        $pdo = $this->pdo();
        $nowUtc = self::utc($now);

        try {
            $pdo->exec('BEGIN IMMEDIATE');

            $update = $pdo->prepare(
                "UPDATE alarm SET status = 'cancelled', updated_at = :updated_at
                 WHERE name = :name AND status = 'active'",
            );
            $update->execute(['updated_at' => $nowUtc, 'name' => $name->value]);

            if (0 === $update->rowCount()) {
                throw new InvalidArgumentException(\sprintf("No active alarm named '%s' — alarm_list shows what is active.", $name->value));
            }

            $row = $this->rowByName($name->value);

            $pdo->exec('COMMIT');
        } catch (Throwable $exception) {
            $this->rollBack($pdo);

            throw $exception;
        }

        $row['cancelled'] = true;

        return $row;
    }

    /**
     * Every alarm, active ones first in firing order, then the finished
     * ones newest-change-first. No paging: a deployment with more alarms
     * than one page holds has problems a cursor will not fix.
     *
     * @return array{count: int, active: int, alarms: list<array<string, mixed>>}
     */
    public function listing(): array
    {
        $statement = $this->pdo()->query(
            "SELECT * FROM alarm
             ORDER BY
                 CASE WHEN status = 'active' THEN 0 ELSE 1 END,
                 CASE WHEN status = 'active' THEN next_fire_at ELSE '' END,
                 updated_at DESC,
                 id DESC",
        );

        $alarms = [];
        $active = 0;

        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $alarms[] = $this->render($row);
            if ('active' === $row['status']) {
                ++$active;
            }
        }

        return ['count' => \count($alarms), 'active' => $active, 'alarms' => $alarms];
    }

    /**
     * Fire every due alarm: post its message to its conversation, advance
     * its schedule. The harness's verb — the beat engine calls this each
     * cycle over REST, exactly as it polls the outbox; there is no tool for
     * it, because a caller ticking its own clock is a caller deciding when
     * its obligations come due, which is the one thing an alarm exists to
     * decide for it.
     *
     * A missed interval is not backfilled: the alarm fires once, on the
     * next slot after now ({@see AlarmDefinition}). A once-alarm ends
     * `fired`; recurring ones stay `active` with a new `next_fire_at`.
     *
     * @return array{ticked_at: string, count: int, fired: list<array<string, mixed>>}
     */
    public function tick(DateTimeImmutable $now): array
    {
        $nowUtc = self::utc($now);
        $pdo = $this->pdo();

        $fired = [];

        try {
            $pdo->exec('BEGIN IMMEDIATE');

            $due = $pdo->prepare(
                "SELECT * FROM alarm
                 WHERE status = 'active' AND next_fire_at <= :now
                 ORDER BY next_fire_at ASC, id ASC",
            );
            $due->execute(['now' => $nowUtc]);

            foreach ($due->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $definition = self::definitionFromRow($row);
                $next = $definition->nextAfter(
                    new DateTimeImmutable($row['next_fire_at']),
                    $now,
                    $this->timeZone->zone(),
                );

                // Post first, advance second: a failure here leaves the
                // alarm due and retries next tick; the crash window between
                // the two can duplicate a message but never lose a fire.
                $message = $this->messages->append(
                    ConversationName::from($row['conversation']),
                    'alarm:'.$row['name'],
                    $row['message'],
                );

                $advance = $pdo->prepare(
                    'UPDATE alarm
                     SET next_fire_at = :next_fire_at, last_fired_at = :last_fired_at,
                         fires = fires + 1, status = :status, updated_at = :updated_at
                     WHERE id = :id AND next_fire_at = :due_at',
                );
                $advance->execute([
                    'next_fire_at' => null !== $next ? self::utc($next) : $row['next_fire_at'],
                    'last_fired_at' => $nowUtc,
                    'status' => null !== $next ? 'active' : 'fired',
                    'updated_at' => $nowUtc,
                    'id' => (int) $row['id'],
                    'due_at' => $row['next_fire_at'],
                ]);

                // The compare-and-swap on next_fire_at cannot miss under the
                // immediate transaction this sweep holds; it is belt and
                // braces against a future caller that ticks outside it.
                if (1 !== $advance->rowCount()) {
                    continue;
                }

                $fired[] = [
                    'name' => $row['name'],
                    'message' => $row['message'],
                    'conversation' => $row['conversation'],
                    'message_id' => $message['id'],
                    'fired_at' => $this->timeZone->render($now),
                    'next_fire_at' => null !== $next ? $this->timeZone->render($next) : null,
                ];
            }

            $pdo->exec('COMMIT');
        } catch (Throwable $exception) {
            $this->rollBack($pdo);

            throw $exception;
        }

        return [
            'ticked_at' => $this->timeZone->render($now),
            'count' => \count($fired),
            'fired' => $fired,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function row(int $id): array
    {
        $statement = $this->pdo()->prepare('SELECT * FROM alarm WHERE id = :id');
        $statement->execute(['id' => $id]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        if (false === $row) {
            throw new RuntimeException("Alarm row {$id} disappeared inside its own transaction.");
        }

        return $this->render($row);
    }

    /**
     * @return array<string, mixed>
     */
    private function rowByName(string $name): array
    {
        $statement = $this->pdo()->prepare('SELECT * FROM alarm WHERE name = :name ORDER BY id DESC LIMIT 1');
        $statement->execute(['name' => $name]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        if (false === $row) {
            throw new RuntimeException("Alarm named '{$name}' disappeared inside its own transaction.");
        }

        return $this->render($row);
    }

    /**
     * A stored row as callers see it: every instant rendered in the
     * deployment's timezone, `next_fire_at` only while the alarm can still
     * fire, and the schedule's own parameters included so `alarm_list` is
     * enough to reconstruct any alarm's intent.
     *
     * @param array<string, string|null> $row
     *
     * @return array<string, mixed>
     */
    private function render(array $row): array
    {
        $out = [
            'id' => (int) $row['id'],
            'name' => $row['name'],
            'message' => $row['message'],
            'conversation' => $row['conversation'],
            'repeat' => $row['kind'],
            'status' => $row['status'],
            'fires' => (int) $row['fires'],
        ];

        if (null !== $row['at']) {
            $out['at'] = $this->timeZone->render(new DateTimeImmutable($row['at']));
        }
        if (null !== $row['every_seconds']) {
            $out['every_seconds'] = (int) $row['every_seconds'];
        }
        if (null !== $row['time_of_day']) {
            $out['time_of_day'] = $row['time_of_day'];
        }

        $out['next_fire_at'] = 'active' === $row['status'] && null !== $row['next_fire_at']
            ? $this->timeZone->render(new DateTimeImmutable($row['next_fire_at']))
            : null;
        $out['last_fired_at'] = null !== $row['last_fired_at']
            ? $this->timeZone->render(new DateTimeImmutable($row['last_fired_at']))
            : null;
        $out['created_at'] = $this->timeZone->render(new DateTimeImmutable($row['created_at']));
        $out['updated_at'] = $this->timeZone->render(new DateTimeImmutable($row['updated_at']));

        return $out;
    }

    /**
     * Rebuild a definition from its stored columns. The columns were
     * validated by the constructors at set time; they validate again here
     * for free, which is the cheapest guard against a hand-edited row.
     *
     * @param array<string, string|null> $row
     */
    private static function definitionFromRow(array $row): AlarmDefinition
    {
        return match ($row['kind']) {
            'once' => AlarmDefinition::once(new DateTimeImmutable((string) $row['at'])),
            'interval' => AlarmDefinition::interval(
                (int) $row['every_seconds'],
                new DateTimeImmutable((string) $row['at']),
            ),
            'daily' => AlarmDefinition::daily((string) $row['time_of_day']),
            default => throw new RuntimeException(\sprintf("Alarm row %s has an unknown kind '%s'.", (string) $row['id'], (string) $row['kind'])),
        };
    }

    private static function utc(DateTimeImmutable $instant): string
    {
        return $instant->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:sP');
    }

    private function rollBack(PDO $pdo): void
    {
        if ($pdo->inTransaction()) {
            $pdo->exec('ROLLBACK');
        }
    }

    /**
     * The connection, and the schema it depends on, created on first use —
     * the message store's pattern, including its non-negotiables: WAL,
     * a busy timeout, idempotent DDL, and a failure that surfaces as the
     * exception it is rather than a silent no-op.
     */
    private function pdo(): PDO
    {
        if (null !== $this->pdo) {
            return $this->pdo;
        }

        $path = $this->resolvePath();
        $directory = \dirname($path);
        if (!is_dir($directory) && !@mkdir($directory, 0777, true) && !is_dir($directory)) {
            throw new RuntimeException("The alarm store directory '{$directory}' does not exist and cannot be created.");
        }

        try {
            $pdo = new PDO('sqlite:'.$path, null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);
            $pdo->exec('PRAGMA journal_mode = WAL');
            $pdo->exec('PRAGMA busy_timeout = 5000');
            $pdo->exec(
                'CREATE TABLE IF NOT EXISTS alarm (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    name TEXT NOT NULL,
                    message TEXT NOT NULL,
                    conversation TEXT NOT NULL,
                    kind TEXT NOT NULL,
                    at TEXT,
                    every_seconds INTEGER,
                    time_of_day TEXT,
                    next_fire_at TEXT NOT NULL,
                    last_fired_at TEXT,
                    fires INTEGER NOT NULL DEFAULT 0,
                    status TEXT NOT NULL,
                    created_at TEXT NOT NULL,
                    updated_at TEXT NOT NULL
                )',
            );
            // Unique among *active* alarms: a cancelled or fired name is
            // free again, so a caller can re-set a dropped obligation
            // without first deleting its history.
            $pdo->exec(
                "CREATE UNIQUE INDEX IF NOT EXISTS idx_alarm_active_name ON alarm (name) WHERE status = 'active'",
            );
            $pdo->exec(
                'CREATE INDEX IF NOT EXISTS idx_alarm_due ON alarm (status, next_fire_at)',
            );
        } catch (PDOException $exception) {
            throw new RuntimeException("The alarm store at '{$path}' could not be opened or initialized: ".$exception->getMessage(), previous: $exception);
        }

        return $this->pdo = $pdo;
    }

    /**
     * The file this store lives in: ALARMS_DB when named, else the
     * gateway's own var/alarms.sqlite, beside the message store.
     */
    private function resolvePath(): string
    {
        $configured = trim($this->path);

        return '' !== $configured ? $configured : $this->projectDir.'/var/alarms.sqlite';
    }
}
