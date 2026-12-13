# context-shuttle — API gateway (api-gateway profile, Guiding Light §0)

**A YAML-driven MCP + REST tool gateway.** Tools are defined as YAML files in
`config/tools/`; the server exposes each tool simultaneously as an
MCP tool (Model Context Protocol, streamable HTTP at `/mcp`) and as a REST
endpoint (`POST /tools/{name}`), with a generated OpenAPI 3.1 spec at
`/openapi.json`. Both entry points share one execution pipeline and one
structured invocation log.

Built with Symfony 8.1 / PHP 8.5 on the official `mcp/sdk` (pinned).

---

## Quick start

```bash
composer install
symfony server:start        # or: php -S 127.0.0.1:8000 -t public/
```

Verify:

```bash
curl http://127.0.0.1:8000/health   # {"status":"ok"}
curl http://127.0.0.1:8000/ready    # {"status":"ready","tools":1}
curl http://127.0.0.1:8000/tools    # tool inventory
```

## Defining a tool

Create `config/tools/<name>.yaml`:

```yaml
name: get_weather
description: Get current weather and a forecast for any location.
handler: App\Tool\Weather\WeatherTool::getWeather
parameters:
  location:
    type: string
    description: 'Location as "lat,lon" or a place name.'
    required: true
  forecast_days:
    type: integer
    description: Number of forecast days (1-7).
    required: false
    default: 3
    minimum: 1
    maximum: 7
```

Then implement the handler as a public method on a service:

```php
final class WeatherTool
{
    public function getWeather(string $location, ?int $forecast_days = null, ?string $units = null): array
    {
        // ...
    }
}
```

Register the service publicly (see `config/services.yaml`) and drop the YAML
file into `config/tools/`. That's it: the tool is now callable via MCP
(`tools/call get_weather`) and REST (`POST /tools/get_weather`), appears in
`GET /tools` and `/openapi.json`, and every invocation is logged.

### Tool YAML reference

| Key | Required | Notes |
|---|---|---|
| `name` | ✅ | lowercase snake_case, unique, ≤64 chars |
| `description` | ✅ | non-empty; shown to LLMs and in OpenAPI |
| `handler` | ✅ | `FQCN::method` or invokable `FQCN` |
| `parameters` | – | mapping of parameter definitions |
| `parameters.<name>.type` | ✅ | `string` / `integer` / `number` / `boolean` / `array` |
| `parameters.<name>.description` | – | |
| `parameters.<name>.required` | – | default `false` |
| `parameters.<name>.default` | – | applied when omitted |
| `parameters.<name>.enum` | – | list of allowed scalar values |
| `parameters.<name>.items` | – | for `array` types: `{type: ...}` |
| `parameters.<name>.format` / `pattern` / `minimum` / `maximum` | – | JSON Schema pass-through |

Invalid YAML fails **at boot** (container compile), never at request time.

## Calling tools

**MCP** (streamable HTTP, JSON response mode — POST JSON-RPC):

```bash
curl -X POST http://127.0.0.1:8000/mcp \
  -H 'Content-Type: application/json' \
  -H 'Accept: application/json, text/event-stream' \
  -d '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{
        "protocolVersion":"2025-03-26","capabilities":{},
        "clientInfo":{"name":"demo","version":"1.0"}}}'

curl -X POST http://127.0.0.1:8000/mcp \
  -H 'Content-Type: application/json' \
  -H 'Accept: application/json, text/event-stream' \
  -d '{"jsonrpc":"2.0","id":2,"method":"tools/call","params":{
        "name":"get_weather","arguments":{"location":"Berlin"}}}'
```

**REST**:

```bash
curl -X POST http://127.0.0.1:8000/tools/get_weather \
  -H 'Content-Type: application/json' \
  -d '{"location":"Berlin","forecast_days":2,"units":"imperial"}'
```

**MCP sessions are required.** A `tools/call` or `tools/list` sent without one is
refused with `400`, per the streamable-HTTP spec; clients must `initialize` first
and send `Mcp-Session-Id` on later requests (see
`docs/examples/streaming-count-tool.md` for a full handshake-then-call sequence,
and `docs/design/SPEC.md` for why). Sessions live in the `mcp_sessions` cache
pool, so the handshake spans requests — point that pool at a shared backend for
a multi-worker deployment.

