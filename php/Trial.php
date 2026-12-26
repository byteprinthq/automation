<?php

declare(strict_types=1);

namespace Automation;

use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;

/** What a rule would do now, step by step, without doing it. Only questions are asked. */
final class Trial
{
    /** Steps of other rules that are looked at. Rules that run rules can come to fifty thousand; of the rest only the names are said. */
    private const int INSIDE = 100;

    private static int $inside = 0;

    /**
     * @param array{starts: array<string, mixed>, only: array<string, mixed>, steps: list<array<string, mixed>>} $rule
     * @return array{state: string|null, match: string, only: list<array<string, mixed>>, stops: list<string>, runs: bool, busy: string|null, steps: list<array<string, mixed>>}
     */
    public static function of(Server $server, User $user, ?User $maker, array $rule, ?Rule $saved): array
    {
        try {
            $now = Node::details($server);
        } catch (\Throwable) {
            $now = null;
        }
        $state = $now === null ? null : ($now['state'] === 'offline' ? 'off' : 'on');
        self::$inside = 0;
        $only = $rule['only'];
        [$match, $only, $good] = self::only($server, $maker, $only, $now);
        $stops = [];
        if (isset($rule['only']['limit']) && $saved !== null && Begin::against(['limit' => $rule['only']['limit']], $server, $saved) !== null) {
            $stops[] = 'limit';
        }
        // What else would hold the rule back, whatever its conditions say.
        if ($saved !== null && ! $saved->on) {
            $stops[] = 'switched_off';
        }
        if ($maker === null || $saved !== null && ! Begin::may($maker, $server, $saved)) {
            $stops[] = 'rights';
        }
        if (! Allowed::open($server)) {
            $stops[] = 'plan';
        }
        if ($saved !== null && Run::query()->where('rule_id', $saved->id)->where('status', 'running')->exists()) {
            $stops[] = 'still';
        } elseif (Shape::powers($rule['steps']) && Run::query()->where('server_id', $server->id)->where('status', 'running')->where('power', true)->exists()) {
            $stops[] = 'other';
        }

        return ['state' => $state, 'match' => $match, 'only' => $only, 'stops' => $stops, 'runs' => $good === true && $stops === [], 'busy' => Others::atWork($server), 'steps' => self::steps($server, $user, $maker, $rule['steps'], $state, 0, $now)];
    }

    /**
     * Each condition with what it says now. The three of 1.0.3 are judged the way a rule judges them, hours and days together.
     *
     * @param array<string, mixed> $only @param array<string, mixed>|null $now
     * @return array{string, list<array<string, mixed>>, bool|null}
     */
    private static function only(Server $server, ?User $maker, array $only, ?array $now): array
    {
        if (isset($only['check'])) {
            $judged = Cond::judge($only['check'], $only['match'], $server, $maker, $now, now()->toImmutable());

            return [$only['match'], $judged['checks'], $judged['good']];
        }
        $list = [];
        if (isset($only['state'])) {
            $list[] = ['type' => 'state', 'is' => $only['state']];
        }
        if (isset($only['hours'])) {
            $list[] = ['type' => 'hours', 'zone' => $only['zone']] + $only['hours'];
        }
        if (isset($only['days'])) {
            $list[] = ['type' => 'days', 'zone' => $only['zone'], 'days' => $only['days']];
        }
        $judged = Cond::judge($list, 'all', $server, $maker, $now, now()->toImmutable());
        $good = $judged['good'];
        if (isset($only['zone']) && ! Begin::hour($only, now()->toImmutable())) {
            $good = false;
        }

        return ['all', $judged['checks'], $good];
    }

    /** @param list<array<string, mixed>> $steps @return list<array<string, mixed>> */
    private static function steps(Server $server, User $user, ?User $maker, array $steps, ?string &$state, int $depth, ?array $now): array
    {
        $all = [];
        foreach ($steps as $step) {
            $missing = array_values(array_filter(Shape::rights($step['type'] === 'branch' ? [['type' => 'if', 'if' => $step['if']]] : [$step]), fn (string $right): bool => ! $user->can($right, $server)));
            $one = ['type' => $step['type'], 'would' => 'do'];
            $about = [];
            if ($missing !== []) {
                $about = ['would' => 'fail', 'note' => 'rights'];
            } elseif (! Limits::allows($step['type'])) {
                $about = ['would' => 'fail', 'note' => 'action'];
            } elseif ($state === null && ! in_array($step['type'], ['web', 'mail', 'wait', 'rule', 'await', 'branch'], true)) {
                $about = ['would' => 'fail', 'note' => 'node'];
            } else {
                try {
                    $about = self::step($server, $user, $maker, $step, $state, $depth, $now);
                } catch (Refused $problem) {
                    $about = ['would' => 'fail', 'note' => $problem->getMessage()];
                }
            }
            $all[] = $one = $about + $one;
            if ($one['would'] === 'fail' && ! $step['go_on']) {
                break;
            }
        }

        return $all;
    }

