# Checking for `mcp/sdk` updates

**Short version:** run `composer outdated mcp/sdk` monthly. The dependency is
pinned exactly, so nothing changes until someone decides it should.

## Why the pin is exact

`composer.json` pins `mcp/sdk` to `0.10.0` — no `^`, no `~`. That is deliberate
and should stay until 1.0.0 ships. (Last bumped from 0.8.1 on 2026-12-19 to
clear the `PKSA-s52d-n7sx-trsg` advisory; see "Second bump" in
`MCP_SDK_MIGRATION.md`.)

The SDK is pre-1.0, and pre-1.0 SemVer lets any digit carry a breaking change.
The project does document every one of them with a `[BC Break]` marker in its
CHANGELOG, but that only helps if the bump is a decision rather than a side
effect. An exact pin means upgrading is a reviewed commit; a caret range means
the next `composer update` picks for us.

## The monthly check

```bash
composer outdated mcp/sdk     # is there a newer release?
composer show mcp/sdk         # what are we actually resolved to?
```

Then read, in [the SDK repo](https://github.com/modelcontextprotocol/php-sdk):

1. **`CHANGELOG.md`** — scan for `[BC Break]`. The APIs we use are listed below.
2. **`ROADMAP.md`** — **has 1.0.0 shipped?** That is the trigger to relax the
   pin to `^1.0`, because it is the point at which Symfony's BC promise starts
   applying.
3. **`README.md`** — the conformance table; watch the server score for
   `2026-07-28`.
4. **`docs/design/MCP_SDK_MIGRATION.md`** → "Landmines". All four are
   *defaults*, which means any of them can change under us in a minor release.

## APIs we depend on

Grep the SDK for these before bumping — if one moved, the migration doc's
"API mapping" table is where to work out the replacement.

| Area | Symbols |
|---|---|
| Server assembly | `Mcp\Server\Server::builder()`, `setServerInfo`, `setInstructions`, `setContainer`, `setLogger`, `setEventDispatcher`, `setReferenceHandler`, `setSession`, `addTool`, `addResource`, `build`, `run` |
| Transport | `Mcp\Server\Transport\StreamableHttpTransport` (constructor, `middleware:` argument), `Mcp\Server\Transport\Http\Middleware\PassthroughMiddleware` |
| Sessions | `Mcp\Server\Session\Psr16SessionStore`, `Mcp\Server\Session\SessionManager`, `Mcp\Server\Session\SessionInterface` |
| Handlers | `Mcp\Server\Capability\Registry\ReferenceHandler`, `ReferenceHandlerInterface`, `ElementReference`, `Mcp\Server\Capability\RegistryInterface` |
| Events | `Mcp\Server\Event\RequestEvent`, `Mcp\Server\Event\ResponseEvent`, `Mcp\Server\Event\ErrorEvent` |
| Schema | `Mcp\Schema\Tool`, `Mcp\Schema\ToolAnnotations`, `Mcp\Schema\Request\CallToolRequest`, `Mcp\Schema\Result\CallToolResult` |
| Exceptions | `Mcp\Server\Exception\ToolCallException` (and the other `Mcp\Server\Exception\*` classes it extends) |
| Streaming | `Mcp\Server\RequestContext` (and its injection over any handler that type-hints it), `Mcp\Server\ClientGateway` (`notify`, `progress`), `Mcp\Server\Suspension\NotificationSuspension` (what a yielding handler fiber receives), `Mcp\Schema\Notification\ProgressNotification`, `Mcp\Schema\Notification\ResourceUpdatedNotification` |
| Resources | `Mcp\Schema\ResourceDefinition`, `Mcp\Schema\Content\TextResourceContents`, `Mcp\Schema\Result\ReadResourceResult` |

### One private key we rely on

`ToolRestController` mints a handshake-era session for REST and must record
`_mcp.principal` (set to `null`, the fingerprint of "no principal") because
0.10 binds a session to whoever opened it and refuses one that does not record
a principal. If a bump renames that key or changes the fingerprint, REST calls
fail with `404 Session not found or has expired.` while MCP keeps working —
the REST integration tests catch it.

### Two streaming behaviours to re-check on any bump

These are not APIs but behaviours, and each is load-bearing for the streaming
example. Neither is a documented contract, so both can move in a minor release:

1. **A tool that suspends on a notification gets an SSE response.**
   `StreamableHttpTransport::handlePostRequest` branches on whether a fiber is
   suspended. If that branch changes, `count` stops streaming.
2. **`notifications/resources/updated` carries only a `uri`.** The example is
   built around this — the payload is fetched from `count://stream` rather than
   carried on the notification. If a future revision adds a payload member and
   the SDK starts populating it, that is an opportunity, not a break, but the
   design note in `docs/examples/streaming-count-tool.md` §7 would want
   revisiting.

One further trap, not a versioning risk: the SDK keeps its outgoing notification
queue on the session (`_mcp.outgoing_queue`), so a tool must not `save()` the
session while it holds a reference to it — the write resurrects notifications
the transport has already flushed. See `CountStream` for the full account and
the pool-based alternative.

## After an intentional bump

1. `php bin/phpunit` — the integration suite is the real safety net here.
2. `vendor/bin/phpstan analyse` and `vendor/bin/php-cs-fixer fix --dry-run --diff`.
3. `bin/console lint:container` — catches a service-wiring change early.
4. Re-check the four landmines, since each is a default rather than a contract.
5. Update the pinned version here, in `docs/design/MCP_SDK_MIGRATION.md`, and in
   `CHANGELOG.md`.