REST is the surface that needs no session: `POST /tools/{name}` mints one for the
request and discards it, since a REST caller cannot resume one.

## Streaming tools

A tool can send notifications *while it runs*, and the MCP transport delivers
them as they happen: the call answers with `text/event-stream` and the frames
arrive one at a time, followed by the usual result. The `count` tool is the
working example — it counts to a number, one line a second, reporting progress
and (with `notify: true`) a `count://stream` resource update each second.

```bash
# Streams: notifications arrive during the call, result at the end.
curl -sN -X POST http://127.0.0.1:8000/mcp \
  -H 'Content-Type: application/json' \
  -H 'Accept: application/json, text/event-stream' \
  -H "Mcp-Session-Id: $SID" \
  -d '{"jsonrpc":"2.0","id":2,"method":"tools/call","params":{
        "name":"count","arguments":{"count":4,"notify":true},
        "_meta":{"progressToken":"tok-1"}}}'
```

**REST never streams.** A `POST /tools/{name}` caller gets one JSON body, so a
streaming tool returns everything at the end instead of narrating itself:

```bash
curl -s -X POST http://127.0.0.1:8000/tools/count \
  -H 'Content-Type: application/json' -d '{"count":4}'
# {"tool":"count","result":{"count":4,…,"streamed":false,"lines":[1,2,3,4]}}
```

That is a deliberate difference, carried on the request as
`_meta: {"app/streaming": false}` rather than special-cased per tool. The full
walkthrough — the channels, the resource, and the design reasoning — is in
[`docs/examples/streaming-count-tool.md`](docs/examples/streaming-count-tool.md).

## Endpoints

| Method | Path | Purpose |
|---|---|---|
| POST | `/mcp` | JSON-RPC over HTTP (initialize, tools/list, tools/call, resources/read, ping) |
| GET | `/tools` | Tool inventory with schemas |
| POST | `/tools/{name}` | Invoke a tool (same pipeline as MCP) |
| GET | `/openapi.json` | Generated OpenAPI 3.1 spec |
| GET | `/health` | Liveness (no dependencies) |
| GET | `/ready` | Readiness (tool registry loaded) |
| GET | `/ask/{id}` | Answer page for an interactive request (single-use, expiring) |
| POST | `/ask/{id}` | Submit an answer (`answer` field; text or yes/no) |
| GET | `/inputs/{id}` | Interactive-request status as JSON — for harness polling |
| GET | `/messages` | Read the message bus (same store as the message tools) |
| POST | `/messages` | Post to the message bus |
| GET | `/alarms` | List alarms (same store as the alarm tools) |
| POST | `/alarms/tick` | Fire due alarms — the harness's clock, called once per beat-engine cycle |

`/ask/{id}` and `/inputs/{id}` sit **outside the tool pipeline** on purpose:
`/ask` is the human surface (the single form page), and `/inputs` is the
harness surface — a machine polling it every few seconds must not flood the
`mcp_invocation` log. The id is the capability (128 random bits, URL-safe,
single-use, expiring); `/inputs/{id}` returns `{status, type, question,
expires_at[, answer, answered_at]}`, where `status` is `pending`,
`answered`, `expired`, or `not_found`.

## Observability

Every tool invocation — via MCP or REST — emits **one JSON log line** on the
`mcp_invocation` channel (stdout):

```json
{"message":"Tool invoked.","context":{"request_id":"...","tool":"get_weather",
 "arguments":{...},"duration_ms":519,"result":{"content_preview":"…"},
 "is_error":false},"channel":"mcp_invocation",...}
```

Failures are logged at `error` level with `error` / `error_class` context.

## Configuration

All configuration via environment variables — see `.env.example`. Key vars:

