<?php

declare(strict_types=1);

namespace Automation;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Pterodactyl\Facades\Daemon;
use Pterodactyl\Models\Node as PanelNode;
use Pterodactyl\Models\Server;
use Throwable;

/** Questions to the nodes. */
final class Node
{
    /** Nodes or servers asked at the same time. */
    private const int AT_ONCE = 10;

    /** Seconds a node that did not answer is not asked about its servers again. */
    private const int LEFT = 100;

    /** @return string offline, starting, running or stopping; always fresh */
    public static function state(Server $server): string
    {
        return self::details($server)['state'];
    }

    /** @return array{state: string, uptime: int, cpu: float, memory: int, disk: int} uptime in milliseconds */
    public static function details(Server $server): array
    {
        $details = Daemon::server($server)->details();
        $use = $details['utilization'] ?? [];

        return ['state' => (string) ($details['state'] ?? 'offline'), 'uptime' => (int) ($use['uptime'] ?? 0), 'cpu' => (float) ($use['cpu_absolute'] ?? 0), 'memory' => (int) ($use['memory_bytes'] ?? 0), 'disk' => (int) ($use['disk_bytes'] ?? 0)];
    }

    /**
     * Every server of these nodes with one question to each node, however many servers it has.
     *
     * @param Collection<int, PanelNode> $nodes
     * @return array<string, array{state: string, uptime: int, cpu: float, memory: int, disk: int}> by the uuid of the server; servers of silent nodes are missing
     */
    public static function all(Collection $nodes): array
    {
        $all = [];
        $asked = $nodes->reject(fn (PanelNode $node): bool => Cache::has("automation:silent:$node->id"));
        $answers = self::ask($asked->mapWithKeys(fn (PanelNode $node): array => [$node->id => [$node, '/api/servers']])->all());
        foreach ($asked as $node) {
            isset($answers[$node->id]) || Cache::put("automation:silent:$node->id", true, self::LEFT);
        }
        foreach ($answers as $servers) {
            foreach ($servers as $one) {
                // The rest of the answer, with the variables of the server, is left where it is.
                if (is_array($one) && is_string($one['configuration']['uuid'] ?? null)) {
                    $use = $one['utilization'] ?? [];
                    $all[$one['configuration']['uuid']] = ['state' => (string) ($one['state'] ?? 'offline'), 'uptime' => (int) ($use['uptime'] ?? 0), 'cpu' => (float) ($use['cpu_absolute'] ?? 0), 'memory' => (int) ($use['memory_bytes'] ?? 0), 'disk' => (int) ($use['disk_bytes'] ?? 0)];
                }
            }
        }

        return $all;
    }

    /**
     * The last hundred lines of several servers; more the node does not give.
     *
     * @param Collection<int, Server> $servers
     * @return array<int, list<string>> by the id of the server
     */
    public static function lines(Collection $servers): array
    {
        $all = self::ask($servers->mapWithKeys(fn (Server $server): array => [$server->id => [$server->node, "/api/servers/$server->uuid/logs?size=100"]])->all());

        return array_map(fn (array $answer): array => array_values(array_map(fn (mixed $line): string => (string) preg_replace('/\e\[[\d;?]*[A-Za-z]|[\x00-\x08\x0b-\x1f\x7f]/', '', is_string($line) ? $line : ''), is_array($answer['data'] ?? null) ? $answer['data'] : [])), $all);
    }

    /** @param array<int, array{PanelNode, string}> $questions @return array<int, array<array-key, mixed>> */
    private static function ask(array $questions): array
    {
        $answers = [];
        foreach (array_chunk($questions, self::AT_ONCE, true) as $some) {
            $got = Http::pool(function ($pool) use ($some): array {
                $all = [];
                foreach ($some as $id => [$node, $path]) {
                    // The certificate is checked the way the panel does it for its own questions (DaemonConnection).
                    /** @var PendingRequest $request */
                    $request = $pool->as((string) $id);
                    $all[] = $request->withToken($node->getDecryptedKey())->acceptJson()->timeout(5)->connectTimeout(3)->withOptions(['verify' => App::isProduction()])->get($node->getConnectionAddress().$path);
                }

                return $all;
            });
            foreach ($got as $id => $answer) {
                if ($answer instanceof Response && $answer->successful()) {
                    try {
                        $answers[(int) $id] = (array) $answer->json();
                    } catch (Throwable) {
                        // Not an answer; the next look is in a minute.
                    }
                }
            }
        }

        return $answers;
    }
}
