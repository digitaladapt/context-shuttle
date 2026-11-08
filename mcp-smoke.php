<?php

declare(strict_types=1);

// Practical MCP smoke client: connect, list tools, call a tool.
// Usage: php mcp-smoke.php <tool> [json-args]

use Mcp\Client\Builder;
use Mcp\Client\Transport\HttpTransport;

require __DIR__.'/vendor/autoload.php';

$url = 'http://127.0.0.1:8010/mcp';

$transport = new HttpTransport($url);

$client = (new Builder())
    ->setClientInfo('shuttle-smoke', '0.1.0')
    ->build();

$client->connect($transport);

$result = $client->listTools();
$tools = $result->tools ?? [];
echo 'TOOLS ('.count($tools).'): '.implode(', ', array_map(static fn ($t) => $t->name, $tools))."\n";

if ($argc >= 2) {
    $name = $argv[1];
    $args = isset($argv[2]) ? json_decode($argv[2], true) : [];
    if (!is_array($args)) {
        fwrite(\STDERR, "args must be JSON\n");
        exit(1);
    }
    $result = $client->callTool($name, $args);
    echo "CALL $name → ".json_encode($result, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE)."\n";
}