| Variable | Default | Purpose |
|---|---|---|
| `MCP_SERVER_NAME` | `context-shuttle` | MCP serverInfo name |
| `MCP_SERVER_VERSION` | `1.0.0` | MCP serverInfo version |
| `CORS_RESOURCE_POLICY` | `same-site` | `Cross-Origin-Resource-Policy` header: `same-site`, `same-origin`, or `cross-origin` |
| `PENNYTRACK_URL` / `PENNYTRACK_API_KEY` | empty | Enable the `get_transactions` tool (the read key may be read-only) |
| `PENNYTRACK_WRITE_API_KEY` | empty | **The penny-track write opt-in.** A **full-access** key; **empty means `create_transaction` does not exist** |
| `VITALPULSE_URL` / `VITALPULSE_API_KEY` | empty | Enable the `get_health_logs` tool |
| `NTFY_TOPIC` | empty | Enable the ntfy channel of `send_alert` |
| `NTFY_URL` / `NTFY_TOKEN` | `https://ntfy.sh` / empty | Self-hosted ntfy server and access token |
| `DISCORD_WEBHOOK_URL` | empty | Enable the Discord channel of `send_alert` |
| `DISCORD_MENTION_USER_ID` | empty | **Numeric** Discord user ID (snowflake, *not* a username) mentioned by priority-5 alerts only |
| `IMAP_HOST` / `IMAP_USERNAME` / `IMAP_PASSWORD` | empty | Enable the email tools. Use an app password for Gmail |
| `IMAP_PORT` / `IMAP_ENCRYPTION` | derived / `ssl` | Port defaults to 993 for `ssl`, 143 otherwise |
| `IMAP_READ_FOLDERS` | empty | Folders `list_emails` and `read_email` may name |
| `IMAP_TAG_FOLDERS` / `IMAP_MARK_FOLDERS` | empty | Folders `tag_email` / `mark_email_*` may change |
| `IMAP_MOVE_SOURCE_FOLDERS` / `IMAP_MOVE_TARGET_FOLDERS` | empty | Folders `move_email` may take from / move into |
| `IMAP_TRASH_FOLDER` / `IMAP_ARCHIVE_FOLDER` | empty | What `move_email`'s `trash` / `archive` mean |
| `IMAP_DELETE_FOLDER` | empty | Alias for `IMAP_TRASH_FOLDER`; wins when both are set |
| `CALDAV_URL` / `CALDAV_USERNAME` / `CALDAV_PASSWORD` | empty | Enable the calendar read tools (`calendar_list_events`, `calendar_get_event`, and the task tools) |
| `CALDAV_CALENDARS` | empty | Optional comma-separated calendars to expose; empty means all discovered |
| `CALDAV_EDITABLE_CALENDAR` | empty | The **one** calendar the write tools may modify; **empty means those tools do not exist** |
| `ICS_URL` | empty | An http(s) iCalendar feed to read as a second calendar source |
| `ICS_NAME` | `ics` | Display name for the feed's synthetic calendar |
| `TZ` | `UTC` | The timezone every calendar timestamp is rendered in, and date inputs are read in |
| `MEMORY_DRAFT_URL` | empty | **The memory opt-in.** Base URL of a memory-draft instance; empty means *no* `memory_*` tool is registered at all |
| `MESSAGES_DB` | `var/messages.sqlite` | The message bus's SQLite file; fired alarms land here too |
| `ALARMS_DB` | `var/alarms.sqlite` | The alarm store's SQLite file; empty means the default location |

Alert channels are enabled by presence: set `NTFY_TOPIC`, `DISCORD_WEBHOOK_URL`,
or both — every enabled channel receives every alert, and `send_alert` reports
delivery per channel.

Alert channels are enabled by presence: set `NTFY_TOPIC`, `DISCORD_WEBHOOK_URL`,
or both — every enabled channel receives every alert, and `send_alert` reports
delivery per channel.

### Spending (penny-track)