    /** @param array<string, mixed> $step @return array<string, mixed> */
    private static function step(Server $server, User $user, ?User $maker, array $step, ?string &$state, int $depth, ?array $now): array
    {
        if ($step['type'] === 'branch' || $step['type'] === 'await') {
            // The node is asked once; a step before may have switched the server, and the trial takes that into account.
            $seen = $now === null ? null : ['state' => $state === 'off' ? 'offline' : ($now['state'] === 'offline' ? 'running' : $now['state'])] + $now;
            $judged = Cond::judge($step['if'], $step['match'], $server, $maker, $seen, now()->toImmutable());
            if ($step['type'] === 'await') {
                return ['would' => $judged['good'] === true ? 'skip' : 'wait', 'checks' => $judged['checks'], 'match' => $step['match'], 'seconds' => $step['minutes'] * 60];
            }
            $took = $judged['good'] === null ? 'neither' : ($judged['good'] ? 'then' : 'else');

            return ['would' => $took === 'neither' ? 'skip' : 'do', 'took' => $took, 'checks' => $judged['checks'], 'match' => $step['match'],
                'steps' => $took === 'neither' ? [] : self::steps($server, $user, $maker, $step[$took], $state, $depth, $now)];
        }
        $ahead = $step['ahead'] ?? 0;
        $was = $state;
        // The steps after this one find the server as this one leaves it.
        $state = match ($step['type']) {
            'start' => 'on',
            'stop' => 'off',
            default => $state,
        };

        return match ($step['type']) {
            'command' => $state === 'off' ? ['would' => 'fail', 'note' => 'off'] : ['text' => $step['text']],
            'message' => $state === 'off' ? ['would' => 'skip', 'note' => 'is_off'] : ['text' => str_replace('{text}', $step['text'], $step['with'])],
            'start' => $was === 'on' ? ['would' => 'skip', 'note' => 'is_on'] : [],
            'stop' => $was === 'off' ? ['would' => 'skip', 'note' => 'is_off'] : ['ahead' => $ahead],
            'restart' => $state === 'off' ? ['would' => 'skip', 'note' => 'is_off'] : ['ahead' => $ahead],
            'backup' => self::backup($server, $step),
            'files' => self::files($server, $step),
            'web' => ['host' => self::reach($step['url']), 'method' => $step['method']],
            'mail' => ['name' => Letter::shortened(Letter::reader($server, $step, $maker) ?? throw new Refused('no_person'))],
            'wait' => ['seconds' => $step['seconds']],
            'rule' => self::other($server, $user, $step, $state, $depth, $now),
        };
    }

    /** @param array<string, mixed> $step @return array<string, mixed> */
    private static function backup(Server $server, array $step): array
    {
        $there = $server->backups()->where(fn ($query) => $query->whereNull('completed_at')->orWhere('is_successful', true));
        if ($server->backup_limit === 0) {
            return ['would' => 'fail', 'note' => 'backups_none'];
        }
        if ($server->backup_limit === null || $there->count() < $server->backup_limit) {
            return [];
        }
        $oldest = $step['room'] ? $there->where('is_locked', false)->oldest()->first() : null;

        return $oldest === null ? ['would' => 'fail', 'note' => 'backups_full'] : ['replaces' => $oldest->name];
    }

    /** @param array<string, mixed> $step @return array<string, mixed> */
    private static function files(Server $server, array $step): array
    {
        $old = Old::find($server, $step);

        return $old['files'] === [] ? ['would' => 'skip', 'note' => 'no_files'] : ['count' => count($old['files']), 'bytes' => array_sum(array_column($old['files'], 'size')), 'names' => array_slice(array_column($old['files'], 'name'), 0, 20)];
    }

    /** Only whether the address may be called; it is not called. */
    private static function reach(string $url): string
    {
        try {
            Outside::to($url);
        } catch (\RuntimeException) {
            throw new Refused('outside');
        }

        return Shape::host($url);
    }

    /** @param array<string, mixed> $step @return array<string, mixed> */
    private static function other(Server $server, User $user, array $step, ?string &$state, int $depth, ?array $now): array
    {
        $rule = Rule::query()->where('server_id', $server->id)->find($step['rule']);
        throw_if($rule === null, new Refused('rule'));
        throw_if($depth >= Begin::DEPTH, new Refused('deep'));
        if ((self::$inside += count(Shape::every($rule->steps))) > self::INSIDE) {
            return ['name' => $rule->name];
        }

        return ['name' => $rule->name, 'steps' => self::steps($server, $user, $rule->user(), $rule->steps, $state, $depth + 1, $now)];
    }
}
