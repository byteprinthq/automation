<?php

declare(strict_types=1);

namespace Automation;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;

/**
 * Every minute: looks at the servers that have a rule which waits for something, and says what changed since the last look.
 * One question to each node answers for all of its servers.
 */
final class Eyes
{
    public const array KINDS = ['on', 'off', 'crash', 'cpu', 'memory', 'disk', 'console', 'empty', 'players', 'offline'];

    /** Seconds between two looks from which on nobody knows what happened in between. Then it begins anew instead of guessing. */
    private const int BLIND = 200;

    /** Seconds until the word of a stop button in the browser has come from the node, which sends it once a minute. */
    private const int NEWS = 80;

    /** Looks without an answer to "how many play" that are forgiven. */
    private const int SILENT = 2;

    /** Seconds one look may spend on asking games. */
    private const int PATIENCE = 25;

    private static float $spent = 0;

    /** Whether any rule waits for something a node knows. One query, and no node is asked. */
    public static function waits(): bool
    {
        return rescue(fn (): bool => Rule::query()->live(self::KINDS)->exists(), false, false);
    }

    /** A server not reached in this time keeps what was seen of it, and is first the next minute. */
    public static function look(?float $until = null): void
    {
        $lock = Cache::lock('automation:eyes', 110);
        if (! $lock->get()) {
            return;
        }
        self::$spent = 0;
        try {
            $rules = Rule::query()->live(self::KINDS)->get()->groupBy('server_id');
            if ($rules->isEmpty()) {
                return;
            }
            // Servers the extension Plans closed are not asked about on their node.
            $servers = Server::query()->with(['node', 'egg', 'allocation'])->whereIn('id', $rules->keys())->get()->filter(fn (Server $server): bool => Allowed::open($server));
            $seen = Node::all($servers->pluck('node')->unique('id')->values());
            $before = Watched::query()->whereIn('server_id', $servers->pluck('id'))->get()->keyBy('server_id');
            $listen = [];
            Begin::$states = $seen;
            // The longest not looked at first.
            foreach ($servers->sortBy(fn (Server $server): int => $before->get($server->id)?->seen_at?->getTimestamp() ?? 0) as $server) {
                $now = $seen[$server->uuid] ?? null;
                if ($now === null || $server->status !== null || $server->transfer !== null) {
                    // Silent, suspended or on the move: seen_at stays, and after a while the next look begins anew.
                    continue;
                }
                if ($until === null || microtime(true) <= $until) {
                    $watched = $before->get($server->id) ?? new Watched(['server_id' => $server->id]);
                    rescue(fn () => self::one($server, $rules->get($server->id), $watched, $now));
                }
                if ($now['state'] === 'running' && $rules->get($server->id)->contains('kind', 'console')) {
                    $listen[] = $server->id;
                }
            }
            Listen::plan($listen);
        } finally {
            Begin::$states = null;
            $lock->release();
        }
    }

