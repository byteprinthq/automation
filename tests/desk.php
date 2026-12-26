<?php

// What the second test of 1.1 found: each of these failed before its repair.
// docker exec -u nginx <panel> php <here>/tests/desk.php   (Automation has to be installed; the first game server should be off).
// Everything is rolled back, the queue is not used and no game is asked.
declare(strict_types=1);

use Automation\Begin;
use Automation\Clock;
use Automation\Loops;
use Automation\Others;
use Automation\Rule;
use Automation\Run;
use Automation\Shape;
use Automation\Steps;
use Automation\Times;
use Automation\Work;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Pterodactyl\Models\Backup;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\Subuser;
use Pterodactyl\Models\User;

require __DIR__.'/stand.php';
config(['cache.default' => 'array', 'cache.limiter' => 'array']);
// The panel counts the requests of a person; here one asks more often than that.
foreach ([Illuminate\Routing\Middleware\ThrottleRequests::class, Illuminate\Routing\Middleware\ThrottleRequestsWithRedis::class] as $counts) {
    $app->bind($counts, fn () => new class
    {
        public function handle($request, $next)
        {
            return $next($request);
        }
    });
}

$server = Server::query()->whereNull('status')->orderBy('id')->firstOrFail();
$owner = $server->user;
$url = "/api/client/servers/$server->uuid/extensions/automation";
$wait = ['type' => 'wait', 'seconds' => 5];
$say = ['type' => 'message', 'text' => 'welcome', 'with' => 'say {text}'];
$body = fn (string $name, array $when, array $steps, array $only = []): array => ['name' => $name, 'when' => $when, 'only' => (object) $only, 'steps' => $steps];
$make = function (string $name, array $when, array $steps, array $only = [], ?User $who = null) use ($url, $owner, $body): Rule {
    [$code, $made] = ask($who ?? $owner, 'POST', "$url/rules", $body($name, $when, $steps, $only));
    $code === 201 || print("$name was not made: $code ".json_encode($made)."\n");

    return Rule::query()->findOrFail($made['id']);
};
/** Works the pieces of a run here; a wait is over at once. */
$work = function (Run $run, int $pieces = 20): Run {
    for ($i = 0; $i < $pieces && ($run = $run->fresh())->status === 'running'; $i++) {
        $data = ($run->steps[$run->step]['type'] ?? null) === 'wait' && isset($run->data['until']) ? ['until' => time() - 1] + $run->data : $run->data;
        $run->forceFill(['data' => $data, 'wake_at' => null, 'busy_at' => null])->save();
        (new Work($run->id, $run->turn))->handle(app(Steps::class));
    }

    return $run->fresh();
};
/** As if this much time had passed since every run. */
$later = function (int $seconds): void {
    foreach (Run::query()->get() as $run) {
        $run->forceFill(['log' => array_map(fn (array $one): array => ['from' => $one['from'] - $seconds] + (isset($one['to']) ? ['to' => $one['to'] - $seconds] : []) + $one, $run->log),
            'started_at' => $run->started_at->subSeconds($seconds), 'finished_at' => $run->finished_at?->subSeconds($seconds)])->save();
    }
};
/** A run that did this step and is over. */
$did = function (?Run $run, string $step): bool {
    $run?->forceFill(['status' => 'done', 'finished_at' => now(), 'log' => [['type' => $step, 'status' => 'done', 'from' => time(), 'to' => time(), 'at' => 0]]])->save();

    return $run !== null;
};
$helper = function (string $name, array $rights) use ($server): User {
    $user = User::query()->forceCreate(['uuid' => (string) Str::uuid(), 'username' => "autom-$name", 'email' => "autom-$name@example.test", 'name_first' => 'Test', 'name_last' => $name, 'password' => Str::random(60), 'language' => 'en', 'root_admin' => false]);
    Subuser::query()->forceCreate(['user_id' => $user->id, 'server_id' => $server->id, 'permissions' => ['websocket.connect', 'ext.automation.view', 'ext.automation.manage', 'ext.automation.run', ...$rights]]);

    return $user;
};
$nightly = ['type' => 'time', 'at' => ['kind' => 'daily', 'times' => ['04:00'], 'zone' => 'Europe/Vienna']];

