<?php

declare(strict_types=1);

namespace Automation;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;

/** Something happened that a rule waits for: is it allowed, are its conditions met, and has nobody else begun with it? */
final class Begin
{
    /** How deep rules may run rules. */
    public const int DEPTH = 3;

    /**
     * What the nodes said, when a whole run asked them once: by the uuid of the server, a silent node's servers missing. Null: ask when needed.
     *
     * @var array<string, array{state: string}>|null
     */
    public static ?array $states = null;

    /** The moment a rule was due, for its hours of the day: the queue may come to it later. */
    public static ?CarbonImmutable $moment = null;

    /**
     * @param array<string, mixed> $why "heard", the whole line of the console, is kept encrypted with a step that asks for it, and only until the run ends
     * @param string $mark names the moment; the same rule never begins twice for the same one
     */
    public static function rule(Rule $rule, array $why, string $mark): ?Run
    {
        $server = $rule->server();
        if ($server === null || ! $rule->on) {
            return null;
        }
        $user = $rule->user();
        if ($user === null || ! self::may($user, $server, $rule)) {
            self::skipped($rule, $why, $mark, 'rights');
            $rule->rest('rights');

            return null;
        }
        $limit = $rule->only['limit'] ?? null;
        $chain = Loops::behind($server->id, $rule->kind, $rule->starts['minutes'] ?? 0);
        if ($chain !== []) {
            $why['chain'] = $chain;
        }
        $checks = [];
        $note = match (true) {
            Loops::round($chain, $rule->id) => 'loop',
            ! Allowed::open($server) => 'plan',
            $rule->kind === 'console' && in_array('console', Limits::withheld($server), true) => 'not_in_plan',
            $server->isSuspended() => 'suspended',
            $server->status !== null || $server->transfer !== null => 'busy',
            default => self::against($rule->only, $server, $rule, $checks),
        };
        if ($checks !== []) {
            $why['checks'] = $checks;
        }
        if ($note !== null) {
            $first = self::skipped($rule, $why, $mark, $note);
            if ($note === 'limit' && $limit['tell'] && $first) {
                Letter::limit($rule);
            }

            return null;
        }
        if ($rule->kind !== 'time' && Run::query()->where('rule_id', $rule->id)->where('status', '!=', 'skipped')->where('started_at', '>', now()->subHour())->count() >= Limits::often()) {
            self::skipped($rule, $why, $mark, 'often');
            $rule->rest('often');

            return null;
        }

        try {
            return self::now($rule, $server, $user, $why, $mark);
        } catch (Refused $problem) {
            self::skipped($rule, $why, $mark, $problem->getMessage());

            return null;
        }
    }

    /**
     * Without asking for the conditions: by hand, or from another rule.
     *
     * @param array<string, mixed> $why
     */
    public static function now(Rule $rule, Server $server, User $user, array $why, string $mark, int $depth = 0): ?Run
    {
        // Two rules must not switch the same server at the same time, and a rule not run beside itself.
        // By hand the right to run is asked again while it goes on, by itself the right to change rules. A rule that runs a rule passes its own on.
        $why['as'] ??= $why['type'] === 'hand' ? 'run' : 'manage';

        return self::locked("begin:$server->id", function () use ($rule, $server, $user, $why, $mark, $depth): ?Run {
            $power = Shape::powers($rule->steps);
            $others = Run::query()->where('server_id', $server->id)->where('status', 'running')->get();
            $steps = array_map(fn (array $step): array => isset($why['heard']) && str_contains(($step['text'] ?? '').($step['body'] ?? ''), '{line}') ? $step + ['heard' => $why['heard']] : $step, Shape::flat($rule->steps));
            $note = match (true) {
                $others->contains('rule_id', $rule->id) => 'still',
                // The rule that called this one waits for nothing any more, unless it switches the server itself.
                $power && $others->contains(fn (Run $run): bool => $run->power && $run->id !== ($why['run'] ?? null)) => 'other',
                default => null,
            };
            if ($note !== null) {
                self::skipped($rule, $why, $mark, $note);

                return null;
            }
            $now = now()->toImmutable();
            $added = Run::query()->insertOrIgnore((new Run([
                'server_id' => $server->id, 'rule_id' => $rule->id, 'user_id' => $user->id, 'user_name' => $user->username, 'mark' => $mark, 'status' => 'running', 'why' => array_diff_key($why, ['heard' => 0]),
                'steps' => $steps, 'step' => 0, 'turn' => 0, 'log' => [], 'data' => [], 'cancel' => false, 'power' => $power, 'depth' => $depth, 'wake_at' => $now, 'started_at' => $now,
            ]))->getAttributes());
            if ($added === 0) {
                return null;
            }
            $run = Run::query()->where('rule_id', $rule->id)->where('mark', $mark)->firstOrFail();
            Work::next($run);

            return $run;
        });
    }