    /**
     * @param Collection<int, Rule> $rules
     * @param array{state: string, uptime: int, cpu: float, memory: int, disk: int} $now
     */
    private static function one(Server $server, Collection $rules, Watched $watched, array $now): void
    {
        $time = now()->toImmutable();
        $fresh = $watched->seen_at === null || $watched->seen_at->lt($time->subSeconds(self::BLIND));
        $happened = $fresh ? [] : self::changed($watched, $now, $time);
        if ($fresh) {
            $watched->out_at = null;
        }
        if (in_array('off', $happened, true)) {
            $watched->fill(['out_at' => $time, 'out_from' => self::since($watched), 'out_said' => $watched->state === 'stopping' || $rules->contains('kind', 'crash') && $now['state'] === 'offline' && self::goodbye(Node::lines(collect([$server]))[$server->id] ?? [])]);
        }
        if ($watched->out_at !== null && $watched->out_at->lte($time->subSeconds(self::NEWS))) {
            if (! $watched->out_said && ! Wanted::off($server, $watched->out_from, $watched->out_at)) {
                $happened[] = 'crash';
            }
            $crashed = $watched->out_at;
            $watched->out_at = null;
        }
        // Asked once, for a person who may know it; a rule of somebody who may not does not hear it.
        $counting = $rules->filter(fn (Rule $rule): bool => in_array($rule->kind, ['empty', 'players'], true));
        $may = $counting->filter(fn (Rule $rule): bool => Count::may($server, $rule->user()))
            ->sortByDesc(fn (Rule $rule): bool => (bool) $rule->user()?->can('ext.players.view', $server))->keyBy('id');
        if ($counting->isNotEmpty()) {
            $watched->players = $now['state'] === 'running' && $may->isNotEmpty() ? self::players($server, $may->first()->user()) : null;
        }
        $watched->fill(['state' => $now['state'], 'uptime' => $now['uptime'], 'seen_at' => $time])->save();

        foreach ($rules as $rule) {
            if (in_array($rule->kind, $happened, true)) {
                Begin::rule($rule, ['type' => $rule->kind], $rule->kind[0].':'.($rule->kind === 'crash' ? $crashed : $time)->getTimestamp());
            } elseif (in_array($rule->kind, Shape::MEASURES, true)) {
                self::measure($rule, self::percent($rule->kind, $server, $now), $time, $fresh);
            } elseif ($rule->kind === 'empty') {
                self::nobody($rule, $now['state'], $may->has($rule->id) ? $watched->players : null, $time, $fresh);
            } elseif ($rule->kind === 'players') {
                self::many($rule, $now['state'], $may->has($rule->id) ? $watched->players : null, $fresh, $time);
            } elseif ($rule->kind === 'offline') {
                self::long($rule, $now['state'], $time, $fresh);
            }
        }
    }

    /** Servers that never answer cost time in every look, so they are asked only now and then. */
    private static function players(Server $server, ?User $maker): ?int
    {
        $key = "automation:mute:$server->id";
        $times = (int) Cache::get($key, 0);
        if (self::$spent > self::PATIENCE || $times > self::SILENT + 1 && now()->minute % 10 !== 0) {
            return null;
        }
        $from = microtime(true);
        $count = Count::players($server, $maker);
        self::$spent += microtime(true) - $from;
        $count === null ? Cache::put($key, $times + 1, 3600) : Cache::forget($key);

        return $count;
    }

    /**
     * What happened between two looks. A server that is on both times but began anew in between was off as well.
     *
     * @param array{state: string, uptime: int} $now
     * @return list<string>
     */
    public static function changed(Watched $before, array $now, CarbonImmutable $time): array
    {
        $was = in_array($before->state, ['running', 'starting'], true);
        $is = in_array($now['state'], ['running', 'starting'], true);
        $passed = (int) $before->seen_at->diffInMilliseconds($time);
        // The night the clocks go back has the same hour twice, and a time in it reads as the second one: a minute ago is then in an hour.
        $passed += $passed < 0 ? 3_600_000 : 0;
        $expected = $before->uptime + $passed;
        $anew = $was && $is && $before->uptime > 0 && $now['uptime'] < $expected - 20_000;
        $all = [];
        if ($anew || $was && $now['state'] === 'offline' || $before->state === 'stopping' && $now['state'] !== 'stopping') {
            $all[] = 'off';
        }
        if ($now['state'] === 'running' && ($anew || $before->state !== 'running')) {
            $all[] = 'on';
        }

        return $all;
    }

    /**
     * From when on somebody can have switched it off. The button may have been pressed a while before the server was gone, but not before it began:
     * a restart that brought the server back is no reason why it went off afterwards.
     */
    public static function since(Watched $before): CarbonImmutable
    {
        $seen = $before->seen_at->toImmutable();

        return $seen->subMilliseconds($before->uptime > 0 ? min($before->uptime, 90_000) : 90_000);
    }

    /** Games say so when they are closed in order. @param list<string> $lines */
    public static function goodbye(array $lines): bool
    {
        return preg_match('/\b(stopping (the )?server|server (is )?(shutting down|stopping|closed)|shutting down( the)? (server|proxy)|closing (the )?(server|listener))\b/i', implode("\n", array_slice($lines, -40))) === 1;
    }

