<?php

// What 1.1 added: conditions, branches, waiting, leaving a run out, loops, somebody else at work, and how a new rule looks to 1.0.
// docker exec <panel> php <here>/tests/more.php   (1.1 has to be installed; the first game server should be off).
// Everything is rolled back, the queue is not used: the pieces of a run are worked here.
declare(strict_types=1);

use Automation\Begin;
use Automation\Cond;
use Automation\Refused;
use Automation\Rule;
use Automation\Run;
use Automation\Shape;
use Automation\Steps;
use Automation\Work;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Pterodactyl\Models\Backup;
use Pterodactyl\Models\Server;

require __DIR__.'/stand.php';
// Counting of requests and locks stay in this process.
config(['cache.default' => 'array', 'cache.limiter' => 'array']);

$server = Server::query()->whereNull('status')->orderBy('id')->firstOrFail();
$owner = $server->user;
$url = "/api/client/servers/$server->uuid/extensions/automation";
$offline = ['type' => 'state', 'is' => 'off'];
$online = ['type' => 'state', 'is' => 'on'];
$wait = fn (int $seconds): array => ['type' => 'wait', 'seconds' => $seconds];
$hand = ['type' => 'hand'];
$body = fn (array $steps, array $only = [], array $when = ['type' => 'hand'], string $name = 'more test'): array => ['name' => $name, 'when' => $when, 'only' => (object) $only, 'steps' => $steps];
$refused = function (Closure $do): string {
    try {
        $do();

        return 'taken';
    } catch (Refused $no) {
        return $no->getMessage();
    }
};
/** Works a run until it ends or has nothing new to do. */
$work = function (Run $run, int $pieces = 20): Run {
    for ($i = 0; $i < $pieces && ($run = $run->fresh())->status === 'running'; $i++) {
        // The time of a "wait" is over.
        $data = ($run->steps[$run->step]['type'] ?? null) === 'wait' && isset($run->data['until']) ? ['until' => time() - 1] + $run->data : $run->data;
        $run->forceFill(['data' => $data, 'wake_at' => null, 'busy_at' => null])->save();
        (new Work($run->id, $run->turn))->handle(app(Steps::class));
    }

    return $run->fresh();
};

