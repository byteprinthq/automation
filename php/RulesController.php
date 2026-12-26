<?php

declare(strict_types=1);

namespace Automation;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Models\Server;

/** Every action asks for its own right first. */
final class RulesController
{
    public function index(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'view');
        $rules = Rule::query()->where('server_id', $server->id)->orderBy('id')->get();
        $last = Run::query()->whereIn('id', Run::query()->whereIn('rule_id', $rules->modelKeys())->groupBy('rule_id')->selectRaw('max(id)'))->get()->keyBy('rule_id');
        $manages = $request->user()->can('ext.automation.manage', $server);
        $gap = Watched::query()->find($server->id)?->gap_at;

        return new JsonResponse([
            'rules' => $rules->map(fn (Rule $rule): array => $rule->shown(false) + ['mine' => $rule->user_id === $request->user()->id, 'last' => $last->get($rule->id)?->shown()]),
            'limits' => Limits::shown($server),
            'bot' => Bots::present(),
            'rights' => array_values(array_filter(['control.console', 'control.start', 'control.stop', 'control.restart', 'backup.create', 'backup.delete', 'backup.read', 'file.read', 'file.delete', 'websocket.connect', 'schedule.read'], fn (string $right): bool => $request->user()->can($right, $server))),
            'knows' => ['chat' => Listen::knows($server), 'players' => Count::knows($server), 'memory' => $server->memory > 0, 'disk' => $server->disk > 0, 'cpu' => $server->cpu > 0],
            'missed_lines' => $gap?->gt(now()->subDay()) ? $gap->toAtomString() : null,
        ]);
    }

    /** The whole rule, for changing it: addresses can be as good as a password, so the list has only their host. */
    public function show(Request $request, Server $server, int $rule): JsonResponse
    {
        $this->may($request, $server, 'manage');

        return new JsonResponse($this->find($server, $rule)->shown(true));
    }

    public function store(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'manage');
        $rule = $this->save($request, $server, new Rule(['server_id' => $server->id]));

        return new JsonResponse($rule->shown(false), 201);
    }

    public function update(Request $request, Server $server, int $rule): JsonResponse
    {
        $this->may($request, $server, 'manage');

        return new JsonResponse($this->save($request, $server, $this->find($server, $rule))->shown(false));
    }

    public function turn(Request $request, Server $server, int $rule): JsonResponse
    {
        $this->may($request, $server, 'manage');
        $found = $this->find($server, $rule);
        $on = $request->boolean('on');
        if ($on) {
            // Whoever switches it on is the one it acts for from now on.
            $this->allowed($request, $server, $found->starts, $found->only, $found->steps);
            $found->fill(['user_id' => $request->user()->id, 'user_name' => $request->user()->username, 'note' => null, 'memory' => self::kept($found)]);
        }
        $found->on = $on;
        $found->plan();
        $found->save();
        Activity::event('server:automation.'.($on ? 'on' : 'off'))->subject($server)->property('name', $found->name)->log();

        return new JsonResponse($found->shown(false));
    }

    public function destroy(Request $request, Server $server, int $rule): JsonResponse
    {
        $this->may($request, $server, 'manage');
        $found = $this->find($server, $rule);
        $callers = Rule::query()->where('server_id', $server->id)->get()->filter(fn (Rule $other): bool => array_any(Shape::every($other->steps), fn (array $step): bool => $step['type'] === 'rule' && $step['rule'] === $found->id));
        throw_if($callers->isNotEmpty(), new Refused('used', 409, ['name' => $callers->pluck('name')->join(', ')]));
        $found->delete();
        Activity::event('server:automation.delete')->subject($server)->property('name', $found->name)->log();

        return new JsonResponse(status: 204);
    }

    public function run(Request $request, Server $server, int $rule): JsonResponse
    {
        $this->may($request, $server, 'run');
        $found = $this->find($server, $rule);
        $this->ready($server);
        $missing = array_values(array_filter(Shape::rights($found->steps), fn (string $right): bool => ! $request->user()->can($right, $server)));
        throw_if($missing !== [], new Refused('rights', 403, ['right' => $missing[0] ?? '']));
        // A program that hears of what happened and presses "Run now" for it would otherwise go round for ever.
        throw_if(Run::query()->where('rule_id', $found->id)->where('status', '!=', 'skipped')->where('started_at', '>', now()->subHour())->count() >= Limits::often(), new Refused('often_hand', 429, ['count' => Limits::often()]));
        $run = Begin::now($found, $server, $request->user(), ['type' => 'hand'], 'h:'.now()->getTimestampMs().':'.$request->user()->id);
        throw_if($run === null, new Refused('running', 409));
        Activity::event('server:automation.run')->subject($server)->property('name', $found->name)->log();

        return new JsonResponse($run->shown(), 202);
    }

    public function runs(Request $request, Server $server, int $rule): JsonResponse
    {
        $this->may($request, $server, 'view');
        $found = $this->find($server, $rule);
        $before = $request->integer('before');
        $runs = Run::query()->where('rule_id', $found->id)->when($before > 0, fn ($query) => $query->where('id', '<', $before))->latest('id')->limit(21)->get();

        return new JsonResponse(['runs' => $runs->take(20)->map->shown()->values(), 'more' => $runs->count() > 20]);
    }

    public function cancel(Request $request, Server $server, int $run): JsonResponse
    {
        $this->may($request, $server, 'run');
        $found = Run::query()->where('server_id', $server->id)->findOrFail($run);
        if ($found->status === 'running') {
            Run::query()->whereKey($found->id)->update(['cancel' => true]);
            // It may be waiting for hours; nobody has to wait for that. Its number stays, so the later piece finds nothing to do.
            $over = Run::query()->whereKey($found->id)->where('status', 'running')->whereNull('busy_at')->update(['turn' => $found->turn + 1, 'wake_at' => now()]);
            $over === 0 || Work::next($found->refresh());
            Activity::event('server:automation.cancel')->subject($server)->property('name', (string) Rule::query()->whereKey($found->rule_id)->value('name'))->log();
        }

        return new JsonResponse(status: 202);
    }

    /** Leaves out the next run of a rule with a time. The time moves on, so that 1.0.3 would keep to it as well. */
    public function skip(Request $request, Server $server, int $rule): JsonResponse
    {
        $this->may($request, $server, 'manage');

        return Begin::locked("skip:$server->id", function () use ($request, $server, $rule): JsonResponse {
            $found = $this->find($server, $rule);
            $this->allowed($request, $server, $found->starts, $found->only, $found->steps);
            throw_unless($found->on && $found->kind === 'time' && $found->next_at !== null, new Refused('no_next', 409));
            $left = $found->leftOut();
            throw_if(count($left) >= 5, new Refused('many_left', 409));
            $at = $found->next_at->getTimestamp();
            $found->memory = ['skipped' => [...$left, $at]] + $found->memory;
            $found->next_at = $found->following($found->next_at);
            $found->save();
            Begin::skipped($found, ['type' => 'time', 'at' => date(DATE_ATOM, $at), 'by' => $request->user()->username], "k:$at", 'left_out');
            Activity::event('server:automation.skip')->subject($server)->property('name', $found->name)->log();

            return new JsonResponse($found->shown(false));
        });
    }

    /** The soonest of those that were left out runs after all; the others stay left out. */
    public function unskip(Request $request, Server $server, int $rule): JsonResponse
    {
        $this->may($request, $server, 'manage');

        return Begin::locked("skip:$server->id", function () use ($request, $server, $rule): JsonResponse {
            $found = $this->find($server, $rule);
            $this->allowed($request, $server, $found->starts, $found->only, $found->steps);
            $left = $found->leftOut();
            throw_unless($found->on && $left !== [], new Refused('no_next', 409));
            $at = array_shift($left);
            $found->memory = ['skipped' => $left] + $found->memory;
            $found->next_at = (new \DateTimeImmutable)->setTimestamp($at);
            $found->save();
            Run::query()->where('rule_id', $found->id)->where('mark', "k:$at")->delete();
            Activity::event('server:automation.unskip')->subject($server)->property('name', $found->name)->log();

            return new JsonResponse($found->shown(false));
        });
    }

    /** The next five times. */
    public function times(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'view');
        $at = Shape::at((array) $request->input('at'));

        return new JsonResponse(['times' => array_map(fn (\DateTimeImmutable $one): string => $one->format(DATE_ATOM), Times::several($at, now()->toImmutable(), 5))]);
    }

    public function files(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'manage');
        $this->ready($server);
        // Who may not delete here is not told what would be deleted.
        abort_unless(array_all(['file.read', 'file.delete'], fn (string $right): bool => $request->user()->can($right, $server)), 403);

        return new JsonResponse(Old::find($server, Shape::step(['type' => 'files'] + (array) $request->input('step'))));
    }

    public function trial(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'manage');
        $this->ready($server);
        throw_unless(RateLimiter::attempt("automation:trial:$server->id", 30, fn (): bool => true), new Refused('slow', 429));
        $id = $request->integer('id');
        $kept = $id ? $this->find($server, $id) : null;
        // Only a number: the rule as it is saved, since the list does not have its addresses.
        $asked = $kept !== null && ! $request->has('steps');
        $rule = $asked ? ['name' => $kept->name, 'starts' => $kept->starts, 'only' => $kept->only, 'steps' => $kept->steps] : $this->read($request);
        if (! $asked) {
            $this->planned($server, $rule, $kept);
        }
        Shape::chain($server, $kept?->id, $rule['steps']);
        // What a condition sees is said, so only to whoever may see it.
        foreach (Cond::rights($rule['only']['check'] ?? []) as $right) {
            throw_unless($request->user()->can($right, $server), new Refused('rights', 403, ['right' => $right]));
        }

        return new JsonResponse(Trial::of($server, $request->user(), $asked ? $kept->user() : $request->user(), $rule, $kept));
    }

    /** Whether the number of players can be known here, asked now. */
    public function players(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'view');

        return new JsonResponse(['players' => Cache::remember("automation:players:$server->id:{$request->user()->id}", 20, fn (): array => [Count::players($server, $request->user())])[0]]);
    }

    /** Rules as a file: other rules are named by their place in it. */
    public function export(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'manage');
        $rules = Rule::query()->where('server_id', $server->id)->orderBy('id')->get()->values();
        $places = $rules->mapWithKeys(fn (Rule $rule, int $place): array => [$rule->id => $place + 1]);
        Activity::event('server:automation.export')->subject($server)->property('count', $rules->count())->log();

        return new JsonResponse(['format' => 'byteprint-automation', 'version' => 1, 'rules' => $rules->map(fn (Rule $rule): array => ['name' => $rule->name, 'when' => $rule->starts, 'only' => (object) $rule->only,
            'steps' => Shape::each($rule->steps, fn (array $step): array => $step['type'] === 'rule' ? ['rule' => $places[$step['rule']] ?? 0] + $step : $step)])]);
    }

    /** From a file, or from the panel's schedules. All or none; and all of them switched off, so that a person looks first. */
    public function import(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'manage');
        $in = $request->input('rules');
        throw_unless(is_array($in) && array_is_list($in) && $in !== [] && count($in) <= 200 && in_array($request->input('version', 1), [1], true), new Refused('file'));
        $made = Begin::locked("save:$server->id", function () use ($request, $server, $in): array {
            throw_if(Rule::query()->where('server_id', $server->id)->count() + count($in) > Limits::rulesFor($server), new Refused('full', 409, ['count' => Limits::rulesFor($server)]));

            return Rule::query()->getConnection()->transaction(function () use ($request, $server, $in): array {
                $made = [];
                $links = [];
                foreach ($in as $place => $one) {
                    try {
                        $one = $this->shape(is_array($one) ? $one : []);
                        $this->allowed($request, $server, $one['starts'], $one['only'], $one['steps']);
                        $this->planned($server, $one, null);
                    } catch (Refused $problem) {
                        throw new Refused($problem->getMessage(), $problem->status, $problem->about + ['rule' => $place]);
                    }
                    $rule = new Rule($one + ['server_id' => $server->id, 'user_id' => $request->user()->id, 'user_name' => $request->user()->username, 'on' => false, 'kind' => $one['starts']['type']]);
                    $rule->save();
                    $made[$place + 1] = $rule;
                }
                foreach ($made as $place => $rule) {
                    if (array_any(Shape::every($rule->steps), fn (array $step): bool => $step['type'] === 'rule')) {
                        $rule->steps = Shape::each($rule->steps, function (array $step) use ($made, $place): array {
                            if ($step['type'] === 'rule') {
                                $step['rule'] = ($made[$step['rule']] ?? throw new Refused('rule', 422, ['rule' => $place - 1]))->id;
                            }

                            return $step;
                        });
                        $rule->save();
                        $links[] = $rule;
                    }
                }
                foreach ($links as $rule) {
                    Shape::chain($server, $rule->id, $rule->steps);
                }

                return array_values($made);
            });
        });
        Activity::event('server:automation.import')->subject($server)->property('count', count($made))->log();

        return new JsonResponse(['rules' => array_map(fn (Rule $rule): array => $rule->shown(false), $made)], 201);
    }

    public function schedules(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'manage');
        abort_unless($request->user()->can('schedule.read', $server), 403);

        return new JsonResponse(['schedules' => Copy::of($server), 'zone' => config('app.timezone', 'UTC')]);
    }

    private function save(Request $request, Server $server, Rule $rule): Rule
    {
        $new = ! $rule->exists;
        $in = $this->read($request);
        $this->allowed($request, $server, $in['starts'], $in['only'], $in['steps']);
        $this->planned($server, $in, $new ? null : $rule);
        Begin::locked("save:$server->id", function () use ($request, $server, $rule, $in, $new): void {
            throw_if($new && Rule::query()->where('server_id', $server->id)->count() >= Limits::rulesFor($server), new Refused('full', 409, ['count' => Limits::rulesFor($server)]));
            Shape::chain($server, $rule->id, $in['steps']);
            // Another name or step does not bring back a run that was left out; another time does.
            $kept = ! $new && $rule->kind === 'time' && $rule->starts == $in['starts'] ? self::kept($rule) : [];
            $rule->fill($in + ['kind' => $in['starts']['type'], 'on' => $request->boolean('on', true), 'user_id' => $request->user()->id, 'user_name' => $request->user()->username, 'note' => null, 'memory' => $kept]);
            $rule->plan();
            $rule->save();
        });
        Activity::event('server:automation.'.($new ? 'create' : 'update'))->subject($server)->property('name', $rule->name)->log();

        return $rule;
    }

    /** @return array{name: string, starts: array<string, mixed>, only: array<string, mixed>, steps: list<array<string, mixed>>} */
    private function read(Request $request): array
    {
        return $this->shape($request->only(['name', 'when', 'only', 'steps']));
    }

    /** @param array<array-key, mixed> $in @return array{name: string, starts: array<string, mixed>, only: array<string, mixed>, steps: list<array<string, mixed>>} */
    private function shape(array $in): array
    {
        $name = is_string($in['name'] ?? null) ? trim((string) preg_replace('/[\x00-\x1f\x7f]+/', ' ', $in['name'])) : '';
        throw_if($name === '' || mb_strlen($name) > 80, new Refused('name'));

        return ['name' => $name, 'starts' => Shape::starts((array) ($in['when'] ?? [])), 'only' => Shape::only((array) ($in['only'] ?? [])), 'steps' => Shape::steps((array) ($in['steps'] ?? []))];
    }

    /** What a rule remembers when it begins anew: only the runs that were left out. @return array<string, mixed> */
    private static function kept(Rule $rule): array
    {
        $left = $rule->leftOut();

        return $left === [] ? [] : ['skipped' => $left];
    }

    /** Nobody lets a rule do what they may not do themselves. @param array<string, mixed> $starts @param array<string, mixed> $only @param list<array<string, mixed>> $steps */
    private function allowed(Request $request, Server $server, array $starts, array $only, array $steps): void
    {
        foreach ([...Shape::rights($steps), ...Shape::sees($starts), ...Cond::rights($only['check'] ?? [])] as $right) {
            throw_unless($request->user()->can($right, $server), new Refused('rights', 403, ['right' => $right]));
        }
    }

    /** What the server's plan leaves out cannot be added; a rule that has it already keeps it. @param array<string, mixed> $in */
    private function planned(Server $server, array $in, ?Rule $kept): void
    {
        $withheld = Limits::withheld($server);
        throw_if($in['starts']['type'] === 'console' && in_array('console', $withheld, true) && $kept?->kind !== 'console', new Refused('plan_console', 403));
        $had = array_column(Shape::every($kept?->steps ?? []), 'type');
        foreach ($in['steps'] as $place => $step) {
            foreach (Shape::every([$step]) as $one) {
                throw_if(in_array($one['type'], $withheld, true) && ! in_array($one['type'], $had, true), new Refused('plan_action', 403, ['step' => $place]));
            }
        }
    }

    private function find(Server $server, int $rule): Rule
    {
        return Rule::query()->where('server_id', $server->id)->findOrFail($rule);
    }

    private function ready(Server $server): void
    {
        throw_if($server->status !== null || $server->transfer !== null, new Refused($server->isSuspended() ? 'suspended' : 'busy', 409));
    }

    private function may(Request $request, Server $server, string $right): void
    {
        abort_unless($request->user()->can("ext.automation.$right", $server), 403);
    }
}