    /** Of what the server may use; null when it has no limit. Of the processor without a limit, one core is 100. @param array{cpu: float, memory: int, disk: int} $now */
    public static function percent(string $kind, Server $server, array $now): ?float
    {
        return match ($kind) {
            'cpu' => $server->cpu > 0 ? $now['cpu'] / $server->cpu * 100 : $now['cpu'],
            'memory' => $server->memory > 0 ? $now['memory'] / ($server->memory * 1024 * 1024) * 100 : null,
            default => $server->disk > 0 ? $now['disk'] / ($server->disk * 1024 * 1024) * 100 : null,
        };
    }

    private static function measure(Rule $rule, ?float $percent, CarbonImmutable $time, bool $fresh): void
    {
        $memory = $fresh ? array_diff_key($rule->memory, ['since' => 0]) : $rule->memory;
        if ($percent === null || $percent < $rule->starts['over']) {
            self::remember($rule, []);

            return;
        }
        $memory['since'] ??= $time->getTimestamp();
        // Told once. It has to fall below the value before it is told again.
        if (! ($memory['told'] ?? false) && $time->getTimestamp() - $memory['since'] >= $rule->starts['minutes'] * 60 - 5) {
            $memory['told'] = true;
            self::remember($rule, $memory);
            Begin::rule($rule, ['type' => $rule->kind, 'value' => (int) round($percent)], $rule->kind[0].':'.$time->getTimestamp());

            return;
        }
        self::remember($rule, $memory);
    }

    private static function nobody(Rule $rule, string $state, ?int $players, CarbonImmutable $time, bool $fresh): void
    {
        $memory = $fresh ? [] : $rule->memory;
        if ($state === 'running' && $players === null && isset($memory['since']) && ($memory['silent'] ?? 0) < self::SILENT) {
            self::remember($rule, ['silent' => ($memory['silent'] ?? 0) + 1] + $memory);

            return;
        }
        if ($state !== 'running' || $players !== 0) {
            self::remember($rule, []);

            return;
        }
        $memory = array_diff_key($memory, ['silent' => 0]);
        $memory['since'] ??= $time->getTimestamp();
        if (! ($memory['told'] ?? false) && $time->getTimestamp() - $memory['since'] >= $rule->starts['minutes'] * 60 - 5) {
            $memory['told'] = true;
            self::remember($rule, $memory);
            Begin::rule($rule, ['type' => 'empty', 'value' => $rule->starts['minutes']], 'e:'.$time->getTimestamp());

            return;
        }
        self::remember($rule, $memory);
    }

    /** "At least so many play": told when it begins, and again only after it was fewer. What is not known changes nothing. */
    private static function many(Rule $rule, string $state, ?int $players, bool $fresh, CarbonImmutable $time): void
    {
        if ($state === 'running' && $players === null) {
            return;
        }
        $enough = $state === 'running' && $players >= $rule->starts['at_least'];
        $told = ! $fresh && ($rule->memory['told'] ?? false);
        self::remember($rule, $enough ? ['told' => true] : []);
        // The first look only learns how it is.
        if ($enough && ! $told && ! $fresh) {
            Begin::rule($rule, ['type' => 'players', 'value' => $players], 'p:'.$time->getTimestamp());
        }
    }

    /** "Has been off for so long": once for each time it is off. */
    private static function long(Rule $rule, string $state, CarbonImmutable $time, bool $fresh): void
    {
        $memory = $fresh ? [] : $rule->memory;
        if ($state !== 'offline') {
            self::remember($rule, []);

            return;
        }
        $memory['since'] ??= $time->getTimestamp();
        if (! ($memory['told'] ?? false) && $time->getTimestamp() - $memory['since'] >= $rule->starts['minutes'] * 60 - 5) {
            $memory['told'] = true;
            self::remember($rule, $memory);
            Begin::rule($rule, ['type' => 'offline', 'value' => $rule->starts['minutes']], 'f:'.$time->getTimestamp());

            return;
        }
        self::remember($rule, $memory);
    }

    /** @param array<string, mixed> $memory */
    private static function remember(Rule $rule, array $memory): void
    {
        if ($memory != $rule->memory) {
            Rule::query()->whereKey($rule->id)->toBase()->update(['memory' => json_encode((object) $memory)]);
        }
    }
}