DB::beginTransaction();
try {
    Bus::fake();
    Run::query()->delete();
    Rule::query()->delete();

    // What is written down for "only if".
    $old = Shape::only(['match' => 'all', 'check' => [$offline, ['type' => 'days', 'days' => [1, 2], 'zone' => 'UTC']]]);
    is('a list that 1.0 understands is written as before', ['state' => 'off', 'days' => [1, 2], 'zone' => 'UTC'], $old);
    is('"any" stays a list', ['match', 'check'], array_keys(Shape::only(['match' => 'any', 'check' => [$offline, $online]])));
    is('nine conditions', 'conditions', $refused(fn () => Shape::only(['match' => 'any', 'check' => array_fill(0, 9, $offline)])));
    $branch = fn (array $if, array $then, array $else = []): array => ['type' => 'branch', 'match' => 'all', 'if' => $if, 'then' => $then, 'else' => $else];
    is('a branch in a branch', 'branch_deep', $refused(fn () => Shape::steps([$branch([$offline], [$branch([$offline], [$wait(5)])])])));
    is('a branch without a first side', 'branch_empty', $refused(fn () => Shape::steps([$branch([$offline], [])])));
    is('sixteen steps over both sides', 'taken', $refused(fn () => Shape::steps([$branch([$offline], array_fill(0, 7, $wait(5)), array_fill(0, 7, $wait(5)))])));
    is('too many over both sides', false, $refused(fn () => Shape::steps([$branch([$offline], array_fill(0, 8, $wait(5)), array_fill(0, 8, $wait(5)))])) === 'taken');
    is('flat', ['if', 'wait', 'jump', 'wait', 'wait'], array_column(Shape::flat(Shape::steps([$branch([$offline], [$wait(5)], [$wait(6)]), $wait(7)])), 'type'));

    // Yes, no and not known.
    is('all with one unknown', null, Cond::both([true, null], 'all'));
    is('all with a no', false, Cond::both([false, null], 'all'));
    is('any with a yes', true, Cond::both([true, null], 'any'));
    is('any with one unknown', null, Cond::both([false, null], 'any'));
    $at = fn (string $utc, string $from, string $to): ?bool => Cond::judge([['type' => 'hours', 'from' => $from, 'to' => $to, 'zone' => 'Europe/Vienna']], 'all', $server, $owner, null, CarbonImmutable::parse($utc, 'UTC'))['good'];
    is('hours in summer time', [true, false], [$at('2027-03-28 01:30', '03:00', '04:00'), $at('2027-03-28 00:30', '03:00', '04:00')]);
    is('the hour that comes twice', [true, true], [$at('2027-10-31 00:30', '02:00', '03:00'), $at('2027-10-31 01:30', '02:00', '03:00')]);
    $judged = fn (array $one, ?array $now): ?bool => Cond::judge([$one], 'all', $server, $owner, $now, now()->toImmutable())['good'];
    is('nobody on a silent node is not known', null, $judged(['type' => 'players', 'is' => 'none'], null));
    is('nobody on a server that is off', true, $judged(['type' => 'players', 'is' => 'none'], ['state' => 'offline', 'uptime' => 0, 'cpu' => 0.0, 'memory' => 0, 'disk' => 0]));
    is('players on a server that is starting are not known', null, $judged(['type' => 'players', 'is' => 'none'], ['state' => 'starting', 'uptime' => 0, 'cpu' => 0.0, 'memory' => 0, 'disk' => 0]));

    // A new rule as the panel keeps it, so that 1.0 runs nothing of it.
    [$code, $made] = ask($owner, 'POST', "$url/rules", $body([$branch([$offline], [$wait(5)], [$wait(6)]), $wait(7)]));
    is('a rule with a branch is saved', 201, $code);
    $rule = Rule::query()->where('name', 'more test')->firstOrFail();
    $row = DB::table('automation_rules')->where('id', $rule->id)->first();
    is('in the old columns there is nothing to run', ['newer', 0, [], 'hand'], [$row->kind, (int) $row->on, json_decode(decrypt($row->steps, false), true), json_decode($row->starts, true)['type']]);
    is('and it reads back as it was made', ['branch', 'wait'], array_column($rule->steps, 'type'));
    is('switched on', 200, ask($owner, 'PUT', "$url/rules/$rule->id/on", ['on' => true])[0]);
    $row = DB::table('automation_rules')->where('id', $rule->id)->first();
    is('on only for who understands it', [0, 1], [(int) $row->on, (int) $row->plus_on]);

    // Trying and running: the first side, then what follows the branch.
    [$code, $trial] = ask($owner, 'POST', "$url/trial", ['id' => $rule->id] + $body([$branch([$offline], [$wait(5)], [$wait(6)]), $wait(7)]));
    is('the trial takes the first side', [200, 'then', 'off'], [$code, $trial['steps'][0]['took'] ?? $trial, $trial['state'] ?? null]);
    is('nothing was run by trying', 0, Run::query()->count());
    $run = $work(Begin::now($rule->fresh(), $server, $owner, $hand, 'm:1'));
    is('it ran the first side and went on', ['done', ['branch', 'wait', 'wait'], [null, 5, 7]], [$run->status, array_column($run->log, 'type'), array_map(fn (array $one) => $one['seconds'] ?? null, $run->log)]);
    $rule->forceFill(['steps' => [$branch([$online], [$wait(5)], [$wait(6)]), $wait(7)]] )->save();
    $run = $work(Begin::now($rule->fresh(), $server, $owner, $hand, 'm:2'));
    is('the other side', ['done', 'else', [null, 6, 7]], [$run->status, $run->log[0]['took'], array_map(fn (array $one) => $one['seconds'] ?? null, $run->log)]);

    // Waiting until something holds.
    $await = fn (array $if, bool $on): array => ['type' => 'await', 'match' => 'all', 'if' => [$if], 'minutes' => 5, 'go_on' => $on];
    foreach ([[false, 'failed', 1], [true, 'done', 2]] as [$on, $status, $steps]) {
        $rule->forceFill(['steps' => Shape::steps([$await($online, $on), $wait(5)])])->save();
        $run = $work(Begin::now($rule->fresh(), $server, $owner, $hand, "a:$status"), 2);
        is("waiting goes on ($status)", ['running', 0], [$run->status, $run->step]);
        $run->forceFill(['data' => ['until' => time() - 1] + $run->data])->save();
        $run = $work($run);
        is("time is up ($status)", [$status, $steps, 'not_in_time'], [$run->status, count($run->log), $run->log[0]['note'] ?? $run->note]);
    }
    $rule->forceFill(['steps' => Shape::steps([$await($offline, false), $wait(5)])])->save();
    is('what holds already is not waited for', 'done', $work(Begin::now($rule->fresh(), $server, $owner, $hand, 'a:now'))->status);

    // Somebody else is at work on the server.
    $backup = Backup::query()->forceCreate(['server_id' => $server->id, 'uuid' => (string) Str::uuid(), 'name' => 'more test', 'ignored_files' => [], 'disk' => 'wings', 'is_successful' => false, 'is_locked' => false, 'bytes' => 0]);
    $rule->forceFill(['steps' => Shape::steps([['type' => 'command', 'text' => 'say hi']])])->save();
    $run = $work(Begin::now($rule->fresh(), $server, $owner, $hand, 'b:1'), 2);
    is('a command waits for a backup', ['running', 'backup'], [$run->status, $run->log[0]['waited'] ?? null]);
    $run->forceFill(['data' => ['busy' => time() - 1801] + $run->data])->save();
    $run = $work($run);
    is('and gives up after half an hour', ['failed', 'busy_other'], [$run->status, $run->log[0]['note'] ?? $run->note]);
    $backup->delete();

    // Leaving a run out.
    Run::query()->delete();
    $time = ['type' => 'time', 'at' => ['kind' => 'daily', 'times' => ['04:00'], 'zone' => 'Europe/Vienna']];
    ask($owner, 'POST', "$url/rules", $body([$wait(5)], when: $time, name: 'nightly test'));
    $nightly = Rule::query()->where('name', 'nightly test')->firstOrFail();
    ask($owner, 'PUT', "$url/rules/$nightly->id/on", ['on' => true]);
    $first = $nightly->fresh()->next_at;
    is('leave the next one out', 200, ask($owner, 'POST', "$url/rules/$nightly->id/skip")[0]);
    is('the one after it is next', 1, (int) round($first->diffInDays($nightly->fresh()->next_at)));
    is('it says so', 'left_out', Run::query()->where('rule_id', $nightly->id)->value('note'));
    for ($i = 0; $i < 4; $i++) {
        ask($owner, 'POST', "$url/rules/$nightly->id/skip");
    }
    is('not more than five', 'many_left', ask($owner, 'POST', "$url/rules/$nightly->id/skip")[1]['stop'] ?? null);
    is('run it after all', 200, ask($owner, 'DELETE', "$url/rules/$nightly->id/skip")[0]);
    is('one fewer is left out', 4, Run::query()->where('rule_id', $nightly->id)->count());
    is('a rule by hand has no next run', 'no_next', ask($owner, 'POST', "$url/rules/$rule->id/skip")[1]['stop'] ?? null);

    // A rule that keeps setting itself off.
    Run::query()->delete();
    ask($owner, 'POST', "$url/rules", $body([['type' => 'start']], when: ['type' => 'off'], name: 'loop test'));
    $loop = Rule::query()->where('name', 'loop test')->firstOrFail();
    $loop->forceFill(['on' => true])->save();
    $ran = 0;
    foreach (range(1, 8) as $i) {
        $begun = Begin::rule($loop->fresh(), ['type' => 'off'], "l:$i");
        if ($begun === null) {
            break;
        }
        $ran++;
        // As if it had started the server, which stops again.
        $begun->forceFill(['status' => 'done', 'finished_at' => now(), 'log' => [['type' => 'stop', 'status' => 'done', 'to' => time()]]])->save();
    }
    is('left out after a few rounds', [3, 'loop'], [$ran, Run::query()->where('rule_id', $loop->id)->where('status', 'skipped')->value('note')]);

    // By hand not without end either: a program could press "Run now" for ever.
    Run::query()->delete();
    $rule->forceFill(['steps' => Shape::steps([$wait(5)])])->save();
    $codes = [];
    for ($i = 0; $i < 70; $i++) {
        [$code, $answer] = ask($owner, 'POST', "$url/rules/$rule->id/run");
        Run::query()->where('status', 'running')->update(['status' => 'done', 'finished_at' => now()]);
        if ($code >= 300) {
            $codes = [$code, $answer['stop'] ?? null];
            break;
        }
    }
    is('"Run now" ends at the most of an hour', [429, 'often_hand', Automation\Limits::often()], [...$codes, $i]);

    // Two hundred new rules due in the same minute.
    Run::query()->delete();
    Rule::query()->delete();
    foreach (range(1, 200) as $i) {
        Rule::query()->forceCreate(['server_id' => $server->id, 'name' => "many $i", 'on' => true, 'kind' => 'time', 'starts' => $time, 'next_at' => now()->subSeconds(5),
            'only' => ['match' => 'any', 'check' => [$offline, $online]], 'steps' => Shape::steps([$wait(5)]), 'user_id' => $owner->id, 'user_name' => $owner->username]);
    }
    $from = microtime(true);
    Automation\Clock::tick();
    $took = microtime(true) - $from;
    echo '200 rules due at once: ', round($took, 1), " s\n";
    is('all of two hundred were begun', 200, Run::query()->count());
    is('within the minute', true, $took < 50);
    Automation\Clock::tick();
    is('and none twice', 200, Run::query()->count());
} finally {
    DB::rollBack();
}
done();
