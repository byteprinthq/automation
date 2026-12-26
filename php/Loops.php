<?php

declare(strict_types=1);

namespace Automation;

/**
 * A rule that switches the server can cause the very thing another rule, or itself, waits for. Each run keeps the rules that led to it; a rule
 * that comes up there too often is left out until it has been quiet. Crashes and high usage are left out: there the server itself is the cause,
 * and the limit of runs in an hour holds them.
 */
final class Loops
{
    /** How often one rule may stand in the chain of what led to it. */
    public const int ROUNDS = 3;

    /** Seconds after a step in which what happens may still be its doing: a crash of the node's word, and a look a minute. */
    private const int STILL = 240;

    /** The console answers a command at once and is read three times a minute. Later it is somebody else: players join one after the other. */
    private const int ECHO = 30;

    /** What a step can bring about, by what a rule waits for. */
    private const array CAUSES = [
        'on' => ['start', 'restart', 'command'], 'off' => ['stop', 'restart', 'command'], 'offline' => ['stop', 'command'],
        'console' => ['start', 'restart', 'stop', 'command', 'message'], 'backup' => ['backup'],
        'empty' => ['start', 'restart'], 'players' => ['start', 'restart'], 'installed' => [],
    ];

    /** Rules the chain has room for: every rule of a server, as often as it may stand there. */
    private const int LONG = 200 * self::ROUNDS;

    /**
     * @param int $minutes how long the rule waits before it begins ("off for ten minutes"): what began it is that much older
     * @return list<int> the rules that led to this moment, the newest last; empty when no rule had a hand in it
     */
    public static function behind(int $server, string $kind, int $minutes = 0): array
    {
        $causes = self::CAUSES[$kind] ?? [];
        if ($causes === []) {
            return [];
        }
        $still = self::STILL + $minutes * 60;
        $lately = Run::query()->where('server_id', $server)->where('status', '!=', 'skipped')
            ->where(fn ($query) => $query->where('status', 'running')->orWhere('finished_at', '>', now()->subSeconds($still)))->latest('id')->limit(20)->get();
        foreach ($lately as $run) {
            $did = array_any($run->log, fn (array $one): bool => in_array($one['type'], $causes, true) && ($one['status'] ?? '') !== 'skipped' && self::can($kind, $one)
                && ($one['to'] ?? time()) > time() - ($kind === 'console' && in_array($one['type'], ['command', 'message'], true) ? self::ECHO : $still));
            // A backup the rule made itself is left out elsewhere; here it is about what others made of it.
            if ($did) {
                return array_slice([...($run->why['chain'] ?? []), $run->rule_id], -self::LONG);
            }
        }

        return [];
    }

    /** A command switches a server only when it says so; "say hello" is no reason why it went off. @param array<string, mixed> $one */
    private static function can(string $kind, array $one): bool
    {
        return $kind === 'console' || $one['type'] !== 'command' || preg_match('/\b(stop|restart|reboot|reload|shut|shutdown|end|quit|exit)\b/i', (string) ($one['text'] ?? '')) === 1;
    }

    /** @param list<int> $chain */
    public static function round(array $chain, int $rule): bool
    {
        return count(array_keys($chain, $rule, true)) >= self::ROUNDS;
    }
}
