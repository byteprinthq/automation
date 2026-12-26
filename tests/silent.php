<?php

// A node that takes the line and never answers, beside a healthy one: the rules of the healthy one run on their minute.
// docker exec <panel> php <here>/tests/silent.php   (the extension has to be installed). Everything is rolled back, the queue is not used.
declare(strict_types=1);

use Automation\Clock;
use Automation\Eyes;
use Automation\Rule;
use Automation\Run;
use Automation\Ticking;
use Illuminate\Bus\UniqueLock;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Pterodactyl\Models\Server;

require __DIR__.'/stand.php';

// The silent node: the line is taken by the system, and nobody ever picks it up.
$silence = stream_socket_server('tcp://127.0.0.1:47999');
$healthy = Server::query()->whereNull('status')->orderBy('id')->firstOrFail();
$took = function (Closure $do): float {
    $from = microtime(true);
    $do();

    return round(microtime(true) - $from, 2);
};
$begun = [];
DB::listen(function ($query) use (&$begun): void {
    if (str_contains($query->sql, 'insert') && str_contains($query->sql, 'automation_runs')) {
        $begun[] = [microtime(true), $query->bindings];
    }
});

DB::beginTransaction();
$node = $healthy->node->replicate();
$node->forceFill(['uuid' => (string) Str::uuid(), 'daemon_token_id' => Str::random(16), 'name' => 'silent test', 'fqdn' => '127.0.0.1', 'scheme' => 'http', 'daemonListen' => 47999, 'behind_proxy' => false])->save();
try {
    Bus::fake();
    Run::query()->delete();
    Rule::query()->delete();
    $mute = $healthy->replicate();
    $short = Str::lower(Str::random(8));
    $mute->forceFill(['uuid' => (string) Str::uuid(), 'uuidShort' => $short, 'external_id' => null, 'name' => 'on the silent node', 'node_id' => $node->id,
        'allocation_id' => Pterodactyl\Models\Allocation::query()->forceCreate(['node_id' => $node->id, 'ip' => '127.0.0.1', 'port' => 47998])->id])->save();
    $time = ['type' => 'time', 'at' => ['kind' => 'minutes', 'every' => 5, 'zone' => 'UTC']];
    $rule = fn (Server $server, array $only, int $ago, string $kind = 'time') => Rule::query()->forceCreate(['server_id' => $server->id, 'name' => "silent test $ago", 'on' => true, 'kind' => $kind,
        'next_at' => $kind === 'time' ? now()->subSeconds($ago) : null, 'starts' => $kind === 'time' ? $time : ['type' => $kind], 'only' => $only, 'steps' => [], 'user_id' => $server->owner_id, 'user_name' => 'silent']);
    // Ten on the silent node, due first; then two on the healthy one.
    $lost = array_map(fn (int $n) => $rule($mute, ['state' => 'on'], 100 - $n), range(1, 10));
    $plain = $rule($healthy, [], 5);
    $asks = $rule($healthy, ['state' => 'off'], 4);
    $watches = $rule($mute, [], 0, 'crash');
    // What 1.1 added asks the node, too: a list of conditions.
    $listed = $rule($mute, ['match' => 'any', 'check' => [['type' => 'cpu', 'is' => 'over', 'percent' => 1], ['type' => 'state', 'is' => 'off']]], 60);

    $queued = class_exists(Ticking::class);
    $planner = 0.0;
    if ($queued) {
        app(UniqueLock::class, ['cache' => app('cache.store')])->release(new Ticking());
        $schedule = new Illuminate\Console\Scheduling\Schedule();
        app(Pterodactyl\Services\Extensions\ExtensionConsoleRegistry::class)->schedule($schedule);
        $event = collect($schedule->events())->first(fn ($event): bool => $event->description === 'automation:clock');
        $planner = $took(function () use ($event): void {
            $event->run(app());
            $event->run(app());
        });
        is('the planner only hands on', true, $planner < 1);
        is('handed to the queue, once', 1, Bus::dispatched(Ticking::class)->count());
        is('nothing has run inside the planner', 0, Run::query()->count());
    }
    $from = microtime(true);
    $tick = $took(fn () => Clock::tick(microtime(true) + 30));
    // Seconds after the start at which the run of a rule was written.
    $at = function (Rule $rule) use (&$begun, $from): ?float {
        foreach ($begun as [$when, $bindings]) {
            if (in_array($rule->id, $bindings, true)) {
                return round($when - $from, 2);
            }
        }

        return null;
    };
    $first = $at($plain);
    $second = $at($asks);
    $planner = $queued ? $planner : $tick;
    echo "planner {$planner} s, the whole tick {$tick} s, healthy rule after {$first} s, healthy rule that asks its node after {$second} s\n";
    is('the healthy rule runs at once', true, $first !== null && $first < 1);
    is('the healthy rule that asks runs after one question to each node', true, $second !== null && $second < 9);
    is('one silent node with ten rules costs one question', true, $tick < 9);
    is('its rules say why', array_fill(0, 10, 'node'), array_map(fn (Rule $one): ?string => Run::query()->where('rule_id', $one->id)->value('note'), $lost));
    is('a list of conditions waits for no silent node either', 'node', Run::query()->where('rule_id', $listed->id)->value('note'));
    is('their time moved on', 0, Rule::query()->whereIn('id', array_column($lost, 'id'))->where('next_at', '<=', now())->count());
    $rows = Run::query()->count();
    Clock::tick();
    is('a second look begins nothing twice', $rows, Run::query()->count());
    // The next minute the node is not asked at all.
    $lost[0]->forceFill(['next_at' => now()->subSecond()])->save();
    is('a silent node is left out for a while', true, $took(fn () => Clock::tick()) < 1);
    $look = $took(fn () => Eyes::look(microtime(true) + 20));
    echo "look at the servers with the silent node left out: {$look} s\n";
    is('the look does not wait for it either', true, $look < 4);
    Cache::forget("automation:silent:$node->id");
    $look = $took(fn () => Eyes::look(microtime(true) + 20));
    echo "look at the servers asking the silent node: {$look} s\n";
    is('asked again, it costs one short wait', true, $look < 8);

    // Its hours are those of the minute it was due, however late the queue comes to it.
    $now = now()->toImmutable();
    $night = $rule($healthy, ['zone' => 'UTC', 'hours' => ['from' => $now->subMinutes(5)->format('H:i'), 'to' => $now->subMinutes(2)->format('H:i')]], 180);
    Clock::tick();
    is('due inside its hours, looked at after them', 'running', Run::query()->where('rule_id', $night->id)->value('status'));
    // The queue stood still for long: as after a standstill, left out and told.
    $old = $rule($healthy, [], 700);
    Clock::tick();
    is('a time that passed long ago is left out', 'missed', Run::query()->where('rule_id', $old->id)->value('note'));
} finally {
    DB::rollBack();
    Cache::forget("automation:silent:$node->id");
    fclose($silence);
}
done();