DB::beginTransaction();
try {
    Bus::fake();
    Run::query()->delete();
    Rule::query()->delete();

    // Two runs left out, the first taken back: the second stays left out.
    $rule = $make('two left out', $nightly, [$wait]);
    [$one, $two, $three] = Times::several($nightly['at'], now()->toImmutable(), 3);
    ask($owner, 'POST', "$url/rules/$rule->id/skip");
    ask($owner, 'POST', "$url/rules/$rule->id/skip");
    [, $answer] = ask($owner, 'DELETE', "$url/rules/$rule->id/skip");
    is('the soonest runs after all', [$one->getTimestamp(), [$two->getTimestamp()]], [strtotime($answer['next']), array_map(strtotime(...), $answer['left_out'])]);
    // Its time comes a day early.
    $shift = $one->getTimestamp() - time() + 1;
    $fresh = $rule->fresh();
    $fresh->forceFill(['next_at' => now()->subSecond(), 'memory' => ['skipped' => [$two->getTimestamp()]]])->save();
    $next = (new ReflectionMethod(Clock::class, 'due'));
    Carbon\CarbonImmutable::setTestNow(Carbon\CarbonImmutable::createFromTimestamp($one->getTimestamp() + 2));
    Carbon\Carbon::setTestNow(Carbon\Carbon::createFromTimestamp($one->getTimestamp() + 2));
    $fresh->forceFill(['next_at' => $one])->save();
    $next->invoke(null, $rule->fresh());
    is('the one still left out is passed over', $three->getTimestamp(), $rule->fresh()->next_at->getTimestamp());
    Carbon\CarbonImmutable::setTestNow();
    Carbon\Carbon::setTestNow();
    Run::query()->delete();

    // Another name or another step does not bring back what was left out.
    $rule = $make('renamed', $nightly, [$wait]);
    ask($owner, 'POST', "$url/rules/$rule->id/skip");
    [, $answer] = ask($owner, 'PUT', "$url/rules/$rule->id", $body('renamed twice', $nightly, [$wait, $wait]));
    is('a new name leaves the run left out', [$two->getTimestamp(), 1], [strtotime($answer['next']), count($answer['left_out'])]);
    [, $answer] = ask($owner, 'PUT', "$url/rules/$rule->id", $body('another time', ['type' => 'time', 'at' => ['times' => ['05:00']] + $nightly['at']], [$wait]));
    is('another time begins anew', 0, count($answer['left_out']));

    // Players who join one after the other are no loop.
    $welcome = $make('welcome', ['type' => 'console', 'text' => 'joined the game'], [$say]);
    $ran = 0;
    foreach (range(1, 6) as $i) {
        $ran += (int) $did(Begin::rule($welcome->fresh(), ['type' => 'console', 'line' => 'joined the game'], "l:$i"), 'message');
        $later(70);
    }
    is('six players in seven minutes are all welcomed', 6, $ran);
    Run::query()->delete();
    $ran = 0;
    foreach (range(1, 8) as $i) {
        // Left out once: nothing writes the text again.
        if (! $did(Begin::rule($welcome->fresh(), ['type' => 'console', 'line' => 'joined the game'], "m:$i"), 'command')) {
            break;
        }
        $ran++;
        $later(20);
    }
    is('a rule whose own command writes the text ends', 3, $ran);
    Run::query()->delete();
    $welcome->delete();

    // Off for ten minutes: start. On: stop. For ever.
    $up = $make('up again', ['type' => 'offline', 'minutes' => 10], [['type' => 'start']]);
    $down = $make('down again', ['type' => 'on'], [['type' => 'stop', 'ahead' => 0]]);
    $ran = 0;
    foreach (range(1, 8) as $i) {
        if (! $did(Begin::rule($up->fresh(), ['type' => 'offline'], "f:$i"), 'start')) {
            break;
        }
        $ran++;
        $later(60);
        if (! $did(Begin::rule($down->fresh(), ['type' => 'on'], "o:$i"), 'stop')) {
            break;
        }
        $ran++;
        $later(660);
    }
    is('two rules that set each other off with ten minutes between', 6, $ran);
    Run::query()->delete();
    $up->delete();
    $down->delete();

    // Nine rules in a ring.
    $chain = [];
    for ($i = 0, $rounds = 0; $i < 90; $i++) {
        $id = $i % 9 + 1;
        if (Loops::round($chain, $id)) {
            break;
        }
        $rounds++;
        Run::query()->delete();
        $ring ??= $make('ring', ['type' => 'on'], [['type' => 'stop', 'ahead' => 0]]);
        Run::query()->insert((new Run(['server_id' => $server->id, 'rule_id' => $ring->id, 'user_id' => $owner->id, 'user_name' => 'x', 'mark' => "r:$i", 'status' => 'done', 'why' => ['type' => 'on', 'chain' => array_slice([...$chain, $id], 0, -1)], 'steps' => [], 'step' => 0, 'turn' => 0, 'log' => [['type' => 'stop', 'status' => 'done', 'from' => time(), 'to' => time()]], 'data' => [], 'cancel' => false, 'power' => true, 'depth' => 0, 'started_at' => now(), 'finished_at' => now()]))->getAttributes());
        $chain = [...array_slice(Loops::behind($server->id, 'off'), 0, -1), $id];
    }
    is('a ring of nine rules ends', 27, $rounds);
    Run::query()->delete();
    $ring->delete();

    // The right to see backups, for a condition that looks at them.
    $sees = $helper('sees', ['backup.read']);
    $blind = $helper('blind', []);
    $only = ['match' => 'all', 'check' => [['type' => 'backup', 'hours' => 24]]];
    is('not made without the right', [403, 'rights'], (function () use ($blind, $url, $body, $wait, $only): array {
        [$code, $answer] = ask($blind, 'POST', "$url/rules", $body('look', ['type' => 'hand'], [$wait], $only));

        return [$code, $answer['stop'] ?? null];
    })());
    $look = $make('look', $nightly, [$wait], $only, $sees);
    is('nor switched on', [403, 'rights'], (function () use ($blind, $url, $look): array {
        [$code, $answer] = ask($blind, 'PUT', "$url/rules/$look->id/on", ['on' => true]);

        return [$code, $answer['stop'] ?? null];
    })());
    Subuser::query()->where('user_id', $sees->id)->update(['permissions' => json_encode(['websocket.connect', 'ext.automation.view', 'ext.automation.manage'])]);
    Begin::rule($look->fresh(), ['type' => 'time'], 't:1');
    is('who loses it has a rule that rests', [false, 'rights'], array_values($look->fresh()->only(['on', 'note'])));
    Run::query()->delete();

    // A backup begins while the players are being warned.
    $restart = $make('restart', ['type' => 'hand'], [['type' => 'restart', 'ahead' => 5, 'text' => 'in {time}', 'with' => 'say {text}'], $wait]);
    $run = Begin::now($restart, $server, $owner, ['type' => 'hand'], 'h:1');
    $backup = Backup::query()->forceCreate(['server_id' => $server->id, 'uuid' => (string) Str::uuid(), 'name' => 'desk test', 'ignored_files' => [], 'disk' => 'wings', 'is_successful' => false, 'is_locked' => false, 'bytes' => 0]);
    $run->forceFill(['data' => ['until' => time() + 100, 'warned' => 300], 'log' => [['type' => 'restart', 'status' => 'running', 'from' => time(), 'at' => 0]]])->save();
    $run = $work($run, 1);
    is('it waits for the backup', 'backup', $run->log[0]['waited'] ?? null);
    // It took until after the time of the restart.
    $run->forceFill(['data' => ['until' => time() - 60, 'busy' => time() - 400] + $run->data, 'wake_at' => null])->save();
    $backup->delete();
    $steps = app(Steps::class);
    $ready = new ReflectionMethod(Steps::class, 'free');
    $ready->invoke(null, $run);
    is('the warning begins anew, and so does the patience', [], $run->data);
    Run::query()->delete();

    // The time of "wait until" runs while the node says nothing.
    $until = $make('until', ['type' => 'hand'], [['type' => 'await', 'match' => 'all', 'if' => [['type' => 'cpu', 'is' => 'over', 'percent' => 99]], 'minutes' => 5]]);
    $run = Begin::now($until, $server, $owner, ['type' => 'hand'], 'u:1');
    Http::fake(fn () => throw new Illuminate\Http\Client\ConnectionException('silent'));
    $run = $work($run, 1);
    is('the clock of a wait runs with a silent node', true, abs(($run->data['until'] ?? 0) - time() - 300) < 5);
    Run::query()->delete();

    // Two rules that count players: the first belongs to somebody who may not see them.
    is('who may not see the players does not hear how many there are', [Automation\Ping::knows($server), true], [Automation\Count::may($server, $blind), Automation\Count::may($server, $owner)]);

    // 1.0 would take a newer rule for "done" and go on: who runs one is stored as a newer one, however it came to it.
    $kinds = fn (Rule ...$all): array => array_map(fn (Rule $one): string => DB::table('automation_rules')->where('id', $one->id)->value('kind'), $all);
    $inner = $make('inner', ['type' => 'hand'], [$wait]);
    $middle = $make('middle', ['type' => 'hand'], [['type' => 'rule', 'rule' => $inner->id], $wait]);
    $outer = $make('outer', $nightly, [['type' => 'rule', 'rule' => $middle->id], $wait]);
    is('three rules of 1.0', ['hand', 'hand', 'time'], $kinds($inner, $middle, $outer));
    ask($owner, 'PUT', "$url/rules/$inner->id", $body('inner', ['type' => 'hand'], [$wait], $only));
    is('the inner one uses something new', ['newer', 'newer', 'newer'], $kinds($inner, $middle, $outer));
    is('and nothing else changed', [true, 'time', 2, true], [$outer->fresh()->on, $outer->fresh()->kind, count($outer->fresh()->steps), $outer->fresh()->next_at !== null]);
    ask($owner, 'PUT', "$url/rules/$inner->id", $body('inner', ['type' => 'hand'], [$wait]));
    is('and does not any more', ['hand', 'hand', 'time'], $kinds($inner, $middle, $outer));
    is('on as before', true, $outer->fresh()->on);

    // Work of the other extensions with a table of jobs.
    foreach (['arktl_jobs' => ['status', 'updated_at', false], 'palworld_jobs' => ['status', 'updated_at', false], 'terraria_changes' => ['state', 'beat', true], 'appsx_jobs' => ['state', 'touched', true]] as $table => [$state, $time, $unix]) {
        is("$table is asked", true, array_any(Others::WORK, fn (array $how): bool => $how[0] === $table && ($how['state'] ?? 'status') === $state && ($how['time'] ?? 'updated_at') === $time && ($how['unix'] ?? false) === $unix));
    }

    // Rules that call rules that call rules: a test run has an end.
    $last = $make('leaf', ['type' => 'hand'], array_fill(0, 15, $wait));
    foreach (['third', 'second'] as $name) {
        $last = $make($name, ['type' => 'hand'], array_fill(0, 15, ['type' => 'rule', 'rule' => $last->id]));
    }
    $from = microtime(true);
    [$code, $trial] = ask($owner, 'POST', "$url/trial", $body('first', ['type' => 'hand'], array_fill(0, 15, ['type' => 'rule', 'rule' => $last->id])));
    $count = 0;
    array_walk_recursive($trial, function (mixed $value, string|int $key) use (&$count): void {
        $count += $key === 'would' ? 1 : 0;
    });
    echo "a test run of rules in rules: $count steps, ", round(microtime(true) - $from, 1), " s\n";
    is('a test run stays small', [200, true], [$code, $count <= 200]);
} finally {
    DB::rollBack();
}
done();
