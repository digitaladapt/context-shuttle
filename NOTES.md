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
