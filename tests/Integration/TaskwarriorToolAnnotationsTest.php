<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * MCP tool annotations for the taskwarrior family.
 *
 * The annotations are what a client UI — and a model deciding whether to ask
 * for confirmation — reads instead of the prose description. Every
 * taskwarrior tool therefore has to say whether it writes and whether it
 * destroys; an unannotated tool is "unknown", which is not the same as safe.
 *
 * Exercised through `tools/list` over MCP, because that is the surface the
 * hints actually ride on: asserting on PHP objects here would pass even if
 * the SDK stopped serialising them.
 *
 * @internal
 *
 * @coversNothing
 */
final class TaskwarriorToolAnnotationsTest extends WebTestCase
{
    use McpSessionTrait;

    private const READS = [
        'taskwarrior_list_tasks',
        'taskwarrior_next_action',
        'taskwarrior_project_list',
    ];

    private const WRITES = [
        'taskwarrior_sync_status',
        'taskwarrior_create_task',
        'taskwarrior_update_task',
        'taskwarrior_complete_task',
        'taskwarrior_delete_task',
    ];

    /**
     * The annotations each taskwarrior tool exposes over `tools/list`.
     *
     * @return array<string, array<string, bool|string>|null>
     */
    private function taskwarriorAnnotations(): array
    {
        $client = self::createClient();
        $sessionId = $this->initializeMcpSession($client);
        $this->mcpRequest($client, $sessionId, '{"jsonrpc":"2.0","id":2,"method":"tools/list"}');

        self::assertResponseIsSuccessful();
        $data = $this->jsonRpcResponse($client);

        $annotations = [];
        foreach ($data['result']['tools'] as $tool) {
            if (!str_starts_with($tool['name'], 'taskwarrior_')) {
                continue;
            }
            $annotations[$tool['name']] = $tool['annotations'] ?? null;
        }

        return $annotations;
    }

    /**
     * @param array<string, array<string, bool|string>|null> $annotations
     *
     * @return array<string, bool|string>
     */
    private function hintsFor(array $annotations, string $name): array
    {
        $hints = $annotations[$name] ?? null;
        self::assertIsArray($hints, $name.' must carry annotations.');

        return $hints;
    }

    public function test_every_taskwarrior_tool_carries_annotations(): void
    {
        $annotations = $this->taskwarriorAnnotations();

        $names = array_keys($annotations);
        sort($names);
        $expected = [...self::READS, ...self::WRITES];
        sort($expected);

        self::assertSame($expected, $names, 'Every taskwarrior tool must be listed and annotated.');

        foreach ($names as $name) {
            $hints = $this->hintsFor($annotations, $name);
            self::assertArrayHasKey('readOnlyHint', $hints, $name);
            self::assertArrayHasKey('destructiveHint', $hints, $name);
            self::assertArrayHasKey('idempotentHint', $hints, $name);
            self::assertArrayHasKey('openWorldHint', $hints, $name);
        }
    }

    public function test_the_reads_are_marked_read_only(): void
    {
        $annotations = $this->taskwarriorAnnotations();

        foreach (self::READS as $name) {
            $hints = $this->hintsFor($annotations, $name);
            self::assertTrue($hints['readOnlyHint'], $name.' reads and changes nothing.');
            self::assertFalse($hints['destructiveHint'], $name.' must not be destructive.');
        }
    }

    public function test_the_writes_are_marked_as_writes(): void
    {
        $annotations = $this->taskwarriorAnnotations();

        foreach (self::WRITES as $name) {
            $hints = $this->hintsFor($annotations, $name);
            self::assertFalse($hints['readOnlyHint'], $name.' writes or syncs, so it is not read-only.');
        }
    }

    public function test_delete_is_the_destructive_verb_and_the_soft_delete_is_not(): void
    {
        $annotations = $this->taskwarriorAnnotations();

        self::assertTrue($this->hintsFor($annotations, 'taskwarrior_delete_task')['destructiveHint']);
        self::assertFalse(
            $this->hintsFor($annotations, 'taskwarrior_update_task')['destructiveHint'],
            'status: deleted is recoverable.',
        );
        self::assertFalse(
            $this->hintsFor($annotations, 'taskwarrior_complete_task')['destructiveHint'],
            'Completion is reversible.',
        );
        self::assertFalse($this->hintsFor($annotations, 'taskwarrior_create_task')['destructiveHint']);
        self::assertFalse($this->hintsFor($annotations, 'taskwarrior_sync_status')['destructiveHint']);
    }

    public function test_create_is_not_idempotent_and_update_is(): void
    {
        $annotations = $this->taskwarriorAnnotations();

        self::assertFalse(
            $this->hintsFor($annotations, 'taskwarrior_create_task')['idempotentHint'],
            'Two identical creates are two tasks: there is no duplicate check.',
        );
        self::assertTrue(
            $this->hintsFor($annotations, 'taskwarrior_update_task')['idempotentHint'],
            'Applying the same field values twice leaves the same task.',
        );
    }
}
