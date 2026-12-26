<?php

declare(strict_types=1);

namespace Automation;

use Carbon\CarbonImmutable;
use Pterodactyl\Models\Backup;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;

/**
 * Conditions: "only if", "if … otherwise" and "wait until". Each is yes, no or not known, and what is not known is never taken for yes:
 * {type: state, is: on|off} | {hours, from, to, zone} | {days, days, zone} | {players, is: none|atleast, count} | {cpu|memory|disk, is: over|under, percent}
 * | {uptime, is: over|under, minutes} | {backup, hours}
 */
final class Cond
{
    public const int MOST = 8;

    /** Kinds whose answer comes from the node. */
    private const array NODE = ['state', 'players', 'cpu', 'memory', 'disk', 'uptime'];

    /** @param list<array<string, mixed>> $all */
    public static function needsNode(array $all): bool
    {
        return array_any($all, fn (array $one): bool => in_array($one['type'], self::NODE, true));
    }

    /** @param list<array<string, mixed>> $all */
    public static function asksGame(array $all): bool
    {
        return array_any($all, fn (array $one): bool => $one['type'] === 'players');
    }

    /** What a person needs to see to have a rule look at it. @param list<array<string, mixed>> $all @return list<string> */
    public static function rights(array $all): array
    {
        return array_any($all, fn (array $one): bool => $one['type'] === 'backup') ? ['backup.read'] : [];
    }

    /**
     * @param list<array<string, mixed>> $all
     * @param array{state: string, uptime: int, cpu: float, memory: int, disk: int}|null $now what the node says, null when it does not answer
     * @return array{good: bool|null, checks: list<array<string, mixed>>}
     */
    public static function judge(array $all, string $match, Server $server, ?User $maker, ?array $now, CarbonImmutable $time): array
    {
        $checks = [];
        foreach ($all as $one) {
            [$good, $value] = self::one($one, $server, $maker, $now, $time);
            $checks[] = ['c' => $one, 'good' => $good, 'now' => $value];
        }

        return ['good' => self::both(array_column($checks, 'good'), $match), 'checks' => $checks];
    }

    /** "all": one no settles it; "any": one yes does. Otherwise an unknown one leaves it unknown. @param list<bool|null> $all */
    public static function both(array $all, string $match): ?bool
    {
        $settles = $match === 'any';
        if (in_array($settles, $all, true)) {
            return $settles;
        }

        return in_array(null, $all, true) ? null : ! $settles;
    }

    /** @param array<string, mixed> $one @param array<string, mixed>|null $now @return array{bool|null, int|string|null} */
    private static function one(array $one, Server $server, ?User $maker, ?array $now, CarbonImmutable $time): array
    {
        switch ($one['type']) {
            case 'state':
                return $now === null ? [null, null] : [($now['state'] !== 'offline') === ($one['is'] === 'on'), $now['state'] === 'offline' ? 'off' : 'on'];
            case 'hours':
                return [Begin::hour(['hours' => $one, 'zone' => $one['zone']], $time), $time->setTimezone($one['zone'])->format('H:i')];
            case 'days':
                return [Begin::hour($one, $time), (int) $time->setTimezone($one['zone'])->format('w')];
            case 'players':
                // A server that is off has nobody on it; one that is starting or stopping cannot say yet.
                $count = match ($now['state'] ?? null) {
                    'offline' => 0,
                    'running' => Count::players($server, $maker),
                    default => null,
                };

                return $count === null ? [null, null] : [$one['is'] === 'none' ? $count === 0 : $count >= $one['count'], $count];
            case 'cpu':
            case 'memory':
            case 'disk':
                $percent = $now === null ? null : Eyes::percent($one['type'], $server, $now);

                return $percent === null ? [null, null] : [$one['is'] === 'over' ? $percent >= $one['percent'] : $percent < $one['percent'], (int) round($percent)];
            case 'uptime':
                if ($now === null) {
                    return [null, null];
                }
                if ($now['state'] !== 'running') {
                    return [false, null];
                }
                $minutes = intdiv($now['uptime'], 60_000);

                return [$one['is'] === 'over' ? $minutes >= $one['minutes'] : $minutes < $one['minutes'], $minutes];
            case 'backup':
                $last = Backup::query()->where('server_id', $server->id)->where('is_successful', true)->whereNotNull('completed_at')->latest('completed_at')->first();
                $age = $last === null ? null : intdiv(max(0, $time->getTimestamp() - $last->completed_at->getTimestamp()), 3600);

                return [$age !== null && $age < $one['hours'], $age];
            default:
                return [null, null];
        }
    }
}
