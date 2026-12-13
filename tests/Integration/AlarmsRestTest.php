<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use Override;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The alarms REST surface and tool wiring, through the whole kernel.
 *
 * The unit tests prove the store and the tool; this proves the wiring the
 * design depends on: the REST tick is the same store the tools write
 * (a resident sets an alarm through MCP, the beat engine fires it through
 * POST /alarms/tick, and the fired message is visible in GET /messages —
 * one store, one id space, three surfaces), and the family is
 * always-registered like the messages family before it.
 *
 * @internal
 *
 * @coversNothing
 */
final class AlarmsRestTest extends WebTestCase
{
    /** @var array<string, string|false> */
    private array $saved = [];
    private string $alarmsPath = '';
    private string $messagesPath = '';

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $dir = sys_get_temp_dir();
        $this->alarmsPath = tempnam($dir, 'resident-alarms-rest-').'.sqlite';
        $this->messagesPath = tempnam($dir, 'resident-alarms-rest-messages-').'.sqlite';

        $this->withEnv('ALARMS_DB', $this->alarmsPath);
        $this->withEnv('MESSAGES_DB', $this->messagesPath);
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

        foreach ([$this->alarmsPath, $this->messagesPath] as $file) {
            foreach (['', '-wal', '-shm'] as $suffix) {
                @unlink($file.$suffix);
            }
        }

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
     * POST /tools/{tool} — the REST surface of the tool pipeline, which is
     * the easiest way to drive the tools through the kernel exactly as a
     * non-MCP caller would. One client per test: WebTestCase boots one
     * kernel, and every request here rides it.
     *
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>
     */
    private function callTool(object $client, string $tool, array $arguments): array
    {
        $client->request(
            'POST',
            '/tools/'.$tool,
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode($arguments),
        );

        self::assertResponseIsSuccessful();

        return json_decode((string) $client->getResponse()->getContent(), true)['result'];
    }

    public function test_the_family_is_registered(): void
    {
        $client = self::createClient();
        $client->request('GET', '/tools');

        $names = array_column(
            json_decode((string) $client->getResponse()->getContent(), true)['tools'],
            'name',
        );

        foreach (['alarm_set', 'alarm_list', 'alarm_cancel'] as $tool) {
            self::assertContains($tool, $names);
        }
    }

    public function test_a_tool_set_alarm_fires_on_the_rest_tick(): void
    {
        $client = self::createClient();

        // A short interval rather than a near once: the once form refuses
        // the past, and the interval form's first fire is one interval
        // out — the smallest the floor allows.
        $result = $this->callTool($client, 'alarm_set', [
            'name' => 'rest-proof',
            'message' => 'Fired through the whole kernel.',
            'repeat' => 'interval',
            'every_seconds' => 60,
        ]);

        self::assertTrue($result['stored']);
        self::assertFalse($result['updated']);

        // Not due yet: an empty sweep is a 200 and the steady state.
        $client->request('POST', '/alarms/tick');
        self::assertResponseIsSuccessful();
        $sweep = json_decode((string) $client->getResponse()->getContent(), true);
        self::assertSame(0, $sweep['count']);

        // Sleep past the first slot; the next tick fires it.
        sleep(61);
        $client->request('POST', '/alarms/tick');
        $sweep = json_decode((string) $client->getResponse()->getContent(), true);

        self::assertSame(1, $sweep['count']);
        self::assertSame('rest-proof', $sweep['fired'][0]['name']);
        self::assertNotNull($sweep['fired'][0]['next_fire_at'], 'an interval alarm stays active');

        // The fired message is visible on the messages REST surface —
        // one store, one id space, the interop the design requires.
        $client->request('GET', '/messages');
        $page = json_decode((string) $client->getResponse()->getContent(), true);

        self::assertSame(1, $page['count']);
        self::assertSame('alarm:rest-proof', $page['messages'][0]['sender']);
        self::assertSame('Fired through the whole kernel.', $page['messages'][0]['body']);

        // And the listing shows the same alarm the tools see.
        $client->request('GET', '/alarms');
        $listing = json_decode((string) $client->getResponse()->getContent(), true);

        self::assertSame(1, $listing['active']);
        self::assertSame('rest-proof', $listing['alarms'][0]['name']);
        self::assertSame(1, $listing['alarms'][0]['fires']);
    }

    public function test_the_listing_is_the_same_store_the_tools_write(): void
    {
        $client = self::createClient();

        $this->callTool($client, 'alarm_set', [
            'name' => 'listed',
            'message' => 'Visible everywhere.',
            'repeat' => 'daily',
            'time_of_day' => '07:30',
        ]);

        $client->request('GET', '/alarms');
        $listing = json_decode((string) $client->getResponse()->getContent(), true);

        self::assertSame(1, $listing['count']);
        self::assertSame('daily', $listing['alarms'][0]['repeat']);
        self::assertSame('07:30', $listing['alarms'][0]['time_of_day']);
        self::assertNotNull($listing['alarms'][0]['next_fire_at']);
    }

    public function test_a_bad_grammar_is_a_422_not_a_500(): void
    {
        $client = self::createClient();
        $client->request(
            'POST',
            '/tools/alarm_set',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode(['name' => 'broken', 'message' => 'No moment.']),
        );

        self::assertResponseStatusCodeSame(422);
        $payload = json_decode((string) $client->getResponse()->getContent(), true);
        self::assertStringContainsString("'at'", $payload['error']);
    }
}
