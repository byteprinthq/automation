<?php

declare(strict_types=1);

namespace Automation;

use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;

/** What a rule would do now, step by step, without doing it. Only questions are asked. */
final class Trial
{
    /**
     * @param array{starts: array<string, mixed>, only: array<string, mixed>, steps: list<array<string, mixed>>} $rule
     * @return array{state: string|null, only: list<array{what: string, good: bool}>, steps: list<array<string, mixed>>}
     */
    public static function of(Server $server, User $user, ?User $maker, array $rule, ?Rule $saved): array
    {
        try {
            $state = Node::state($server) === 'offline' ? 'off' : 'on';
        } catch (\Throwable) {
            $state = null;
        }
        $only = [];
        foreach (['state', 'hours', 'days', 'limit'] as $what) {
            if (isset($rule['only'][$what])) {
                $only[] = ['what' => $what, 'good' => $what === 'state' ? $state === $rule['only']['state'] : Begin::against(array_intersect_key($rule['only'], array_flip($what === 'limit' ? ['limit'] : [$what, 'zone'])), $server, $saved) === null];
            }
        }

        return ['state' => $state, 'only' => $only, 'steps' => self::steps($server, $user, $maker, $rule['steps'], $state, 0)];
    }

    /** @param list<array<string, mixed>> $steps @return list<array<string, mixed>> */
    private static function steps(Server $server, User $user, ?User $maker, array $steps, ?string &$state, int $depth): array
    {
        $all = [];
        foreach ($steps as $step) {
            $missing = array_values(array_filter(Shape::rights([$step]), fn (string $right): bool => ! $user->can($right, $server)));
            $one = ['type' => $step['type'], 'would' => 'do'];
            $about = [];
            if ($missing !== []) {
                $about = ['would' => 'fail', 'note' => 'rights'];
            } elseif (! Limits::allows($step['type'])) {
                $about = ['would' => 'fail', 'note' => 'action'];
            } elseif ($state === null && ! in_array($step['type'], ['web', 'mail', 'wait', 'rule'], true)) {
                $about = ['would' => 'fail', 'note' => 'node'];
            } else {
                try {
                    $about = self::step($server, $user, $maker, $step, $state, $depth);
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
    private static function step(Server $server, User $user, ?User $maker, array $step, ?string &$state, int $depth): array
    {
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
            'rule' => self::other($server, $user, $step, $state, $depth),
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
    private static function other(Server $server, User $user, array $step, ?string &$state, int $depth): array
    {
        $rule = Rule::query()->where('server_id', $server->id)->find($step['rule']);
        throw_if($rule === null, new Refused('rule'));
        throw_if($depth >= Begin::DEPTH, new Refused('deep'));

        return ['name' => $rule->name, 'steps' => self::steps($server, $user, $rule->user(), $rule->steps, $state, $depth + 1)];
    }
}
