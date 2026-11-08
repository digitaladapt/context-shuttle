# context-shuttle polish — session notes

Date: 2026-11-07. Scope: polish message endpoints in context-shuttle,
run/resolve phpstan + phpunit, practical testing, commit as I go.
Companion work: resident already stopped (engine 8945, web 8883,
shuttle 8904 all killed); ports 8010/8020 free.

## User-reported issues to investigate
1. **Blinko MCP registration warning in resident**: registering tools
   from `blinko` MCP server warned "couldn't verify the tool is there"?
   Possibly because blinko differs from shuttle or has an API key.
   → Check resident's `toolbox:grant` verification path (Toolbox.php /
   McpClient), especially API-key'd servers.
2. **Resident lacks a CLI to list exact tool names** an MCP server
   offers (user got names from task-loom's UI). Need a
   `resident:toolbox:tools <server>` (or similar) command.
3. context-shuttle message endpoints polish (the "Messages family" is
   the newest feature — send_message + get_messages tools, /messages
   REST, native SQLite store, commit 5a741f6).

## Environment
- PHP 8.5.12, Symfony 8.1.11, composer at /root/.local/bin/composer
- phpstan 2.3.4 + phpunit 13.4.6 in context-shuttle vendor/bin
- php-cs-fixer already run by user (commit dfed697, working tree clean)
- phpstan.neon.dist + phpstan-baseline.neon exist

## Progress log
- [x] Stopped resident engine (force-killed after SIGTERM mid-gen),
      resident web (8883), context-shuttle (8904)
- [ ] phpstan baseline run
- [ ] phpunit baseline run

## Baseline results (after user's php-cs-fixer run)
- phpstan: 4 errors, ALL in the newest code (messages family):
  1. MessagesRestController::$actor never read — the design doc says REST
     POST defaults to `operator` by intent (distinct from MESSAGES_ACTOR),
     so the $actor injection was vestigial dead code → removed the
     constructor arg + services.yaml wiring (NOT "used it" — that would
     contradict docs/design/MESSAGES.md "the REST POST defaults to operator")
  2. MessagesToolTest: `#[Override]` missing leading backslash → resolved
     to nonexistent App\Tests\...\Override class
  3. Same line: missing #[\Override] on tearDown()
  4. `null !== $file` always true (storePath(): string) → removed dead check
- After fixes: phpstan 0 errors; phpunit 802 tests / 2487 assertions /
  57 skipped (all legit env-gated: CalDavLive x5, taskwarrior binary,
  memory-draft live URL, entrypoint env — none need fixing)
- CorsTest logs a scary CRITICAL "cross-site not backed" — that is the
  test_invalid_cors_resource_policy_fails_loudly test asserting the
  loud failure; by design, not a bug.

## Practical testing (live server, both surfaces)

Server: `php -S 127.0.0.1:8010 -t public/`; MCP via `mcp-smoke.php`
(SDK client: connect, list tools, call a tool).

- [x] MCP handshake + listTools: 27 tools; memory_* absent by design
      (MEMORY_DRAFT_URL unset)
- [x] REST POST/GET: sender claims honored, REST defaults `operator`,
      MCP defaults `resident` (MESSAGES_ACTOR); ids 14–17 stored,
      custom conversation `other-conv` works
- [x] Cross-surface cursor interop: REST `?since=15` sees MCP-sent id 16
- [x] Adversarial REST: invalid conversation 422, non-JSON 422, number
      body 422 ("'body' must be a string"), blank body 422, `since=-5`
      treated as 0, `limit=99999` clamped to ceiling, long UTF-8 body
      truncates on a character boundary (4000 bytes, `truncated: true`,
      lead é intact), control chars stripped while newlines survive,
      sender is a claim (64-byte cap, no validation — documented hole)
- [x] Concurrency: 10 parallel REST posts → ids 21–30 unique and
      monotonic; interleaved REST+MCP sends + a big-page read mid-write
      → ids 31–33 clean, no corruption (WAL doing its job)
- [x] Code review of the family: MessageStore (WAL, idempotent schema,
      append-only), Sender, MessagesTool, controller — no findings left
- [x] Added the uncovered edge cases as integration tests (commit
      313d30f): non-string body, REST-side truncation boundary,
      control-char scrub, since/limit clamping — plus a lesson: PHP does
      not interpret \u escapes in double-quoted strings, so the first
      scrub test asserted literal backslash text; real bytes with \x07

## Outcome

- phpstan 0 errors, phpunit 806 tests / 2498 assertions / 57 skipped
  (env-gated live tests), php-cs-fixer clean
- Both companion resident issues also resolved (see resident
  PROGRESS.md, commit 4b7ee15): the blinko warning was the MCP client
  speaking only the context-shuttle JSON dialect (no SSE reading, no
  optional session, no notifications/initialized) — fixed and covered
  with a live SSE test double; `resident:mcp:tools <server>` now lists
  a server's tool names.
- Nothing left open in the messages family.