    /**
     * Waits for its turn. When that takes too long there is a sentence instead of an error.
     *
     * @template T
     *
     * @param  callable(): T  $do
     * @return T
     */
    public static function locked(string $name, callable $do): mixed
    {
        $lock = Cache::lock("automation:$name", 20);
        try {
            $lock->block(10);
        } catch (LockTimeoutException) {
            throw new Refused('taken', 409);
        }
        try {
            return $do();
        } finally {
            $lock->release();
        }
    }

    /** The person may still change rules here and do everything this rule does. */
    public static function may(User $user, Server $server, Rule $rule): bool
    {
        return array_all(['ext.automation.manage', ...Shape::rights($rule->steps), ...Shape::sees($rule->starts), ...Cond::rights($rule->only['check'] ?? [])], fn (string $right): bool => $user->can($right, $server));
    }

    /** Which condition is not met. @param array<string, mixed> $only */
    public static function against(array $only, Server $server, ?Rule $rule, array &$checks = []): ?string
    {
        if (isset($only['zone']) && ! self::hour($only, self::$moment ?? now()->toImmutable())) {
            return 'hours';
        }
        if (isset($only['limit']) && $rule !== null && Run::query()->where('rule_id', $rule->id)->where('status', '!=', 'skipped')->where('started_at', '>', now()->subMinutes($only['limit']['minutes']))->count() >= $only['limit']['times']) {
            return 'limit';
        }
        if (isset($only['state'])) {
            try {
                if (self::$states !== null && ! isset(self::$states[$server->uuid])) {
                    return 'node';
                }
                $on = (self::$states[$server->uuid]['state'] ?? Node::state($server)) !== 'offline';
            } catch (\Throwable) {
                return 'node';
            }
            if ($on !== ($only['state'] === 'on')) {
                return $on ? 'on' : 'off';
            }
        }

        if (isset($only['check'])) {
            $now = null;
            if (Cond::needsNode($only['check'])) {
                try {
                    $now = self::$states !== null ? (self::$states[$server->uuid] ?? null) : Node::details($server);
                } catch (\Throwable) {
                    $now = null;
                }
            }
            $judged = Cond::judge($only['check'], $only['match'], $server, $rule?->user(), $now, self::$moment ?? now()->toImmutable());
            $checks = $judged['checks'];
            if ($judged['good'] !== true) {
                // A node that did not answer is named; otherwise something else could not be known.
                return $judged['good'] === false ? 'conditions' : ($now === null && Cond::needsNode($only['check']) ? 'node' : 'unsettled');
            }
        }

        return null;
    }

    /** From 22:00 to 06:00 goes over midnight and belongs to the day it begins on. @param array<string, mixed> $only */
    public static function hour(array $only, CarbonImmutable $now): bool
    {
        $here = $now->setTimezone($only['zone']);
        $time = $here->format('H:i');
        $day = (int) $here->format('w');
        if (isset($only['hours'])) {
            ['from' => $from, 'to' => $to] = $only['hours'];
            if ($from < $to ? $time < $from || $time >= $to : $time < $from && $time >= $to) {
                return false;
            }
            if ($from > $to && $time < $to) {
                $day = ($day + 6) % 7;
            }
        }

        return ! isset($only['days']) || in_array($day, $only['days'], true);
    }

    /**
     * Written down as well, or nobody would know why nothing happened. The same reason again within an hour only counts up.
     *
     * @param array<string, mixed> $why
     * @return bool whether it is the first time
     */
    public static function skipped(Rule $rule, array $why, string $mark, string $note): bool
    {
        $last = Run::query()->where('rule_id', $rule->id)->latest('id')->first();
        // What a person left out is one entry each, so that one of them can be taken back.
        if ($note !== 'left_out' && $last?->status === 'skipped' && $last->note === $note && $last->mark !== $mark && $last->finished_at?->gt(now()->subHour())) {
            $last->update(['data' => ['times' => ($last->data['times'] ?? 1) + 1], 'why' => array_diff_key($why, ['heard' => 0]), 'finished_at' => now()]);

            return false;
        }

        return Run::query()->insertOrIgnore((new Run([
            'server_id' => $rule->server_id, 'rule_id' => $rule->id, 'user_id' => $rule->user_id, 'user_name' => $rule->user_name, 'mark' => $mark, 'status' => 'skipped', 'why' => array_diff_key($why, ['heard' => 0]), 'steps' => [], 'step' => 0, 'turn' => 0,
            'log' => [], 'data' => [], 'note' => $note, 'cancel' => false, 'power' => false, 'depth' => 0, 'started_at' => now(), 'finished_at' => now(),
        ]))->getAttributes()) > 0;
    }
}
