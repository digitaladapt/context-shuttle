# Changelog

All notable changes to context-shuttle are documented here.
Format: [Keep a Changelog](https://keepachangelog.com/en/1.1.0/);
versioning: [SemVer](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added

- **A streaming example: `count`.** A fixture tool with no purpose beyond
  exercising the transport — it counts to a number (1–20, default 5), one line a
  second, and reports itself as it goes. Over MCP the call answers with
  `text/event-stream` and each second delivers a `notifications/progress` frame
  (a percentage) and, with `notify: true`, a `notifications/resources/updated`
  frame for `count://stream`; a new `resources/read` of that URI returns the
  lines counted so far plus how many remain, so the numbers live in a readable
  place rather than in a notification the client would have to accumulate. The
  full walkthrough, with real transcripts, is
  `docs/examples/streaming-count-tool.md`.

  This is the first resource in the project, and the first tool whose behaviour
  depends on which transport called it. Both were previously claimed to be
  impossible here — see the two corrections below.

- **`count://stream` — an MCP resource.** Registered in code
  (`CountResourceRegistrar`) rather than from YAML, because a resource's shape (a
  URI and a MIME type, no arguments) is not a tool's, and stretching the tool
  contract to cover both would be worse than one declaration beside the class
  that serves it. Its state is keyed by session id in a dedicated `count_stream`
  cache pool.

- **`memory_recall` can now answer "what was written recently?" — the
  question a session opens with.** `keys` is no longer required, and
  `{"latest": true}` with no keys returns the keys written most recently, a few
  sentences each. This is the only recall possible before the model knows any
  keyword names, and until now the tool offered no way to start: the caller had
  to either guess a key or call `memory_keys` and pick from a list it had no
  basis to rank. `keys` and `latest` compose in one call
  (`{"keys":["soul"],"latest":true}` — the durable facts plus whatever
  happened since), and a key that is both named and recent comes back once, as
  the named hit.

  `latest` is forwarded as the **boolean `true`**, never a count: the store
  chooses the number, so the model is never asked to pick a default it cannot
  judge, and the default can be retuned in memory-draft without a release here.
  The response is passed through whole, including the `latest` block whose
  `note` states how many keys were shown and whether that number was the
  caller's or the store's — the mistake a recency read invites is a default
  mistaken for a deliberate recall, so the answer says which it got. Recency
  hits carry `"match": "recent"` rather than a match kind, since nothing was
  named.

  The description warns that one scheduled key (a summary written every few
  hours) is always the newest thing in the store, so a caller should read them
  all rather than assuming the first is the important one.

  A recall with **no keys and no `latest`** is still refused before the request,
  as before — that combination asks for nothing, and the store answers it with a
  422. Verified against a real memory-draft instance by two new `--group live`
  tests, which is the only place the two repositories' agreement on this shape
  can be checked.

- **`memory_revise` — retire or destroy one sentence, without touching the rest.**
  The gap between the two existing write-shaped tools: `memory_remember` with
  `mode: replace` retires *every* hot sentence on a key, so correcting one stale
  detail cost every good fact beside it, and `memory_forget` deletes the key
  outright. Neither could express "this one sentence is no longer true".

  Sentences are addressed **by their text**, not by an id: that is what a caller
  has after `recall`, and the store already enforces uniqueness on `sha256(text)`
  per key, so an id would be a second name for a thing that has one — at the cost
  of a stale-handle bug the store does not otherwise have. `match` chooses how
  the text selects: `exact` (default, the sentence as `recall` printed it),
  `contains` (a substring), or `glob` (`*` and `?`, anchored at both ends).

  `disposition` defaults to **`demote`**, which moves sentences to cold storage:
  they stop being what recall shows, remain retrievable with `include_cold`, and
  are promoted back to hot by simply re-stating them. `purge` destroys, needs to
  be asked for by name, and is **refused when the pattern would match more than
  one sentence** — with no ids and no undo, a selection the caller has not seen
  is not one to guess at. `dry_run: true` runs the identical match and reports
  `changed: 0` with the full listing, which is what makes `contains`/`glob`
  usable against `purge` at all.

  Three details are reported rather than left to be inferred: a pattern that
  misses in the requested tier but matches in the other one says so in `hint`
  instead of looking like a miss; pinned sentences are skipped by default and
  counted in `skipped.pinned`, because a pin means "do not trim this" and both
  dispositions are trims; and `remaining` carries the post-change per-tier
  counts, since "did I just empty the key?" is the immediate next question and a
  second recall to answer it is waste. The revision is bumped once per call, so a
  caller holding an older revision is flagged backfilled on its next write rather
  than overwriting silently.

  Requires the same `memory_store` gate as the rest of the family.

### Changed

- **Dependencies: all 69 security advisories cleared (18 packages), with
  `mcp/sdk` 0.8.1 → 0.10.0 as the breaking one.** `composer audit` now reports
  no advisories. The SDK is pinned exactly, so this was a deliberate bump and
  its `[BC Break]`s were worked through rather than absorbed:

  - **Namespace split** — `Mcp\Server` is `Mcp\Server\Server`;
    `Mcp\Capability\*` / `Mcp\Event\*` / `Mcp\Exception\*` moved under
    `Mcp\Server\*`. Five files under `src/Mcp/` changed imports.
  - **Sessions are bound to the principal that opened them.** 0.10 refuses a
    session that does not record `_mcp.principal`, which every REST call hit
    (`404 Session not found or has expired.`) because the REST surface mints
    its own throwaway session without a handshake. `ToolRestController` now
    records the "no principal" fingerprint on that session.
  - **Malformed JSON is HTTP 400**, not 200 — still with the `-32700` error
    body. `ToolPipelineTest` updated, and `docs/design/SPEC.md`'s error table
    corrected.
  - **Fiber suspensions are objects** (`NotificationSuspension`) rather than
    arrays; `CountToolTest` reads the wrapper and asserts its shape.
  - **`middleware: []` logs a warning** now, so both controllers pass
    `[new PassthroughMiddleware()]` — the SDK's explicit no-op, same effect
    without the per-request warning.

  The other advisories were patch/minor bumps: `symfony/*` to 8.1.15/8.1.14,
  `twig/twig` 3.31.1, `nesbot/carbon` 3.16.0, `guzzlehttp/psr7` 2.13.8,
  `zbateson/mail-mime-parser` 4.0.9, and the dev tools to their latest.
  `directorytree/imapengine` 1.25.8 → 1.29.3 (the high-severity IMAP command
  injection, plus the move-UID fix) changed one API we use: 1.29 added
  `ImapQueryBuilder::header()` and made `where(ImapSearchKey::Header, …)`
  throw, so `ImapClient::locate()` now calls `header('Message-ID', …)` with a
  control-character-sanitized value and the hand-built `SearchValue::header()`
  pair is gone. `docs/design/MCP_SDK_MIGRATION.md` records the whole bump and
  `MCP_SDK_VERSION_CHECK.md` the new API table.

- **Two documentation claims about streaming were wrong, and are corrected.**
  `docs/design/DESIGN_CONSIDERATIONS.md` said stateless MCP meant "no
  `notifications/*` push, no progress streaming"; that has been false since the
  move to the official SDK, whose transport answers a tool that suspends on a
  notification with an SSE stream. The README separately said no `Mcp-Session-Id`
  was required, contradicting both the code and `docs/design/SPEC.md`, which has
  required one since the SDK migration. Both are now accurate, and
  `DESIGN_CONSIDERATIONS.md` gains a "Why REST never streams" section recording
  the decision and the failure that forced it.

- **Memory: the `memory_*` tools now describe what a small model actually
  needs to know to get a useful answer in one call.** `memory_recall`'s
  `depth` parameter documented a hard-coded `(default: 2)` that the store no
  longer used, so the one number a caller could see disagreed with the one
  that applied; the tool no longer restates a default the store owns. The
  description now says that pinned sentences are always returned in full
  whatever `depth` is set to, and that `pinned` is reported per hit, so a
  keyword whose durable facts outnumber `depth` no longer looks like a
  keyword with very little in it. `memory_keys` now says it reports a pinned
  count per key, which is the answer to "which of these has facts worth
  asking for?".

### Fixed

- **The taskwarrior tools are actually usable now.** Three independent bugs,
  each invisible to the unit layer, are fixed together because they live in
  the same service and each alone made the tools unreliable:

  - **List silently ignored its status filter** (and `status:all` /
    `include_completed` returned nothing but pending tasks, and `project:` /
    `+tag` filtering was ignored too). `task export status:pending` puts the
    filter after the command, where taskwarrior ignores it: filter arguments
    must precede the command (`task status:pending export`). The old
    `+pending` form sat after the command too, and would have been ignored
    even had it been the right token.

  - **Create and update wrote attribute tokens into the description.** The
    command line was escaped twice — once by the service, once by
    `escapeshellarg` in `run()` — so `project:tools-test` became the literal
    word `project:tools-test` in the task description and the real
    attributes never landed. A bare word after `--` replaces the
    description, which is why the corruption was silent.

  - **Create reported failure after succeeding.** `task add` writes
    `"Created task 3."` to stdout; the code cast that to int (0) and threw —
    after the task had already been created. Now the created task is read
    back via `+LATEST` and returned with its id and uuid, and every mutation
    returns the post-change task.

  Also fixed on the way: `projectList()` used the `projects` report, which
  exits 1 with `"No projects."` on an empty working set (`_projects` is the
  machine-readable form and exits 0 empty); mutations now resolve numeric
  ids to UUIDs first, because ids only address the pending working set and a
  just-completed or deleted task could not be read back otherwise; and
  `list` slices in PHP rather than passing `limit:` to the CLI, which
  returns an empty set when it is the only filter.

  The rewrite is pinned by a new integration test suite that runs the real
  `task` binary against a throwaway TASKDATA directory (skips when `task` is
  not installed, so CI's plain-PHP container is unaffected).

- **REST returned 500 for any tool that sent a notification.** `POST
  /tools/{name}` runs the same pipeline as MCP, so a notifying tool suspended its
  fiber and the transport answered with an SSE stream; the controller then read
  that body with `(string) $response->getBody()`, which — for the SDK's
  `CallbackStream` — *runs* the stream callback, echoing frames into output, and
  returns `''`. Headers were therefore already on the wire when Symfony tried to
  send its own, and the request died as an opaque 500. REST calls now carry
  `_meta: {"app/streaming": false}` on the JSON-RPC request (`StreamingIntent`),
  so a streaming tool takes its non-streaming path there: it returns the whole
  result at once and does not wait out its own cadence. The declaration rides on
  the request rather than in shared state, so one caller's choice cannot reach
  another's call, and the controller refuses a streamed body outright as a
  backstop. `count` over REST is the regression test.

- **The penny-track create tool sent its headers as a corrupted string** —
  caught by its own test before the tool had ever been exercised. The header
  map was merged with `.` where `+` was meant, so the array was stringified
  into `"Array"` on the way to the HTTP client. Only the create path was
  affected; the read path assembled its headers correctly.
- **Memory: re-stating a fact no longer un-pins it.** The tool already sent
  `pin` only when the model set it — which is the safe behaviour — but the
  parameter description mentioned only what `true` did, so a caller with no
  opinion about pinning either passed `false` or read its own silence as an
  un-pin, and both stripped the pin off a durable fact. The description now
  says that omitting `pin` leaves any existing pin exactly as it is, and that
  `false` is the deliberate un-pin, so the safe choice is also the documented
  one. `MemoryDraftTool::remember`'s docblock says the same, and both are now
  asserted by tests so the wording cannot drift back.
- **Email: folder matching now ignores case and treats `.` and `/` as the
  same separator, so an imperfectly-spelled real folder still matches.**
  Folder identity is a single canonical key (`FolderIdentity`): decode the
  IMAP mUTF-7 form, fold `.`/`/` to one separator, lower-case. `inbox/bob`,
  `Inbox.Bob` and `INBOX/BOB` are therefore one folder, and a small model that
  gets the formatting wrong but names the right mailbox succeeds. This
  replaces the previous rule (exact match apart from `INBOX`, which caused
  `list_email_folders` to report `[]` and name populated folders as
  non-existent on a `.`-separated server — finding 29).
- **Email: the same identity is used to resolve a folder, not just to permit
  it.** A caller naming the server's real folder with the other separator, or
  the wrong case, now reaches it: the client resolves the name to the server's
  own path before issuing any command. Previously the gate and the resolver
  could disagree, so a permitted folder could still fail to be found. The
  server's spelling remains what is shown and what goes on the wire.

- **Email: "folder does not exist" and "folder not permitted" are now distinct
  errors.** A missing folder reached the caller as
  `FolderNotAllowedException` ("set `IMAP_READ_FOLDERS` to allow it"), sending
  an operator to the env file for a name they had simply misspelled; the name
  was echoed back from the request and never validated. A missing folder is now
  a typed `FolderNotFound` naming the folder and pointing at
  `list_email_folders`, leaving the permission refusal to mean only permission.
  The `list_email_folders` warning is reworded to "matched no folder" and names
  the likely causes, rather than asserting a populated folder does not exist.
  `FakeImapServer`'s `LIST` matching was tightened to a real server's rule
  (case-sensitive except the `INBOX` head) — its earlier leniency on the whole
  path is what let the casing bug pass the suite.

- **Taskwarrior: the `taskwarrior_*` tools now carry MCP tool annotations.**
  Every other annotated family told a client whether a tool reads, writes or
  destroys; the whole taskwarrior family was missing from the match in
  `YamlToolRegistrar`, so `tools/list` returned them with no hints at all —
  "unknown" to a client deciding whether to ask for confirmation, which is
  not the same as safe. The three reads (`list_tasks`, `next_action`,
  `project_list`) are `readOnlyHint: true`; the writes are not.

  `delete_task` is the one marked `destructiveHint: true` — the task is
  removed and synced out with no undo — while `update_task`'s
  `status: deleted` stays soft and recoverable, so that tool (and
  `complete_task`) are non-destructive. `create_task` is not idempotent:
  there is no duplicate check, so two identical calls are two tasks.
  `sync_status` is the one that reads like a read and is not one — when a
  sync server is configured it runs `task sync`, pushing and pulling — so it
  is hinted `readOnlyHint: false`, `idempotentHint: false`, describing the
  wired-up deployment rather than the local-only one. Pinned by an
  integration test that reads the hints from `tools/list` as a client would.

- **MCP tool annotations now cover every tool in the registry — and one stale
  arm is fixed.** The email, calendar, messages and `count` families were
  unannotated like the taskwarrior family was, and `calendar_list_events`
  never matched at all: the existing arm was keyed `list_events`, a name no
  YAML defines, so the read had no hints while its three siblings did. The
  same name is now used for the real tool and the dead arm is gone.

  The email reads (`list_email_folders`, `list_emails`, `read_email`) are
  `readOnlyHint: true` — `read_email` fetches with `BODY.PEEK` and never
  touches the seen flag. The email writes are non-destructive: `move_email`
  is the only one that removes a message from a folder and it moves it to a
  recoverable folder because this surface has no delete or expunge, while
  `mark_email_*` are reversible flags and `tag_email` is the agent's own
  keyword. `move_email` is not idempotent (the uid leaves the source folder);
  `tag_email` and the mark verbs are.

  On the calendar, the four reads are read-only, `calendar_create_event` is
  additive and not idempotent (every call writes another event),
  `calendar_update_event` is idempotent and refuses to clobber a concurrent
  edit, and `calendar_delete_event` is the one destructive verb with no undo.
  The messages family matches: `get_messages` reads, `send_message` is not
  idempotent and is open-world because other participants receive it. `count`
  is marked as a write because a call resets and writes the session's
  `count://stream` state and emits progress notices — nothing durable, no
  outside world.

  `ToolAnnotationsTest` now opens the availability gates (calendar writes,
  memory store, penny-track writes) so all 37 YAML tools are listed, and
  asserts every listed tool carries a title and all four hints — an
  unannotated tool fails the suite instead of reaching a client as
  "unknown".

### Added

- **`create_transaction` tool — log a spending transaction in penny-track.**
  For a receipt that has already happened, most obviously one that arrived by
  email: a model reads "thank you for your payment of $2.13" and records it,
  instead of a human retyping it a week later.

  **`PENNYTRACK_WRITE_API_KEY` empty means the tool does not exist.** It is
  absent from `tools/list` rather than listed and refusing, so a deployment
  configured for reading has no mutation verb for a model to find — the same
  rule the calendar writes and the memory family follow, and the one an
  operator can check by looking rather than by reading a refusal.

  A second variable rather than a boolean beside `PENNYTRACK_API_KEY`, because
  that is penny-track's shape: both kinds of key travel in the same `X-API-Key`
  header and penny-track stores only a hash of each, so there is no way to ask
  whether a key may write without attempting a write. Naming a write key is the
  only statement that carries the answer. Reads keep using
  `PENNYTRACK_API_KEY`, where a read-only key remains the right choice.

  This is the one tool here that does not pass upstream data through untouched.
  Everywhere else that is deliberate — re-deciding a value would be a second
  implementation that can disagree with the first — but a *write* is exactly
  where penny-track's lack of an opinion has to be supplied by someone, since
  nothing downstream ever will. Three safeguards, all refusals rather than
  repairs except where a repair is provably safe:

  - **The category and the business must already exist.** Capitalisation,
    spacing and punctuation are corrected to the stored spelling (`backblaze`
    finds `Backblaze`), and the correction is reported in the result so it is
    never silent. Matching never drops a *word*, so `Backblaze, Inc.` is
    refused against a stored `Backblaze` rather than folded into it — a rule
    that dropped words would also fold `Acme Consulting` into `Acme`. The
    refusal names the closest existing values, so recovering is one more call.
  - **No second transaction on that day for that amount, business and
    category.** Far wider than penny-track's own guard, which only refuses an
    identical receipt logged within five minutes; reading the same email again
    tomorrow would slip past that and leave a second copy of a real expense.
    The day is bracketed explicitly as two instants, because a date-shaped
    range would stop at midnight and miss everything logged later that day.
  - **The duplicate check depends on the two above**, since a duplicate is only
    recognisable if the values compared are the values already stored.

  A ledger with no categories yet is the one case the checks cannot apply, and
  refusing would make the very first transaction unloggable. The value is
  stored as given and **reported** in the result — that is the moment a typo
  becomes permanent, because everything logged afterwards matches against it.

- **`PennyTrackClient`, `PennyTrackEndpoint` and `PennyTrackCredentials`.** The
  read and write tools now share one place that resolves the base URL, chooses
  the key, and turns a refused key into a message naming the variable to fix —
  and the two paths name *different* variables, since they present different
  keys. A refused write key says `PENNYTRACK_WRITE_API_KEY` and explains that
  penny-track refuses a read-only key for anything that mutates the ledger,
  which is the likeliest way to discover a key is read-only.

- **`Vocabulary`** — the matcher behind the two value checks, with the fold
  rule (case, spacing and punctuation only) as the whole reason a correction
  can be safe: it can never merge two different names.

- **Memory tools (`memory_recall`, `memory_remember`, `memory_keys`,
  `memory_stats`, `memory_forget`).** A keyword-addressed memory store, for
  the question *"what do I know about X?"* — configured by `MEMORY_DRAFT_URL`,
  pointing at a memory-draft instance.

  **The URL is the opt-in, and the whole permission model.** memory-draft has
  no authentication and no per-operation permissions, so there is nothing
  finer to gate on. With the variable empty, none of the five tools is
  registered — they are absent from `tools/list` rather than listed and
  refusing — which matters most for `memory_forget`, the one irreversible verb
  in the family. This is deliberate divergence from the *read* tools
  elsewhere, which stay listed unconfigured and explain themselves: those read
  services whose address is incidental to the question, whereas here the URL
  *is* the resource.

  The store's own semantics are passed through untouched, because
  re-deciding them here would be a second implementation that can disagree
  with the first: a miss is a 200 with near-miss suggestions (not an error);
  spelling variants resolve in the same round trip (`resolved_from`); trimming
  demotes to cold storage rather than deleting and `replace` retires rather
  than destroys; a write against a stale revision is kept and flagged
  (`backfill`) instead of dropped.

  Two things the tool decides, because they are transport rather than policy:
  a `remember` with nothing to store and a `forget` with no key are refused
  before the request, since upstream both would read as success; and a 404 on
  an API path names `MEMORY_DRAFT_URL`, because a URL that answers but not
  with this API is a configuration mistake, not an empty result.

- **Tool requirements are now named tokens, not a boolean.** `requires_writes:
  true` becomes `requires: calendar_writes`, and `ToolAvailability`
  implementations are composed by a new `ChainedToolAvailability` instead of
  one gate owning the whole decision. A gate answers only for the
  requirement it owns and allows everything else, so adding a family is
  adding a gate — and a requirement no gate claims is allowed, which makes a
  forgotten gate produce a listed tool that refuses (today's behaviour for
  every unconfigured tool) rather than one that vanishes unexplainably.

- **Interactive-request plumbing (alerts Phase 1)**: the provider-free
  half of the `ask_user` family, per `docs/design/ALERTS.md`.
  - `GET /ask/{id}` — the single-use answer page (Twig, no JS, no
    login): the id *is* the capability, so a cross-site request has
    nothing to submit to and no session or CSRF token is needed. Text
    requests render a textarea, confirm requests render labelled
    buttons; answered/expired/not-found each render their own state.
  - `POST /ask/{id}` — records the answer and redirects back (303) so
    a reload never re-submits. Single-use: a second answer is refused
    (409) and the first wins; answers after expiry are refused (410)
    and nothing is stored.
  - `GET /inputs/{id}` — the harness-facing status endpoint (plain
    JSON, `no-store`), deliberately outside the tool pipeline so
    machine polling never floods the `mcp_invocation` log. Returns
    `pending` / `answered` / `expired` / `not_found`; short-poll only.
  - `PendingRequestStore` — cache-backed (dedicated
    `interactive_requests` pool), because TTL semantics are the model:
    128-bit URL-safe single-use ids minted by `PendingRequestId`,
    hashed into the cache key so the capability never sits in a
    backend's key space, lazy expiry on read with an hour of grace
    before physical eviction, and `pending` → `answered` move-once
    semantics.
  - Adds `symfony/twig-bundle` for the one page; `templates/` is no
    longer `.dockerignore`d now that it is runtime content.
- Email write path: `tag_email`, `mark_email_read` / `mark_email_unread` and
  `move_email`, completing the family. All four are gated by their own folder
  allowlist and refused before a connection opens; the source and target lists
  for a move are separate checks, so a deployment can allow "file things out of
  INBOX" without allowing "pull anything out of Archive".

  **There is no delete, and that is now structural.** `move_email`'s `trash`
  destination resolves to a configured folder (`IMAP_TRASH_FOLDER`, or
  `IMAP_DELETE_FOLDER` which wins when both are set), so the closest thing to a
  delete is a move a human can undo. Verified by intercepting the wire across a
  full write session: zero outbound `EXPUNGE` commands, with the only `EXPUNGE`
  in the log being the server's own notice that `UID MOVE` relocated the source
  copy.

  **`tag_email` cannot set a system flag.** The library's `flag()` does no
  validation — `flag('\Deleted', '+')` sets `\Deleted` (finding 23) — so without
  a guard the tagging tool would be a second, ungated path to the delete flag,
  reachable without `IMAP_MOVE_SOURCE_FOLDERS`. `TagName` refuses anything
  starting with a backslash, and its grammar is anchored with `\z` rather than
  `$`: PCRE's `$` also matches before a trailing newline, so `/^[a-z]+$/` accepts
  `"tag\n"` — which would put a newline inside a `STORE` command line. That hole
  was found by a test, not by review.

  Three further things the implementation learned, all verified against the live
  Dovecot instance:

  - **`move()` always returns `NULL`** (finding 26, and it is not a server
    quirk — `getUidFromCopy()` parses the tagged response while Dovecot reports
    `COPYUID` in an untagged one). `move_email` verifies by observation instead:
    it reads the `Message-ID` before the move and searches the destination
    afterwards, which is what the design already asked for. A move that cannot be
    observed raises rather than reporting `moved: true`.
  - **`flag()` and `move()` both take an `$expunge` argument** that runs a
    mailbox-wide `EXPUNGE` (finding 27). Neither is ever passed.
  - **`HEADER` takes two arguments** — `HEADER <field> <string>` — which the
    query builder cannot express through two `where()` calls (it emits
    `HEADER "field" HEADER "value"`, which the server rejects). Built by hand in
    `SearchValue::header()`.

  Also fixed a defect in the Phase 1 test harness that had been hiding a real
  bug (finding 28): the scripted server matched `UID FETCH` by substring, so
  `find(99999)` was answered by a reply written for uid 1 — and the code under
  test tagged the *wrong message* and reported success. The fixture now only
  answers for ids it was told exist. 49 new tests.

### Fixed

- **`send_alert`: a Discord mention configured as a username no longer
  produces an opaque `HTTP 400`.** `DISCORD_MENTION_USER_ID` was interpolated
  verbatim into the level-5 mention (`<@$id>`, and the same value into
  `allowed_mentions.users`). Discord's `allowed_mentions.users` accepts
  snowflakes only, so a username there made Discord reject the *whole* request
  with `Invalid Form Body` — an error that reads as a malformed mention but is
  a malformed config value, and only ever fires at priority 5 (the sole level
  that mentions). The provider now validates the value and refuses a
  non-numeric one with a message naming the env var and how to get the id,
  before any request is made; the pasteable `<@id>` / `<@!id>` form is
  normalised rather than rejected. Documented in README and `.env.example`
  ("the numeric user ID, not the username"); covered by unit tests for the
  reject, the normalise, and a bad value below level 5 (which must still
  deliver).

### Changed

- **MCP server library: the `php-mcp/server` fork → the official `mcp/sdk`**
  (pinned to `0.8.1`). Upstream `php-mcp/server` has not been pushed to since
  2025-08-09, so the project was maintaining a private fork of an abandoned
  library to keep it installing on Symfony 8. The official SDK is that
  project's successor — same original author, now maintained with the PHP
  Foundation and Symfony — and is PSR-7 in / PSR-7 out instead of owning a
  ReactPHP socket, which suits a Symfony request cycle. Full reasoning and the
  verified API mapping: `docs/design/MCP_SDK_MIGRATION.md`.

  Net effect on this codebase: `CaptureTransport`, `McpStack` and
  `LoggingDispatcher` are **deleted** (−161 lines); `McpController` no longer
  contains any JSON-RPC knowledge (no id handling, no error-code table, no
  media-type negotiation).

- **MCP sessions are now required.** A `tools/call` or `tools/list` sent
  without a prior `initialize` is refused with `400` / `-32600`. v1.0.0 minted
  a throwaway session per request, which meant it served clients that never
  performed the handshake; that was an artifact of the old library. Sessions
  are stored in the new `mcp_sessions` pool so the handshake spans PHP
  requests. Point that pool at a shared backend for multi-worker deployments.

- **Tool failures keep their messages.** The SDK replaces any exception other
  than `ToolCallException` with a generic `-32603 "Error while executing
  tool"`. Since every tool here reports actionable configuration failures by
  throwing a plain `RuntimeException`, a
  `ToolFailureTranslatingReferenceHandler` now performs that translation once,
  centrally, instead of adding a new exception type to nine tools.

- **Parse errors answer `200` with `-32700` in the body**, not `400`. The HTTP
  request was fine; the JSON-RPC message was not. Transport-level failures
  (missing session, bad method) still change the HTTP status.

- **Unknown tool is `-32602` (invalid params)**, not `-32601`. `tools/call`
  exists; the *name in its params* does not. The REST surface still answers
  `404`.

### Added

- `docs/design/MCP_SDK_VERSION_CHECK.md` — the monthly `mcp/sdk` update check,
  and the list of SDK APIs this project depends on.
- `mcp_sessions` cache pool for MCP session storage.
- `tests/Integration/McpSessionTrait.php` — shared handshake helper for tests.
- Test coverage for session enforcement, and a regression test asserting a
  tool's own error message reaches the client.

### Removed

- `src/Mcp/CaptureTransport.php`, `src/Mcp/McpStack.php`,
  `src/Mcp/LoggingDispatcher.php` — all three existed to work around the old
  library's transport model.
- The `php-mcp-server` VCS `repositories` entry from `composer.json`; the
  dependency is now plain Packagist.

### Added

- Email read path, first slice: `list_email_folders`, `list_emails` and
  `read_email` end to end — `directorytree/imapengine` behind an
  `ImapClient`, the per-operation **folder gate**, page-sized listings with
  attachment metadata, and a body fetch bounded on the wire. Verified
  against a live Dovecot 2.4.1 instance (6 messages across 2 folders, plus
  the HTML-only, non-ASCII, attachment and 3.4 MB fixtures).

  Three things the implementation learned that the design had not
  anticipated, all found by driving the real server rather than a mock:

  - **`attachments(fetch: true)` downloads every attachment.** The helper
    wraps each part's content in a `LazyBodyPartStream` whose `getSize()`
    is `strlen($this->getOrFetchContent())` — so reading a *size* fetches
    the whole part. A listing that used it turned one envelope fetch into
    an extra `UID FETCH (BODY.PEEK[2])` per attachment. Attachment metadata
    now comes straight off `BODYSTRUCTURE`, which already carries name,
    type and size.
  - **`%` is not a wildcard inside a quoted string.** The obvious way to
    express the tool's substring search is `SUBJECT "%term%"`, and that
    searches for a subject containing percent signs — returning nothing,
    with no error. Dovecot substring-matches `SUBJECT`/`FROM` natively, so
    the value goes out bare. (This corrected an assumption in the design
    itself, which had proposed the wildcard form.)
  - **A `Mailbox` cannot be reused across `with()` calls.** The fake-server
    work surfaced this: `connect()` re-opens the stream and re-reads the
    greeting, so a connection per invocation is not just the thread-safety
    rule but a practical requirement of how the library is built.

  Search values are also sent as `RawQueryValue` with hand-rolled quoting,
  which is the fix for the design's finding 3 (plain values are converted
  to modified UTF-7, which the server matches literally): a search for
  `Reunión` now returns the message, where before it returned zero results
  and no error. 84 new tests, including a scripted-server fixture
  (`tests/Support/RespondingStream.php`) that drives the real client so the
  wire-level behaviours are pinned rather than mocked away.

- Calendar **writes**, Phase 4: `calendar_create_event`,
  `calendar_update_event` and `calendar_delete_event`, on the single calendar
  named by `CALDAV_EDITABLE_CALENDAR`. **Off unless configured** — while the
  variable is empty those tools are not registered at all, so they do not
  appear in `tools/list` and a model cannot attempt an edit the deployment
  would refuse. No write tool takes a `calendar` parameter: the target is
  configuration, never an argument, because a caller that could name a target
  could name the wrong one and a bad write is not recoverable the way a bad
  read is.
- `readonly` now means "**these tools** can edit this row" rather than "the
  server would allow it". A calendar the server accepts writes for — but which
  is not the one designated — reports `readonly: true`, because these tools
  will not touch it. Reporting the server's opinion alone would have said an
  edit was available on every writable calendar while only one was reachable,
  in the field whose entire purpose is to answer that question. The change is
  a narrowing: rows only ever flip from `false` to `true`.
- Calendar updates send `If-Match` with the version they read and creates send
  `If-None-Match: *`, so a change made elsewhere is refused with a message
  saying to re-read rather than silently overwritten. A `412` is reported as a
  concurrent modification, not as a generic failure, because it is the one
  failure with a specific remedy.
- Editing and deleting act on **one occurrence or the whole series, taken from
  the id**: an id from a listing (a `uid::occurrence` pair) changes that
  occurrence by writing a `RECURRENCE-ID` override or an `EXDATE` into the
  existing object; a plain `uid` changes or deletes the series. There is no
  parameter for the scope — the id already carries it. "This and all future
  occurrences" is refused rather than approximated.
- `docs/design/CALENDAR-WRITES-FINDINGS.md`: what a live CalDAV server actually
  does with writes, measured before any of it was built, including the two
  findings that changed the code — a UID must never become a path segment, and
  an object holding a moved occurrence must not be looked up by time window.

- `docs/design/ROADMAP.md` now records the **decided integration roster**
  and the selection rule behind it: where a service already ships a usable
  MCP server, use it (directly from the harness, or mirrored into the YAML
  registry) — **Blinko** and **SparkyFitness** are configuration rather
  than code, which is why Blinko's bundled web-search tool also removes a
  planned `web_search` from this project's backlog. Native tools are for
  what has no server: **ntfy read-back** (`list_alerts` — the same topics
  the `send_alert` providers publish to, read-only, so "is anything
  wrong?" finally has an answer) and **CardDAV contacts** (Radicale is
  already serving the CalDAV side; one configured address book is the only
  one the agent may edit, because multiple contact lists exist). Also
  queued: **air quality + UV** as extra fields on the existing Open-Meteo
  weather tool, and **penny-track dashboards** (`get_spending_summary` —
  the instance exposes summary / by-category / monthly / over-time /
  top-businesses / insights endpoints that nothing here surfaces yet, and
  "/api/receipts" will feel like the whole instance until they are
  reachable).
- `docs/design/DESIGN_CONSIDERATIONS.md`: a section on **why integration
  work starts by looking for someone else's MCP server**, and on the
  project-wide boundary that follows from it — **read and report, do not
  operate.** No container restarts or docker control, no Wi-Fi router or
  thermostat access: a tool that can restart the router can also end the
  connection needed to fix it, and the same call against a compose project
  takes down the services these tools exist to report on. Recorded as an
  explicit non-goal in the ROADMAP so it is not reopened as a feature
  request later.
- **`send_alert` tool (alerts Phase 0)**: one-way notifications through
  every enabled provider — ntfy and Discord webhooks behind one
  `AlertProvider` interface, each enabled by config presence
  (`NTFY_TOPIC`, `DISCORD_WEBHOOK_URL`; both set means both receive).
  Best-effort fan-out with an isolated attempt per provider and a
  per-channel delivery report in the result; the tool errors only when
  nothing is configured or nothing anywhere delivered. Includes the
  5-level `Priority` model (ntfy priority headers, Discord embed
  colours, `@user` mention only at level 5 with Discord's
  `allowed_mentions` pinned so `@everyone`/`@here` can never fire), the
  shared bounded visible-link formatter (rightmost-50 domain,
  leftmost-50 path, bold domain, query/fragment dropped), and full
  MCP + REST + OpenAPI registration. Self-hosted ntfy (custom
  `NTFY_URL`, optional `NTFY_TOKEN`) is a first-class case.
- `docs/design/ALERTS.md`: design draft for the alerts tool family —
  `send_alert` (one-way, ntfy + Discord webhook providers behind one
  interface, both enabled by config presence — mix and match, incl.
  self-hosted ntfy; 5-level priority model mapped per provider; link
  support from day one with a bounded `**domain**/path` line in the
  visible text) with a path to the interactive `ask_user` /
  `ask_user_confirm` / `get_user_answer` tools (fixed priority 4)
  answered via a single-use web form (Twig), non-blocking by default
  with opt-in blocking on `ask_user`, mint → send → persist ordering
  with a per-provider delivery report, and a harness-facing short-poll
  status endpoint for polling without LLM intervention. Planning only;
  no code yet.
  Phase 0 (`send_alert`) is now implemented (see above); Phases 1–2
  (interactive requests) remain planning only.
- `docs/design/CALENDARS.md`: design draft for calendar read access —
  CalDAV events first (`calendar_list_events`, `calendar_get_event`),
  then tasks, then an ICS provider, then CalDAV writes. Written against a
  live Radicale 3.8.0 instance rather than from documentation, which
  surfaced the things that changed the design: server-side `expand`
  shifts recurring events by an hour across a DST boundary (so expansion
  is client-side); occurrences of one series share a UID (so occurrences
  are addressed by a composite `UID::Occurrence` id, with the occurrence
  in UTC so an id survives a `TZ` change); an unresolvable
  `TZID` silently parses as UTC and `TimeZoneUtil` returns UTC for a
  fixed-offset `TZID` (so offsets are recovered or counted, never
  guessed); a fixed-offset `TZID` like `UTC-04:00` throws in
  `sabre/vobject` (so per-item failures are isolated, reported as one
  human-readable `errors` string with UID+calendar detail in the log);
  converting an all-day `DATE` through a timezone shifts the day, and a
  bare `DATE` also parses as a valid instant (so `DATE` values are never
  converted, and occurrence-id parsing is regex-first with the date case
  first). One `TZ` env var is the only timezone in the system: all output
  is normalized into it, so a caller never reasons about offsets or DST.
  Paging is an opaque `cursor`/`next_cursor` with `limit` defaulting to
  50, `readonly` ships from the start because CalDAV writes are coming
  (per occurrence, flat on the event, since v1 expands every recurring
  event and every row should be self-describing), and ICS is deferred to
  Phase 3 — `http(s)` only, since `symfony/http-client` refuses `file://`,
  and shaped so it is indistinguishable from a read-only CalDAV calendar.
  Planning only; no code yet.
- Calendar read path, first slice: `calendar_list_events` end to end —
  discovery, `calendar-query`, client-side recurrence expansion, the
  timezone rule, composite occurrence ids, opaque cursor paging, and the
  tool/YAML/env wiring. Verified against a live Radicale 3.8.0 instance
  (21 occurrences across two calendars, paging walked to exhaustion with
  no duplicates or gaps). `sabre/vobject` resolved to 5.0.0 where the
  design's findings were established on 4.6.1, so every finding was
  re-verified against 5.0.0 before being relied on. Three things the live
  server taught us that the design had not anticipated: discovery needs the
  standard `current-user-principal` → `calendar-home-set` bootstrap (the
  configured URL is a principal, so a `Depth: 1` listing of it finds no
  calendars at all); a calendar is a *child of* `resourcetype`, not a
  property, so asking the obvious question silently returns none; and
  `sabre/xml`'s `keyValue` deserializer cannot parse a multistatus, since
  it keeps only the last of any repeated element and repeated `<response>`
  elements are how a multistatus carries its payload. Still no
  `calendar_list_tasks`, ICS, or writes.
- Calendar **write shape settled ahead of Phase 4**: writes target exactly
  one calendar, named by `CALDAV_EDITABLE_CALENDAR`, and the variable being
  empty means the write tools are **not registered at all** — rather than
  being listed and refusing, a deployment that has not opted in is one
  where a model cannot see a mutation verb. No write tool takes a
  `calendar` argument, deliberately unlike the read tools: a caller that
  could name a target could name the wrong one, and that mistake is not
  recoverable the way a bad read is. This also **narrows `readonly`** to
  mean "these tools can edit this row", so a calendar that is writable on
  the server but is not the configured one reports `true` — otherwise the
  field specifically designed to answer "can I edit this?" would say yes
  about four calendars we will refuse. Rows only ever flip `false` to
  `true`. Design: the *Writes* section of `docs/design/CALENDARS.md`.
  Planning only; no code yet.
- Calendar **ICS feeds**, Phase 3: an `http(s)` iCalendar feed as a second
  source alongside CalDAV, sharing one `CalendarProvider` contract so the
  reader never learns which it is talking to. The acceptance criterion is
  that its output is **indistinguishable from a read-only CalDAV
  calendar**, so the test renders the same events through both providers
  and compares row shapes field by field — the only permitted difference
  is the `calendar` identity (`which` calendar), never `what kind`. A feed
  is one synthetic read-only calendar, fetched whole on every call and
  never cached, because a feed changes whenever it likes and offers no
  `ETag` to lean on. `file://` is refused with a message saying why rather
  than half-supported, per finding 13. Both sources may be configured at
  once, or either alone; a source with no URL is removed at compile time
  rather than registered and failing on every call.
- Calendar **tasks** (`calendar_list_tasks`, `calendar_get_task`), Phase 2:
  VTODO through the same contract and mapper, open by default, no date
  range required, ordered by due date with undated tasks last. Two
  things were settled against real task data rather than guessed at.
  **Finding 12 is corrected**: the original result that VTODO filtering
  behaves identically with and without `<time-range>` held only for
  tasks whose `DUE` fell inside the tested window — with tasks that
  straddle it, Radicale returns all five without a range and three with
  one, and undated tasks escape the filter entirely. Tasks are now
  fetched *without* a range and filtered client-side, the only shape
  that behaves the same on every server. And the **YAGNI #3 cursor
  question** is settled: the cursor anchors to `(due, id)` with undated
  tasks last, because undated tasks are common and requiring a range
  would exclude exactly the rows a caller most wants. Two silent bugs
  came out of the task work, both in shared code: `Component::select()`
  takes one name and silently ignored a second, so a TZID guard written
  for events was checking events only and *not* tasks; and sabre coerces
  a non-numeric `PERCENT-COMPLETE` to `0`, so a task could report 0%
  complete having never said so. Also fixes a latent `YamlToolRegistrar`
  bug this work exposed: a tool with no required parameters passed
  `required: null`, which the MCP validator rejects on every call —
  invisible until the first tool that required nothing.
- `calendar_get_event`, closing CalDAV events: it takes either an id
  from a listing (which fetches exactly that occurrence) or a plain
  series UID (which expands the series). Both behaviours were caught
  wrong by running them: the occurrence lookup was returning the
  neighbours its deliberately-wide server-side window also matched, and
  the plain-UID window was anchored on "now", so a historical series
  expanded to nothing — and the 366-day clamp then truncated a
  two-year window into one that ended in the past, so both anchors
  returned empty. It now anchors on the series' own `DTSTART`.
  `CALDAV_CALENDARS` is also live rather than inert: it is the exposure
  boundary, so it fails closed and logs any entry that matched no
  discovered calendar, alongside the calendars the server did offer.
  Adds `CalDavLiveTest`, which runs the read path against a real server
  when `CALDAV_LIVE_URL` is set and skips otherwise, and documents the
  calendar tools in the README — including that Google Calendar is not
  supported, since its CalDAV endpoint no longer accepts Basic auth.
- `docs/design/EMAIL.md`: design draft for the email tool family — read-
  first IMAP through `directorytree/imapengine` (pure PHP, so no
  `ext-imap`, which is not thread-safe) with **every operation gated by a
  folder allowlist**: reading, tagging, marking, moving in and moving out
  are separate permissions, and every write-ish one is off until an
  operator names folders. `list_emails`, `read_email`,
  `mark_email_read`/`unread`, `tag_email`, `move_email` and
  `list_email_folders`. **There is no delete**, and that is a fact about
  IMAP rather than a policy: `EXPUNGE` clears every `\Deleted` message in
  the mailbox, including flags other clients set, so `destination:`
  `"trash"`/`"archive"`/`"folder"` move a message into a configured
  folder where a human can recover it. Content fetches are `BODY.PEEK`,
  so "show me this email" cannot mark it read; the agent tracks its own
  read state with custom IMAP keywords (`tagged`/`untagged` filters)
  rather than `\Seen`, which is the human's flag. Written against a live
  Dovecot 2.4.1 instance rather than from documentation, which surfaced
  four `imapengine` defects worth working around — the worst being that
  non-ASCII search **silently returns zero results** (plain values are
  run through `Str::toImapUtf7()`, which is a folder-name encoding, not a
  search-term one), and that the friendly header accessor truncates
  `Authentication-Results` to the part *before* the SPF/DKIM/DMARC
  verdicts. Also recorded: `move()` returns `null` on success here,
  `paginate()` reads the global `$_GET['page']` and hard-fails on a stale
  value, `LengthAwarePaginator` is not iterable, and several folder- and
  date-matching semantics that would otherwise be guessed at. One finding
  is a security property rather than a quirk: `flag()` accepts a
  `\`-prefixed value and sets a *system* flag, so `tag_email` rejects those
  or it would be a second, ungated path to `\Deleted`. Planning only; no
  code yet.

### Changed

- CI now calls the shared reusable workflows instead of carrying its own
  copies. `.gitea/workflows/{tests,develop,docker,publish}.yaml` went from
  265 lines of hand-maintained steps to 143 lines of trigger plus `uses:` —
  the pipeline itself lives in the shared standards repo, so a change there
  reaches every project that calls it with no PR here. The inlined
  `tests.yaml` existed because the cross-repo `uses:` form was believed not
  to work on this instance; it does work, and the original failure was the
  source repo being unreachable to the runner rather than the syntax.
- Leaf dev-tool configs re-synced from the shared repo: `phpstan.neon.dist`
  (level 6 + the high-signal checks, plus an empty `phpstan-baseline.neon`),
  `.php-cs-fixer.dist.php`, `.editorconfig`, `LICENSE`, and
  `.ci/conformance.sh` (+ the newly vendored `validate-bake.py`). PHPStan
  stays clean at the shared level, so the baseline ships empty rather than
  recording violations.
- Adopting the shared php-cs-fixer config reformatted 29 of 31 files. This is
  a formatting change, not a behaviour change: the rules are `@Symfony` +
  `@Symfony:risky`, and the only non-whitespace edits are native-function
  calls taking a leading `\` (14 files) and yoda/`self::` idiom. All 61 tests
  pass after the reformat.
- Composer package renamed `devgnome/context-shuttle` →
  `digitaladapt/context-shuttle`, matching the GitHub and Docker Hub repos.
- Public-facing links now use `code.digitaladapt.com/public/context-shuttle`
  (the `code.devgnome.com` name is LAN-only).
- `README.md` dependency note points at
  `code.digitaladapt.com/public/php-mcp-server`; the `php-mcp/server` VCS
  repository moved to the same public host.
- Conform to Guiding Light §5/§6 env & image rules: `.env` and
  `config/reference.php` are no longer committed (`.env` is local-only;
  `reference.php` is a generated IDE-support dump), `.env.dev` removed,
  `.gitignore`/`.dockerignore` aligned to the canonical baselines.
- Dockerfile: non-root runtime user (`app`, uid/gid 1000), wires
  `docker/Caddyfile` and `docker/entrypoint.sh` (previously unreferenced),
  adds HEALTHCHECK against `GET /health`, installs ca-certificates/curl.
- `LOG_LEVEL` env var is now actually read: both monolog handlers use
  `%env(LOG_LEVEL)%` (default `info`), and `.env.example` documents it.
- The `get_health_logs` tool now states its measurement units instead of
  leaving them implicit: the description lists mmHg (systolic/diastolic),
  bpm (heart rate), and lbs (weight), and every response carries the same
  mapping as `meta.units`. vital-pulse's dashboard labels readings with
  these units but its API returns bare numbers, so callers previously had
  to infer them; any units vital-pulse reports itself take precedence
  per field, with the defaults completing the map.

### Added

- `Cross-Origin-Resource-Policy` response header on every response
  (preflight, CORS, same-origin, errors), configurable via
  `CORS_RESOURCE_POLICY` (`same-site` default, `same-origin`, or
  `cross-origin`). CORP is enforced on "no-cors" subresource loads
  (images, scripts, fonts), which never send an Origin header, so it is
  applied independently of the CORS handshake. An unrecognised value
  fails loudly rather than silently falling back.
- `.env.example` now documents `DEFAULT_URI` (required by routing when
  `.env` is absent).
- `.ci/conformance.sh` + `css-control-size.py` vendored from the shared
  standards repo; the CI conformance step now runs instead of silently
  skipping.
- `#[Override]` on every method that overrides a parent or interface method
  (11 sites across `Kernel`, `CorsSubscriber`, `CaptureTransport`,
  `LoggingDispatcher`, `ToolRegistryPass`, and two test classes), so a
  renamed parent method fails static analysis instead of silently no longer
  overriding anything.

### Fixed

- CORS: `MCP-Protocol-Version` was missing from
  `Access-Control-Allow-Headers`, so browsers blocked every post-initialize
  request from spec-compliant MCP clients (llama.cpp's web UI, MCP
  Inspector) with "CORS Missing Allow Header", even though the preflight
  itself returned 204. The streamable HTTP spec requires the header on all
  requests after `initialize`; header-less clients (curl, Postman) were
  unaffected, which is why the failure only showed up in the browser.
- `docker-bake.hcl`: `DOCKERHUB_TARGET` default was misspelled
  `digitaladapt/comtext-shuttle`; corrected to
  `digitaladapt/context-shuttle`.
- `ToolLoaderTest`: `$tmpDir` was read by `tearDown()` before `setUp()` had
  assigned it; given a default so a failing `setUp()` cannot surface as an
  unrelated uninitialised-property error.
- `CaptureTransport`: dropped a `@phpstan-ignore` that no longer matched
  anything, and whose comment claimed a `return.type` error the code does not
  produce.

## [1.0.0] - 2026-09-20

### Added

- YAML tool registry (`config/tools/*.yaml`) with strict boot-time
  validation: names, handlers (reflection-verified), parameter types,
  enums, defaults, items.
- MCP endpoint `POST /mcp` (streamable HTTP, JSON response mode,
  stateless per request) bridged into the Symfony request cycle via
  `php-mcp/server`'s Protocol/Dispatcher.
- REST surface: `GET /tools`, `POST /tools/{name}` sharing the exact MCP
  execution pipeline.
- Generated OpenAPI 3.1 document at `GET /openapi.json`.
- Structured JSON invocation logging (channel `mcp_invocation`):
  request id, tool, arguments, duration, result preview, error info.
- Health/readiness split: `GET /health` (liveness) and `GET /ready`
  (registry loaded, tool count).
- Example tool `get_weather` (Open-Meteo; free-text geocoding or
  `lat,lon`; metric/imperial; 1–7 day forecast).
- Toolchain: PHPStan (level 8), php-cs-fixer, PHPUnit; composer scripts
  `lint`, `cs-fix`, `stan`, `test`.
- Docker: FrankenPHP 1 / PHP 8.5 / trixie base, php.ini, Caddyfile,
  entrypoint (prod cache warmup).

[Unreleased]: https://code.digitaladapt.com/public/context-shuttle/compare/v1.0.0...HEAD
[1.0.0]: https://code.digitaladapt.com/public/context-shuttle/releases/tag/v1.0.0