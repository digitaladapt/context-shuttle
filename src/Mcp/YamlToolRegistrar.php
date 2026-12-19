<?php

declare(strict_types=1);

namespace App\Mcp;

use App\ToolRegistry\ToolDefinition;
use App\ToolRegistry\ToolRegistry;
use Mcp\Schema\Tool;
use Mcp\Schema\ToolAnnotations;
use Mcp\Server\Builder;
use Mcp\Server\Capability\RegistryInterface;
use Psr\Log\LoggerInterface;

/**
 * Registers every YAML-defined tool with the official MCP SDK.
 *
 * The YAML file stays the single source of truth: its `parameters` block
 * becomes the tool's JSON Schema verbatim (so the wire contract cannot drift
 * from the file that documents it), and its `handler` string becomes the
 * callable the SDK resolves through the PSR-11 container at call time.
 *
 * Two entry points, because two callers need a different one:
 *
 *  - {@see declareOn()} — up front on the Server builder. This is the shape the
 *    `POST /mcp` endpoint uses.
 *  - {@see registerInto()} — onto an already-built registry, for a caller that
 *    did not configure that server itself.
 */
final class YamlToolRegistrar
{
    public function __construct(
        private readonly ToolRegistry $toolRegistry,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Declare every YAML tool on a server builder.
     *
     * `addTool()` takes an explicit `inputSchema`, so what goes on the wire is
     * exactly the validated YAML rather than a schema derived from PHP types.
     * The handler array is resolved through the container by the SDK, which is
     * what lets tool services receive their constructor dependencies.
     */
    public function declareOn(Builder $builder): void
    {
        foreach ($this->toolRegistry->all() as $definition) {
            $builder->addTool(
                handler: $this->handlerFor($definition),
                name: $definition->name,
                description: $definition->description,
                annotations: $this->annotationsFor($definition),
                inputSchema: $definition->inputSchema(),
            );

            $this->logger->info('Registered MCP tool from YAML.', [
                'tool' => $definition->name,
                'handler' => $definition->handler,
                'parameter_count' => \count($definition->parameters),
            ]);
        }
    }

    /**
     * Register every YAML tool onto an existing registry.
     */
    public function registerInto(RegistryInterface $registry): void
    {
        foreach ($this->toolRegistry->all() as $definition) {
            $registry->registerTool(
                $this->toolFor($definition),
                $this->handlerFor($definition),
            );
        }
    }

    /**
     * `ToolDefinition::$handler` is `FQCN::method`, or a bare invokable FQCN.
     *
     * Both collapse to the `[class, method]` form. That form matters: the SDK's
     * ReferenceHandler treats a *string* handler as a global function name, and
     * only the array form goes through the container.
     *
     * Typed as `array{string, string}` rather than `array{class-string, string}`
     * because the SDK accepts `callable|array|string`, so either shape is
     * accepted — and a class-string annotation here would only have to be
     * restated for the fixer.
     *
     * @return array{string, string}
     */
    private function handlerFor(ToolDefinition $definition): array
    {
        if (str_contains($definition->handler, '::')) {
            [$class, $method] = explode('::', $definition->handler, 2);

            return [$class, $method];
        }

        return [$definition->handler, '__invoke'];
    }

    /**
     * A tool as the SDK models it: a name, a JSON Schema, and hints.
     */
    private function toolFor(ToolDefinition $definition): Tool
    {
        return new Tool(
            name: $definition->name,
            title: null,
            inputSchema: $definition->inputSchema(),
            description: $definition->description,
            annotations: $this->annotationsFor($definition),
        );
    }

    /**
     * Read-only tools are marked as such so a client UI — and a model deciding
     * whether to ask for confirmation — can tell "list events" from
     * "send alert" without parsing prose.
     *
     * Derived from the tool name rather than its YAML so that a new tool
     * definition cannot forget to declare its write behaviour: an unlisted tool
     * gets no hints at all, which reads as "unknown", never as "safe".
     */
    private function annotationsFor(ToolDefinition $definition): ?ToolAnnotations
    {
        return match ($definition->name) {
            'echo' => new ToolAnnotations(
                title: 'Echo',
                readOnlyHint: true,
                destructiveHint: false,
                idempotentHint: true,
                openWorldHint: false,
            ),
            'get_weather' => new ToolAnnotations(
                title: 'Get weather',
                readOnlyHint: true,
                destructiveHint: false,
                idempotentHint: true,
                openWorldHint: true,
            ),
            'get_transactions' => new ToolAnnotations(
                title: 'Get transactions',
                readOnlyHint: true,
                destructiveHint: false,
                idempotentHint: true,
                openWorldHint: true,
            ),
            // The create tool. readOnly is false and idempotent is false, and
            // the second of those is the interesting one: the transaction it
            // writes is protected by the same-day duplicate check, but that
            // check is about the *ledger's* contents rather than about this
            // call, so calling twice with the same arguments is a refusal the
            // second time, not a no-op. destructive stays false — nothing a
            // create does is unrecoverable, and a receipt can be deleted in
            // penny-track — which is the distinction that keeps a confirmation
            // prompt from being raised on every email the model reads.
            'create_transaction' => new ToolAnnotations(
                title: 'Create transaction',
                readOnlyHint: false,
                destructiveHint: false,
                idempotentHint: false,
                openWorldHint: true,
            ),
            'get_health_logs' => new ToolAnnotations(
                title: 'Get health logs',
                readOnlyHint: true,
                destructiveHint: false,
                idempotentHint: true,
                openWorldHint: true,
            ),
            // The calendar reads. Four tools, all going to the configured
            // calendar source (CalDAV or a read-only ICS feed) and changing
            // nothing there.
            'calendar_list_events' => new ToolAnnotations(
                title: 'List calendar events',
                readOnlyHint: true,
                destructiveHint: false,
                idempotentHint: true,
                openWorldHint: true,
            ),
            'calendar_get_event' => new ToolAnnotations(
                title: 'Get calendar event',
                readOnlyHint: true,
                destructiveHint: false,
                idempotentHint: true,
                openWorldHint: true,
            ),
            'calendar_list_tasks' => new ToolAnnotations(
                title: 'List calendar tasks',
                readOnlyHint: true,
                destructiveHint: false,
                idempotentHint: true,
                openWorldHint: true,
            ),
            'calendar_get_task' => new ToolAnnotations(
                title: 'Get calendar task',
                readOnlyHint: true,
                destructiveHint: false,
                idempotentHint: true,
                openWorldHint: true,
            ),
            // Creating an event is additive: no undo is needed for a mistake
            // because calendar_delete_event removes it, so destructive stays
            // false. Not idempotent — every call writes another event, there is
            // no duplicate check.
            'calendar_create_event' => new ToolAnnotations(
                title: 'Create calendar event',
                readOnlyHint: false,
                destructiveHint: false,
                idempotentHint: false,
                openWorldHint: true,
            ),
            // Only the supplied fields change, so applying the same values again
            // leaves the event as it was. Clearing a description or location is
            // the one overwrite, and the text can be written back; the tool's
            // optimistic check refuses rather than clobbering a concurrent edit,
            // which is what keeps this apart from delete.
            'calendar_update_event' => new ToolAnnotations(
                title: 'Update calendar event',
                readOnlyHint: false,
                destructiveHint: false,
                idempotentHint: true,
                openWorldHint: true,
            ),
            // The one calendar verb with no undo: one occurrence or a whole
            // series, depending on the id. This is the hint that makes a client
            // ask before running it. Not idempotent — the second delete has an
            // id that no longer exists.
            'calendar_delete_event' => new ToolAnnotations(
                title: 'Delete calendar event',
                readOnlyHint: false,
                destructiveHint: true,
                idempotentHint: false,
                openWorldHint: true,
            ),
            // Memory reads. openWorldHint is true because the answers come
            // from a store this deployment talks to, not from the prompt.
            'memory_recall' => new ToolAnnotations(
                title: 'Recall memory',
                readOnlyHint: true,
                destructiveHint: false,
                idempotentHint: true,
                openWorldHint: true,
            ),
            'memory_keys' => new ToolAnnotations(
                title: 'List memory keys',
                readOnlyHint: true,
                destructiveHint: false,
                idempotentHint: true,
                openWorldHint: true,
            ),
            'memory_stats' => new ToolAnnotations(
                title: 'Memory stats',
                readOnlyHint: true,
                destructiveHint: false,
                idempotentHint: true,
                openWorldHint: true,
            ),
            // Writing is not idempotent: appending the same sentences twice
            // is two batches, and `replace` retires what was there. Not
            // destructive either — nothing a write does is unrecoverable —
            // which is exactly the distinction that keeps a confirmation
            // prompt from being raised on every memory write.
            'memory_remember' => new ToolAnnotations(
                title: 'Remember',
                readOnlyHint: false,
                destructiveHint: false,
                idempotentHint: false,
                openWorldHint: true,
            ),
            // Revise is the genuinely mixed one: `demote` is reversible and
            // reachable by default, but `purge` destroys. The hint is per tool,
            // not per argument, so it has to describe the worst thing the tool
            // can do — marking it non-destructive would hide a destroy behind a
            // verb whose default does nothing of the kind. Not idempotent
            // either: demoting an already-cold sentence is a no-op, but the
            // report differs, and revision moves on a change.
            'memory_revise' => new ToolAnnotations(
                title: 'Revise sentences',
                readOnlyHint: false,
                destructiveHint: true,
                idempotentHint: false,
                openWorldHint: true,
            ),
            // The memory verb that destroys a whole key, and the hint a client
            // uses to ask before running it. `memory_revise` can destroy too,
            // but only one sentence and only when asked; this is the one that
            // cannot be undone at all.
            'memory_forget' => new ToolAnnotations(
                title: 'Forget a key',
                readOnlyHint: false,
                destructiveHint: true,
                idempotentHint: false,
                openWorldHint: true,
            ),
            // send_alert talks to the outside world and is not idempotent: the
            // one tool whose hints should make a confirmation prompt look right.
            'send_alert' => new ToolAnnotations(
                title: 'Send alert',
                readOnlyHint: false,
                destructiveHint: false,
                idempotentHint: false,
                openWorldHint: true,
            ),
            // The email reads. They talk to the IMAP server over the network
            // (openWorld), and none of them writes anything back — read_email
            // deliberately fetches with BODY.PEEK so it leaves the seen flag
            // alone, which is the whole reason mark_email_read exists.
            'list_email_folders' => new ToolAnnotations(
                title: 'List mail folders',
                readOnlyHint: true,
                destructiveHint: false,
                idempotentHint: true,
                openWorldHint: true,
            ),
            'list_emails' => new ToolAnnotations(
                title: 'List emails',
                readOnlyHint: true,
                destructiveHint: false,
                idempotentHint: true,
                openWorldHint: true,
            ),
            'read_email' => new ToolAnnotations(
                title: 'Read email',
                readOnlyHint: true,
                destructiveHint: false,
                idempotentHint: true,
                openWorldHint: true,
            ),
            // The email writes. None is destructive: the one that removes a
            // message from a folder (move_email) moves it somewhere a human can
            // recover it, because this tool surface has no delete and no
            // expunge. Marking read is recoverable with mark_email_unread, and
            // tags are the agent's own keywords.
            'mark_email_read' => new ToolAnnotations(
                title: 'Mark email read',
                readOnlyHint: false,
                destructiveHint: false,
                idempotentHint: true,
                openWorldHint: true,
            ),
            'mark_email_unread' => new ToolAnnotations(
                title: 'Mark email unread',
                readOnlyHint: false,
                destructiveHint: false,
                idempotentHint: true,
                openWorldHint: true,
            ),
            'tag_email' => new ToolAnnotations(
                title: 'Tag email',
                readOnlyHint: false,
                destructiveHint: false,
                idempotentHint: true,
                openWorldHint: true,
            ),
            // Not idempotent: a uid belongs to one folder, so once the message
            // has moved the same call finds nothing to move — a refusal, not a
            // no-op, and the uid in the result is the new one.
            'move_email' => new ToolAnnotations(
                title: 'Move email',
                readOnlyHint: false,
                destructiveHint: false,
                idempotentHint: false,
                openWorldHint: true,
            ),
            // The taskwarrior reads. They go straight to the local task
            // database through the `task` binary and never sync, so they
            // change nothing. openWorld is true for the same reason it is true
            // for the memory reads: the answers come from a store this
            // deployment talks to, not from the prompt.
            'taskwarrior_list_tasks' => new ToolAnnotations(
                title: 'List tasks',
                readOnlyHint: true,
                destructiveHint: false,
                idempotentHint: true,
                openWorldHint: true,
            ),
            'taskwarrior_next_action' => new ToolAnnotations(
                title: 'Next task',
                readOnlyHint: true,
                destructiveHint: false,
                idempotentHint: true,
                openWorldHint: true,
            ),
            'taskwarrior_project_list' => new ToolAnnotations(
                title: 'List task projects',
                readOnlyHint: true,
                destructiveHint: false,
                idempotentHint: true,
                openWorldHint: true,
            ),
            // The name reads like a read, but this is not one: when a sync
            // server is configured the service actually runs `task sync`,
            // pushing local changes and pulling remote ones. Hints must
            // describe the worst case, so readOnly is false and idempotent is
            // false — each call runs another sync. It destroys nothing, and
            // with no sync configured it is merely a config read; the hint
            // cannot know which deployment it is, so it speaks for the one
            // with a sync server attached.
            'taskwarrior_sync_status' => new ToolAnnotations(
                title: 'Taskwarrior sync status',
                readOnlyHint: false,
                destructiveHint: false,
                idempotentHint: false,
                openWorldHint: true,
            ),
            // Creating is additive but emphatically not idempotent: there is no
            // duplicate check, so calling twice with the same arguments is two
            // tasks, not a refusal or a no-op. Nothing a create does is
            // unrecoverable — a task can be completed or deleted — so
            // destructive stays false.
            'taskwarrior_create_task' => new ToolAnnotations(
                title: 'Create task',
                readOnlyHint: false,
                destructiveHint: false,
                idempotentHint: false,
                openWorldHint: true,
            ),
            // Only the supplied fields are changed, so calling with the same
            // arguments again leaves the same task; the fields can be edited
            // back, and `status: deleted` is taskwarrior's soft delete, still
            // in the database and recoverable — which is what keeps this apart
            // from taskwarrior_delete_task below.
            'taskwarrior_update_task' => new ToolAnnotations(
                title: 'Update task',
                readOnlyHint: false,
                destructiveHint: false,
                idempotentHint: true,
                openWorldHint: true,
            ),
            // Completion is reversible (`taskwarrior_update_task` with
            // status=pending), so not destructive. Not idempotent: the task
            // must be pending, so a second call is refused rather than a no-op,
            // and the optional annotation would be recorded again.
            'taskwarrior_complete_task' => new ToolAnnotations(
                title: 'Complete task',
                readOnlyHint: false,
                destructiveHint: false,
                idempotentHint: false,
                openWorldHint: true,
            ),
            // The genuinely destructive verb: the task is removed from the
            // local database and synced out, with no undo except restoring
            // from a sync-server backup. This is the hint a client uses to ask
            // before running it, and the reason `update_task status=deleted`
            // exists for callers who only want the task out of the way. Not
            // idempotent: the second delete has no task left to find.
            'taskwarrior_delete_task' => new ToolAnnotations(
                title: 'Delete task',
                readOnlyHint: false,
                destructiveHint: true,
                idempotentHint: false,
                openWorldHint: true,
            ),
            // The messages family. Reading the conversation is a read against
            // the gateway's own SQLite store; sending is the deliberate act of
            // being heard by other participants, so it is openWorld and not
            // idempotent — each call stores another message. Nothing in the
            // family destroys anything.
            'get_messages' => new ToolAnnotations(
                title: 'Get messages',
                readOnlyHint: true,
                destructiveHint: false,
                idempotentHint: true,
                openWorldHint: true,
            ),
            'send_message' => new ToolAnnotations(
                title: 'Send message',
                readOnlyHint: false,
                destructiveHint: false,
                idempotentHint: false,
                openWorldHint: true,
            ),
            // The streaming fixture. It is not a read: a call resets and writes
            // this session's count://stream state, which is what the client
            // reads back, and emits progress/updated notices while it runs.
            // Nothing durable is touched and there is no outside world, and the
            // final state for the same arguments is the same, so the other
            // three hints match echo's.
            'count' => new ToolAnnotations(
                title: 'Count',
                readOnlyHint: false,
                destructiveHint: false,
                idempotentHint: true,
                openWorldHint: false,
            ),
            default => null,
        };
    }
}