Two tools against a self-hosted [penny-track](https://code.devgnome.com/public/penny-track)
ledger: `get_transactions` reads spending over a date range, and
`create_transaction` logs one. The second exists so a receipt that arrives by
email can be recorded without anyone retyping it.

```bash
curl -X POST http://127.0.0.1:8000/tools/get_transactions \
  -H 'Content-Type: application/json' \
  -d '{"from":"2026-10-01","to":"2026-10-31"}'

curl -X POST http://127.0.0.1:8000/tools/create_transaction \
  -H 'Content-Type: application/json' \
  -d '{"amount":2.13,"date":"2026-10-02","business":"Backblaze","category":"Software"}'
```

**`PENNYTRACK_WRITE_API_KEY` empty means there is no `create_transaction` tool
at all.** While it is unset the tool is absent from `tools/list`, so a model
cannot attempt a write this deployment would refuse — the same rule the
calendar writes follow, and the one you can verify by looking rather than by
reading a refusal. `/ready` reports the tool count, which changes when you set
it.

It is a **second variable** rather than a flag beside `PENNYTRACK_API_KEY`, and
that is penny-track's shape rather than a preference: both kinds of key travel
in the same `X-API-Key` header, and penny-track stores only a hash of each, so
there is no way to ask whether a given key may write without attempting a
write. Naming a write key is therefore the only statement that carries the
answer. Reads keep using `PENNYTRACK_API_KEY`, where a read-only key is the
right choice.

#### The three safeguards

`create_transaction` writes to a ledger, so it is the one tool here that does
not pass what it is given straight through — `get_transactions` can report a
typo, but a write has to decide whether what it is about to add belongs there.
It refuses rather than repairs, except where the repair is provably safe:

- **The category must already exist.**
- **The business must already exist.**

  Both are matched the ledger's way. Capitalisation, spacing and punctuation
  are corrected, so `backblaze` finds `Backblaze` and lands as `Backblaze` — a
  model reading a receipt email has no way to know which spelling you use. The
  correction is reported back in the result's `note`, so it is never silent.

  Matching **never drops a word**: folding removes case, spacing and
  punctuation and nothing else. So `Backblaze, Inc.` does *not* resolve to a
  stored `Backblaze`, because dropping `Inc.` is dropping a word — and a rule
  that dropped words would also fold `Acme Consulting` into `Acme`, which are
  two different businesses. It is refused instead, and the refusal names
  `Backblaze` as the closest match, so recovering costs one more call with a
  value the caller has just been handed.
- **No transaction on that day for that amount, with the same business and
  category.** This is much wider than penny-track's own guard, which only
  refuses the same receipt logged twice within five minutes — reading the same
  email again tomorrow would sail past that and leave a second copy of a real
  expense. The refusal names the receipt that already covers it, because the
  likeliest explanation is that it is already logged.

The vocabulary checks are what make the duplicate check work: values are
resolved before they are compared, so a near miss on the second call still
matches the value the first call stored.

A brand-new instance with no categories yet is the one case the checks cannot
apply, because there is nothing to conform to — and refusing would make the
very first transaction unloggable. It is accepted as given and **reported** in
the result, since that is the moment a typo becomes permanent: everything
logged afterwards is matched against it. Establish a new merchant or category
by logging one receipt by hand in penny-track, and this tool will resolve it
from then on.

### Memory access

Six tools backed by a [memory-draft](https://github.com/digitaladapt/memory-draft)
instance: `memory_recall`, `memory_remember`, `memory_revise`, `memory_keys`,
`memory_stats`, `memory_forget`. The premise is that a model repeatedly needs to
answer *"what do I know about X?"*, and that the cheapest useful answer is a
sentence or two retrieved **by name** — no embeddings, no ranking model.

```bash
curl -X POST http://127.0.0.1:8000/tools/memory_remember \
  -H 'Content-Type: application/json' \
  -d '{"key":"deploy","sentences":"Uses blue-green deploys. Rollback is one command."}'

curl -X POST http://127.0.0.1:8000/tools/memory_recall \
  -H 'Content-Type: application/json' -d '{"keys":["deploy"]}'

# Or open a session: no key names needed.
curl -X POST http://127.0.0.1:8000/tools/memory_recall \
  -H 'Content-Type: application/json' -d '{"latest":true}'
```

The second call is the one to reach for when you do not yet know what to ask
about. It returns the keys written most recently — a few sentences each — and
**the first line of the response says what was shown** and whether that number
was yours or the store's. Read that line: a default treated as a deliberate
recall is the mistake this is shaped to prevent. `keys` and `latest: true`
compose, so `{"keys":["soul"],"latest":true}` answers "the durable facts, plus
whatever happened since" in one call.

**`MEMORY_DRAFT_URL` empty means there is no memory tool surface at all.** The
family does not appear in `tools/list`, so a model cannot recall, write to, or
forget a store the operator did not name — and the irreversible verbs
(`memory_forget`, and `memory_revise` with `disposition: purge`) are in it. That
is deliberate divergence from the *read* tools elsewhere (penny-track,
vital-pulse, the calendar reads), which stay listed on an unconfigured
deployment and explain themselves: those read services whose address is
incidental to the question being asked, whereas here the URL *is* the resource,
and a recall from a store nobody named is not a configuration
problem worth reporting.

memory-draft has **no authentication and no per-operation permissions**, so
there is nothing finer to gate on than the URL. Anyone who can reach an
instance can read and write it; run it on a network you trust, and treat its
contents as sensitive as the facts you put in it.

Four behaviours come from the store and are passed through untouched, because
re-deciding them here would be a second implementation that can disagree with
the first:

- **A miss is an answer.** A recall that matches nothing is a success carrying
  `suggestions` of nearby keys — never an error. Spelling variants
  (`ContextShuttle`, `context-shuttle`, `Context Shuttle`) resolve in the same
  round trip and report `resolved_from`, so an imperfectly-spelled key finds
  what it meant.
- **Nothing is discarded silently.** Trimming demotes old sentences to a cold
  tier rather than deleting them (`memory_recall`'s `include_cold` reads them
  back); `mode: replace` retires the current sentences to that same tier
  instead of destroying them; and the store's only deletion is past the cold
  cap, reported on the write that caused it.
- **A stale write is kept and flagged.** Pass the `revision` a recall returned
  and a concurrent change is detected — the write still lands, marked
  `backfill` (ranked below current knowledge), rather than being dropped.
- **Keys are discovered, not guessed.** `memory_keys` lists the keyspace with
  revisions, per-tier counts and aliases; a guessed key is exactly what a
  keyword store punishes.

`memory_forget` and `memory_revise --disposition purge` are the exceptions to the
read-and-report boundary, and together they are the only destructive operations
in the tool surface. Both are gated with the rest of the family — a model cannot
call them where no store is named — and their descriptions say plainly that
there is no undo.

Where the two differ is the size of what they take. `memory_forget` takes the
whole key and is the right tool when the fact itself is wrong; `memory_revise`
takes individual sentences by their text and is the right tool when one detail
went stale and the rest of the key is still good. It defaults to `demote`, which
only moves a sentence to cold storage and is reversible by re-stating it, so
`purge` has to be asked for by name. It is also refused outright when the
pattern would match more than one sentence: with no sentence IDs and no undo,
a selection the caller has not seen is not one to guess at, and `dry_run: true`
shows it first.

### Email access

The email tools are **gated by folder, per operation**: reading a folder does
not grant tagging it, marking it read, or moving from it, and every write-ish
capability is off until an operator names folders in the relevant list. An
operation on a folder outside its list is refused with a message naming the
variable to set. `move_email` is the only tool that removes a message from a
folder, and it **moves** — there is no delete anywhere, because expunging a
mailbox would also destroy messages other clients had flagged.

### Calendar access

Read-only access to a CalDAV server, for events. Basic auth only, so an app
password is usually what you want; `CALDAV_PASSWORD` may live in the secrets
vault (`bin/console secrets:set CALDAV_PASSWORD`) instead of `.env.local`.
`CALDAV_URL` is not checked at boot — a calendar server being down must never
stop context-shuttle from starting — so a misconfiguration surfaces on first
use, with a message naming the variable.

**Google Calendar is not supported.** Google's CalDAV endpoint no longer
accepts Basic auth, and OAuth is not implemented, so pointing `CALDAV_URL`
at Google will fail at authentication rather than half-work. Radicale,
Nextcloud, Baïkal, Fastmail and Apple app passwords all work.

Timestamps come back already expressed in `TZ`, so a caller never has to
reason about offsets or daylight-saving changes, and `from`/`to` are read in
the same zone. Recurring events are expanded into one entry per occurrence,
each with its own `id`; use that `id` — not the shared `uid` — to fetch one
occurrence back with `calendar_get_event`.

`CALDAV_CALENDARS` narrows which calendars are exposed at all, which matters
on a real account that also sees subscribed holidays and shared team
calendars. Entries may be full hrefs (`/user/work/`) or bare names (`work`);
an entry that matches nothing is logged with the calendars the server did
offer, so a typo shows up as a warning rather than as an empty listing.

An **ICS feed** (`ICS_URL`) can be configured alongside CalDAV, or instead
of it. It appears as one read-only calendar; only `http(s)` is accepted, so
a local file has to be served over HTTP rather than pointed at directly. A
feed is fetched fresh on every call — nothing is cached.

Both sources produce **identical output shapes**; the only difference a
caller sees is that a feed's rows are read-only. That is deliberate: a
result that revealed its own source would invite a caller to branch on it.

### Calendar writes

**Off unless you turn them on.** Set `CALDAV_EDITABLE_CALENDAR` to the one
calendar writes may touch — a full href (`/user/work/`) or a bare name
(`work`), matched the same way `CALDAV_CALENDARS` is. While it is empty, the
`calendar_create_event`, `calendar_update_event` and `calendar_delete_event`
tools are **not registered at all**: they do not appear in `tools/list`, so a
model cannot attempt an edit this deployment would refuse. That is a stronger
statement than a refusal at call time, and it is the one you can verify by
looking. `/ready` reports the tool count, which changes when you enable them.

**No write tool takes a calendar.** The target is the configured one, never
something a caller names. A caller that could name a target could name the
wrong one, and unlike a bad read a bad write is not recoverable.

Times on the way in are wall-clock local values in `TZ` — `2026-12-01 09:30`
for a timed event, `2026-12-01` alone for an all-day one. The offset-bearing
form that listings *return* is deliberately refused, with a message saying
to drop the offset, so a caller never has to reason about one in either
direction. A wall clock that daylight saving skips is refused rather than
silently moved.

**Editing one occurrence.** `calendar_update_event` and
`calendar_delete_event` take an `id` — the same handle a listing returns. An
id from a listing (a `uid::occurrence` pair) changes **that occurrence** and
leaves the rest of the series alone; a plain `uid` changes the whole series.
There is no separate parameter for the scope, because the id already carries
it and a second way to say it would be a second thing to get wrong. Omitting
a field leaves it unchanged, so renaming an event does not move it; passing
an empty string for `description` or `location` clears it.

One thing that is **not** supported: "change this and all future
occurrences". Editing a single occurrence or the whole series are the two
supported shapes, and a request for anything between them is refused rather
than approximated.

**Concurrent edits are refused, not merged.** Every write is conditional on
the version that was read, so if the event changed in between — in another
client, or by someone else on a shared calendar — the write fails with a
message saying to re-read and retry. Reading is what establishes the version;
there is no last-write-wins.

Note that `readonly` on each row means "these tools can edit this", not "the
server would allow it". A calendar the server accepts writes for, but which
is not the one you designated, reports `readonly: true` — because these tools
will not touch it. This is the field to check before attempting an edit.

## Alarms (`alarm_set` / `alarm_list` / `alarm_cancel`)

An alarm is **a message with a schedule attached**: when it comes due, its
message is posted to its conversation from sender `alarm:<name>`, with the
same delivery as any message. The family is always registered — the store
is this gateway's own SQLite file (`ALARMS_DB`, default
`var/alarms.sqlite`) — and fired alarms land in the message store
`MESSAGES_DB` points at.

```json
{"name": "morning-briefing", "message": "Time to prepare the morning briefing.",
 "repeat": "daily", "time_of_day": "08:00"}
```

Three schedule shapes, and that is deliberately all: `once` (fires at `at`,
then done — a future moment, refused when past), `interval` (fires every
`every_seconds` — 60 to 2592000, one minute to thirty days — first fire one
interval out, phase-locked to its `at` anchor or the moment of setting;
missed slots are not backfilled), and `daily` (fires at `time_of_day` every
day, in the deployment's `TZ`). Times without an offset are read in `TZ`;
a wall clock a daylight-saving jump skips is refused rather than guessed.

Setting an active alarm's name again **replaces** it — set means *make it
so*, not *add another* — and cancelling keeps the history: the alarm stays
listed as cancelled, with its fire count, and its name is free for a later
set. Nothing is ever deleted from the alarm table.

`POST /alarms/tick` fires every due alarm and is deliberately **not** a
tool: the tick belongs to the harness, which calls it once per cycle
exactly as it polls the message outbox. A caller that could tick its own
clock would be a caller deciding when its own obligations come due — the
one thing an alarm exists to decide for it.

The full design record is `docs/design/ALARMS.md`.

## Development

```bash
composer lint   # php-cs-fixer dry-run
composer cs-fix # php-cs-fixer fix
composer stan   # phpstan
composer test   # phpunit
```

> **Dependency note:** `mcp/sdk` is pinned to an exact version (`0.8.1`, no
> `^`/`~`) because pre-1.0 it treats every digit as potentially
> BC-breakable. To check for updates (monthly is the cadence) and to know
> what to re-verify before bumping, see
> `docs/design/MCP_SDK_VERSION_CHECK.md`.

## License

MIT — see `LICENSE`.
