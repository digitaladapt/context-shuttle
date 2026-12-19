<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use Override;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * MCP tool annotations across the families added after the taskwarrior work:
 * email, calendar, messages and the count fixture — plus the standing rule
 * that no tool is served without them.
 *
 * The hints are what a client UI and a model read to decide whether to ask
 * for confirmation, so a tool without annotations is "unknown", never "safe".
 * The gates are opened here (calendar writes, memory store, penny-track
 * writes) so every YAML tool is listed, which is the only way to assert the
 * rule over the whole registry rather than over the subset a bare test
 * deployment happens to expose.
 *
 * @internal
 *
 * @coversNothing
 */
final class ToolAnnotationsTest extends WebTestCase
{
    use McpSessionTrait;

    /** @var array<string, string|false> */
    private array $saved = [];

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        // Open every availability gate without making a call: the hints are
        // read from tools/list, which never contacts the backing services.
        $this->withEnv('CALDAV_EDITABLE_CALENDAR', 'work');
        $this->withEnv('MEMORY_DRAFT_URL', 'https://memory.invalid');
        $this->withEnv('PENNYTRACK_URL', 'https://penny.invalid');
        $this->withEnv('PENNYTRACK_API_KEY', 'read-key');
        $this->withEnv('PENNYTRACK_WRITE_API_KEY', 'write-key');
    }

    #[Override]
    protected function tearDown(): void
    {
        foreach ($this->saved as $name => $value) {
            if (false === $value) {
                putenv($name);
                unset($_ENV[$name], $_SERVER[$name]);

                continue;
            }

            putenv($name.'='.$value);
            $_ENV[$name] = $value;
        }

        $this->saved = [];

        parent::tearDown();
    }

    private function withEnv(string $name, string $value): void
    {
        if (!\array_key_exists($name, $this->saved)) {
            $current = getenv($name);
            $this->saved[$name] = false === $current ? false : $current;
        }

        putenv($name.'='.$value);
        $_ENV[$name] = $value;

        self::ensureKernelShutdown();
    }

    /**
     * Every tool as the MCP `tools/list` response describes it, keyed by name.
     *
     * @return array<string, array<string, mixed>>
     */
    private function listedTools(): array
    {
        $client = self::createClient();
        $sessionId = $this->initializeMcpSession($client);
        $this->mcpRequest($client, $sessionId, '{"jsonrpc":"2.0","id":2,"method":"tools/list"}');

        self::assertResponseIsSuccessful();
        $data = $this->jsonRpcResponse($client);

        $tools = [];
        foreach ($data['result']['tools'] as $tool) {
            $tools[$tool['name']] = $tool;
        }

        return $tools;
    }

    /**
     * @param array<string, array<string, mixed>> $tools
     *
     * @return array<string, bool|string>
     */
    private function hintsFor(array $tools, string $name): array
    {
        self::assertArrayHasKey($name, $tools, $name.' must be listed.');
        $hints = $tools[$name]['annotations'] ?? null;
        self::assertIsArray($hints, $name.' must carry annotations.');

        return $hints;
    }

    public function test_every_listed_tool_carries_all_annotations(): void
    {
        $tools = $this->listedTools();

        // The gates opened in setUp should expose the whole YAML registry; if a
        // new gate is added without being opened here this count will fail and
        // say why the coverage check below would otherwise be hollow.
        self::assertGreaterThanOrEqual(37, \count($tools), 'All YAML tools should be listed with the gates open.');

        foreach (array_keys($tools) as $name) {
            $hints = $this->hintsFor($tools, $name);
            foreach (['title', 'readOnlyHint', 'destructiveHint', 'idempotentHint', 'openWorldHint'] as $key) {
                self::assertArrayHasKey($key, $hints, $name.' must declare '.$key.'.');
            }
            self::assertNotSame('', $hints['title'], $name.' must have a non-empty title.');
        }
    }

    public function test_the_email_family_is_hinted_by_what_it_does_to_the_mailbox(): void
    {
        $tools = $this->listedTools();

        // Reading never writes: list_email_folders, list_emails and read_email
        // all fetch with BODY.PEEK and leave the seen flag untouched.
        foreach (['list_email_folders', 'list_emails', 'read_email'] as $name) {
            $hints = $this->hintsFor($tools, $name);
            self::assertTrue($hints['readOnlyHint'], $name.' must be read-only.');
            self::assertFalse($hints['destructiveHint'], $name.' must not be destructive.');
            self::assertTrue($hints['idempotentHint'], $name.' is a repeatable read.');
            self::assertTrue($hints['openWorldHint'], $name.' talks to the IMAP server.');
        }

        // Writes: none destroys, because there is no delete/expunge in this
        // tool surface — move_email moves to a recoverable folder, mark_* are
        // reversible flags, tag_email is the agent's own keyword.
        foreach (['mark_email_read', 'mark_email_unread', 'tag_email', 'move_email'] as $name) {
            $hints = $this->hintsFor($tools, $name);
            self::assertFalse($hints['readOnlyHint'], $name.' changes mailbox state.');
            self::assertFalse($hints['destructiveHint'], $name.' must not be destructive.');
        }

        // A move changes the uid and leaves the source folder, so the same
        // call a second time finds nothing.
        self::assertFalse($this->hintsFor($tools, 'move_email')['idempotentHint']);
        self::assertTrue($this->hintsFor($tools, 'tag_email')['idempotentHint']);
    }

    public function test_the_calendar_writes_hint_delete_as_the_only_destructive_one(): void
    {
        $tools = $this->listedTools();

        foreach (['calendar_list_events', 'calendar_get_event', 'calendar_list_tasks', 'calendar_get_task'] as $name) {
            $hints = $this->hintsFor($tools, $name);
            self::assertTrue($hints['readOnlyHint'], $name.' must be read-only.');
            self::assertFalse($hints['destructiveHint']);
        }

        foreach (['calendar_create_event', 'calendar_update_event', 'calendar_delete_event'] as $name) {
            self::assertFalse($this->hintsFor($tools, $name)['readOnlyHint'], $name.' writes the calendar.');
        }

        self::assertTrue($this->hintsFor($tools, 'calendar_delete_event')['destructiveHint']);
        self::assertFalse($this->hintsFor($tools, 'calendar_create_event')['destructiveHint']);
        self::assertFalse($this->hintsFor($tools, 'calendar_update_event')['destructiveHint']);

        self::assertFalse($this->hintsFor($tools, 'calendar_create_event')['idempotentHint']);
        self::assertTrue($this->hintsFor($tools, 'calendar_update_event')['idempotentHint']);
        self::assertFalse($this->hintsFor($tools, 'calendar_delete_event')['idempotentHint']);
    }

    public function test_the_messages_family_and_count_fixture_are_hinted(): void
    {
        $tools = $this->listedTools();

        $get = $this->hintsFor($tools, 'get_messages');
        self::assertTrue($get['readOnlyHint']);
        self::assertFalse($get['destructiveHint']);
        self::assertTrue($get['idempotentHint']);

        $send = $this->hintsFor($tools, 'send_message');
        self::assertFalse($send['readOnlyHint']);
        self::assertFalse($send['destructiveHint']);
        self::assertFalse($send['idempotentHint'], 'Every send stores another message.');
        self::assertTrue($send['openWorldHint']);

        // The fixture writes this session's count://stream state, so it is not
        // read-only; it touches nothing durable and no outside world.
        $count = $this->hintsFor($tools, 'count');
        self::assertFalse($count['readOnlyHint']);
        self::assertFalse($count['destructiveHint']);
        self::assertTrue($count['idempotentHint']);
        self::assertFalse($count['openWorldHint']);
    }
}
