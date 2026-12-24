<?php

// Everything through the real panel, its worker, its scheduler and a real node, on a server of its own that is deleted again.
// The server is a pretended game. Calls https://example.com once.
// docker cp . <panel>:/tmp/autom && docker exec <panel> php /tmp/autom/tests/rules.php [quick|clean]
// GAME_IP: an address of the node the panel itself reaches, for "nobody online".
// quick: without what takes minutes (crash, console, nobody online, on, off, load).
declare(strict_types=1);

use Automation\Begin;
use Automation\Clock;
use Automation\Rule;
use Automation\Run;
use Automation\Watched;
use Automation\Work;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Pterodactyl\Contracts\Servers\CreatesServers;
use Pterodactyl\Contracts\Servers\DeletesServers;
use Pterodactyl\Contracts\Servers\SendsServerCommands;
use Pterodactyl\Facades\Daemon;
use Pterodactyl\Facades\Extensions;
use Pterodactyl\Models\Allocation;
use Pterodactyl\Models\Backup;
use Pterodactyl\Models\Egg;
use Pterodactyl\Models\Node;
use Pterodactyl\Models\Schedule;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\Subuser;
use Pterodactyl\Models\Task;
use Pterodactyl\Models\User;

require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();
$app->bind(Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class, fn () => new class
{
    public function handle($request, $next)
    {
        return $next($request);
    }
});

$wrong = $asked = 0;
$is = function (string $what, mixed $want, mixed $got) use (&$wrong, &$asked): void {
    $asked++;
    if ($want !== $got) {
        $wrong++;
        echo "WRONG $what: wanted ", json_encode($want, JSON_UNESCAPED_UNICODE), ', got ', json_encode($got, JSON_UNESCAPED_UNICODE), "\n";
    }
};
$last = null;
$ask = function (?User $user, string $method, string $path, array $body = []) use ($app, $kernel, &$last, &$server): int {
    $app->forgetScopedInstances();
    $request = Request::create("/api/client/servers/$server->uuid/extensions/automation$path", $method, $method === 'GET' ? $body : [], server: ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'], content: $method === 'GET' ? null : json_encode($body));
    $app->instance('request', $request);
    $app['auth']->forgetGuards();
    if ($user) {
        $app['auth']->guard('web')->setUser($user->fresh());
    }
    $last = $kernel->handle($request);
    if ($last->getStatusCode() >= 500) {
        echo "$path: ", substr((string) $last->getContent(), 0, 900), "\n";
    }

    return $last->getStatusCode();
};
$json = function (?string $key = null) use (&$last): mixed {
    return data_get(json_decode((string) $last->getContent(), true), $key);
};
// What was written into the log of the panel since this began, without the runs before.
$size = array_map(filesize(...), array_combine($logs = glob('/app/storage/logs/laravel-*.log') ?: [], $logs));
$written = function () use ($size): string {
    clearstatcache();

    return implode("\n", array_map(fn (string $file): string => (string) file_get_contents($file, offset: $size[$file] ?? 0), glob('/app/storage/logs/laravel-*.log') ?: []));
};
$until = function (callable $good, int $seconds = 60): bool {
    // A worker that others use as well may be minutes late.
    for ($end = time() + $seconds * 4; time() < $end; usleep(500_000)) {
        if ($good()) {
            return true;
        }
    }

    return false;
};

$clean = function (): void {
    foreach (Server::query()->where('name', 'Automation test')->get() as $old) {
        Rule::query()->where('server_id', $old->id)->delete();
        Run::query()->where('server_id', $old->id)->delete();
        app(DeletesServers::class)->withForce()->delete($old);
    }
    User::query()->where('username', 'like', 'autom-%')->delete();
    Allocation::query()->where('ip_alias', 'autom-test')->delete();
};
in_array($argv[1] ?? '', ['', 'quick', 'clean'], true) || exit("quick, clean or nothing\n");
$clean();
if (($argv[1] ?? '') === 'clean') {
    exit("Cleaned.\n");
}
$quick = ($argv[1] ?? '') === 'quick';
// Two runs at once would delete each other's server.
$alone = fopen('/tmp/autom.lock', 'c');
flock($alone, LOCK_EX | LOCK_NB) || exit("Another run is at work.\n");

$person = fn (string $name, bool $admin = false): User => User::query()->forceCreate(['uuid' => (string) Str::uuid(), 'username' => "autom-$name", 'email' => "autom-$name@example.test", 'name_first' => 'Test', 'name_last' => $name, 'password' => Str::random(60), 'language' => 'en', 'root_admin' => $admin]);
[$admin, $full, $viewer, $weak, $stranger] = [$person('admin', true), $person('full'), $person('viewer'), $person('weak'), $person('stranger')];
$egg = Egg::query()->where('name', 'Test game')->firstOrFail();
$place = Allocation::query()->forceCreate(['node_id' => Node::query()->value('id'), 'ip' => getenv('GAME_IP') ?: '127.0.0.1', 'ip_alias' => 'autom-test', 'port' => 47861]);
$server = app(CreatesServers::class)->create(['name' => 'Automation test', 'description' => '', 'owner_id' => $admin->id, 'egg_id' => $egg->id, 'image' => '~byteprint-game:1', 'startup' => 'python /game.py', 'environment' => [],
    'memory' => 256, 'swap' => 0, 'disk' => 500, 'io' => 500, 'cpu' => 100, 'database_limit' => 0, 'allocation_limit' => 1, 'backup_limit' => 2, 'allocation_id' => $place->id]);
$settings = Extensions::settings('automation');
$original = $settings->all();
$before = ['rules' => 100] + $original;
$back = function () use ($settings, &$before): void {
    array_map($settings->forget(...), array_keys($settings->all()));
    $settings->setMany($before);
};

try {
    $until(fn (): bool => $server->fresh()->status === null, 90);
    $server = $server->fresh();
    $is('installed', null, $server->status);
    $files = Daemon::server($server)->files();
    $state = fn (): string => (string) (json_decode((string) json_encode(Daemon::server($server)->details()), true)['state'] ?? '');
    $console = fn (): string => (string) rescue(fn () => $files->getContent('/logs/latest.log'), '', false);
    $all = ['control.console', 'control.start', 'control.stop', 'control.restart', 'backup.create', 'backup.delete', 'backup.read', 'file.read', 'file.read-content', 'file.delete', 'schedule.read', 'ext.automation.view', 'ext.automation.manage', 'ext.automation.run'];
    foreach ([[$full, $all], [$viewer, ['ext.automation.view']], [$weak, ['ext.automation.view', 'ext.automation.manage', 'ext.automation.run']]] as [$user, $rights]) {
        Subuser::query()->forceCreate(['user_id' => $user->id, 'server_id' => $server->id, 'permissions' => ['websocket.connect', ...$rights]]);
    }
    $rule = fn (array $steps, array $when = ['type' => 'hand'], array $only = [], string $name = 'Test', bool $on = true): array => ['name' => $name, 'when' => $when, 'only' => $only, 'steps' => $steps, 'on' => $on];
    $daily = ['type' => 'time', 'at' => ['kind' => 'daily', 'times' => ['04:00'], 'zone' => 'Europe/Vienna']];
    $say = ['type' => 'command', 'text' => 'say hello', 'go_on' => false];
    $wait = ['type' => 'wait', 'seconds' => 5];
    $make = function (array $body, ?User $user = null) use ($ask, $json, $is, $admin): int {
        $is("rule {$body['name']} made", 201, $code = $ask($user ?? $admin, 'POST', '/rules', $body));
        $code === 201 || print(json_encode($json())."\n");

        return (int) $json('id');
    };
    $ended = function (int $run, int $seconds = 60) use ($until): Run {
        $until(fn (): bool => Run::query()->whereKey($run)->value('status') !== 'running', $seconds);

        return Run::query()->findOrFail($run);
    };
    $go = function (int $rule, int $seconds = 60) use ($ask, $json, $is, $admin, $ended): Run {
        $is("rule $rule begins", 202, $ask($admin, 'POST', "/rules/$rule/run"));

        return $ended((int) $json('id'), $seconds);
    };

    $files->createDirectory('logs', '/');
    $back();
    // Who gets in, on every route.
    $first = $make($rule([$wait], name: 'First'));
    $routes = [
        ['GET', '/', [], 'view'], ['GET', "/rules/$first/runs", [], 'view'], ['GET', "/rules/$first", [], 'manage'], ['GET', '/players', [], 'view'], ['POST', '/times', ['at' => $daily['at']], 'view'],
        ['POST', '/rules', $rule([$wait], name: 'By route'), 'manage'], ['PUT', "/rules/$first", $rule([$wait], name: 'First'), 'manage'], ['PUT', "/rules/$first/on", ['on' => true], 'manage'],
        ['POST', '/files', ['step' => ['folder' => 'logs', 'pattern' => '*.log', 'days' => 1, 'keep' => 0]], 'manage'], ['POST', '/trial', $rule([$wait]), 'manage'], ['GET', '/export', [], 'manage'],
        ['POST', '/import', ['rules' => [$rule([$wait], name: 'By import')]], 'manage'], ['GET', '/schedules', [], 'manage'],
        ['POST', "/rules/$first/run", [], 'run'], ['POST', '/runs/999999/cancel', [], 'run'], ['DELETE', '/rules/999999', [], 'manage'],
    ];
    foreach ($routes as [$method, $path, $body, $right]) {
        $is("$method $path without signing in", 401, $ask(null, $method, $path, $body));
        $is("$method $path as a stranger", 404, $ask($stranger, $method, $path, $body));
        $is("$method $path as a viewer", $right === 'view' ? 200 : 403, $ask($viewer, $method, $path, $body));
        $is("$method $path as one who may", true, in_array($ask($full, $method, $path, $body), str_contains($path, '999999') ? [404] : [200, 201, 202], true));
    }
    $ended((int) Run::query()->where('rule_id', $first)->max('id'));
    $other = Server::query()->where('name', 'Creative')->firstOrFail();
    [$mine, $server] = [$server, $other];
    foreach ([['GET', "/rules/$first", []], ['PUT', "/rules/$first", $rule([$wait])], ['DELETE', "/rules/$first", []], ['POST', "/rules/$first/run", []], ['GET', "/rules/$first/runs", []], ['POST', '/runs/'.Run::query()->where('rule_id', $first)->value('id').'/cancel', []]] as [$method, $path, $body]) {
        $is("$method $path of another server", 404, $ask($admin, $method, $path, $body));
    }
    $server = $mine;

    // Nobody lets a rule do what they may not do themselves.
    foreach ([$say, ['type' => 'restart', 'ahead' => 0], ['type' => 'backup', 'room' => false], ['type' => 'files', 'folder' => 'logs', 'pattern' => '*.log', 'days' => 1, 'keep' => 0]] as $step) {
        $is("{$step['type']} without the right", [403, 'rights'], [$ask($weak, 'POST', '/rules', $rule([$step])), $json('stop')]);
    }
    $strong = $make($rule([$say], name: 'Strong'));
    $is('run it without the right', [403, 'rights'], [$ask($weak, 'POST', "/rules/$strong/run"), $json('stop')]);
    $is('switch it on without the right', [403, 'rights'], [$ask($weak, 'PUT', "/rules/$strong/on", ['on' => true]), $json('stop')]);
    $is('switching it off is fine', 200, $ask($weak, 'PUT', "/rules/$strong/on", ['on' => false]));
    $is('import without the right', [403, 'rights', 0], [$ask($weak, 'POST', '/import', ['rules' => [$rule([$say])]]), $json('stop'), $json('about.rule')]);
    $web = $make($rule([['type' => 'web', 'method' => 'POST', 'url' => 'https://example.com/secret-key', 'body' => '{"a":"{server}"}']], name: 'Secret'));
    $ask($viewer, 'GET', '/');
    $is('a viewer does not see the address', false, str_contains((string) $last->getContent(), 'secret-key'));
    $ask($admin, 'GET', '/');
    $is('nor does anybody in the list', false, str_contains((string) $last->getContent(), 'secret-key'));
    $is('only whoever changes it', [200, 'https://example.com/secret-key'], [$ask($admin, 'GET', "/rules/$web"), $json('steps.0.url')]);
    $is('nor does the database', false, str_contains((string) DB::table('automation_rules')->where('id', $web)->value('steps'), 'example.com'));

    // Wrong input
    foreach ([['name', $rule([$wait], name: ' ')], ['name', $rule([$wait], name: str_repeat('x', 81))], ['when', $rule([$wait], ['type' => 'later'])], ['steps', $rule([])], ['steps', $rule(array_fill(0, 16, $wait))], ['step', $rule([['type' => 'kill']])], ['rule', $rule([['type' => 'rule', 'rule' => 999999]])],
        ['over', $rule([$wait], ['type' => 'memory', 'over' => 101, 'minutes' => 5])], ['minutes', $rule([$wait], ['type' => 'empty', 'minutes' => 1])], ['hours', $rule([$wait], only: ['hours' => ['from' => '04:00', 'to' => '04:00'], 'zone' => 'UTC'])], ['limit', $rule([$wait], only: ['limit' => ['times' => 0, 'minutes' => 60, 'tell' => false]])]] as [$word, $body]) {
        $is("$word is refused", [422, $word], [$ask($admin, 'POST', '/rules', $body), $json('stop')]);
    }
    $is('no body at all', 422, $ask($admin, 'POST', '/rules'));
    $is('a file of something else', [422, 'file'], [$ask($admin, 'POST', '/import', ['rules' => 'x']), $json('stop')]);

    // The owner's limits
    $settings->setMany(['rules' => 1, 'shortest' => 60, 'actions' => ['message'], 'console' => false] + $before);
    $is('no more rules', [409, 'full'], [$ask($admin, 'POST', '/rules', $rule([$wait])), $json('stop')]);
    $is('not so often', [422, 'too_often'], [$ask($admin, 'PUT', "/rules/$first", $rule([$wait], ['type' => 'time', 'at' => ['kind' => 'minutes', 'every' => 30, 'zone' => 'UTC']])), $json('stop')]);
    $is('not this step', [422, 'action'], [$ask($admin, 'PUT', "/rules/$first", $rule([$say])), $json('stop')]);
    $is('no console', [422, 'console_off'], [$ask($admin, 'PUT', "/rules/$first", $rule([$wait], ['type' => 'console', 'text' => 'joined'])), $json('stop')]);
    $run = $go($strong);
    $is('a rule that is there already', ['failed', 'action'], [$run->status, $run->note]);
    $back();

    // What the steps do
    $power = $make($rule([['type' => 'start'], ['type' => 'command', 'text' => 'say first'], ['type' => 'message', 'text' => 'second', 'with' => 'say {text}'], $wait, ['type' => 'web', 'method' => 'GET', 'url' => 'https://example.com']], name: 'Steps'));
    $run = $go($power, 90);
    $is('start, command, message, wait, call', ['done', null, ['done', 'done', 'done', 'done', 'done'], 200], [$run->status, $run->note, array_column($run->log, 'status'), $run->log[4]['code'] ?? null]);
    $is('the game heard it', [true, true, 'running'], [str_contains($console(), 'first'), str_contains($console(), 'second'), $state()]);
    $is('started already', 'is_on', $go($make($rule([['type' => 'start']], name: 'Start')))->log[0]['note'] ?? null);

    $uptime = fn (): int => (int) (json_decode((string) json_encode(Daemon::server($server)->details()), true)['utilization']['uptime'] ?? 0);
    $old = $uptime();
    $from = time();
    $run = $go($restart = $make($rule([['type' => 'restart', 'ahead' => 1, 'text' => 'Restart in {time}', 'with' => 'say {text}']], name: 'Restart')), 180);
    $is('restart after a minute', ['done', true], [$run->status, time() - $from >= 60]);
    $is('it began anew', true, $uptime() < $old || $uptime() < 60_000);
    $logs = array_column($files->getDirectory('/logs'), 'name');
    $warned = implode("\n", array_map(fn (string $name): string => $files->getContent("/logs/$name"), $logs));
    // The worker may come a few seconds late; then the message says what is really left.
    $is('three warnings', [1, 2], [substr_count($warned, 'Restart in 1 min'), $seconds = preg_match_all('/Restart in \d+ s/', $warned)]);
    $seconds === 2 || print(implode(', ', $logs)."\n$warned\n");

    // Two that switch the server, one by hand twice, and stopping in the middle
    $slow = $make($rule([['type' => 'stop', 'ahead' => 5, 'text' => 'Stop in {time}', 'with' => 'say {text}']], name: 'Slow stop'));
    $ask($admin, 'POST', "/rules/$slow/run");
    $running = (int) $json('id');
    $is('a second one that switches', [409, 'running'], [$ask($admin, 'POST', "/rules/$restart/run"), $json('stop')]);
    $is('the same one', [409, 'running'], [$ask($admin, 'POST', "/rules/$slow/run"), $json('stop')]);
    $is('one that switches nothing', 202, $ask($admin, 'POST', "/rules/$strong/run"));
    $until(fn (): bool => Run::query()->whereKey($running)->value('wake_at') > now()->addSeconds(20), 20);
    $is('stop it', 202, $ask($admin, 'POST', "/runs/$running/cancel"));
    $is('stopped at once', ['cancelled', 'running'], [$ended($running, 15)->status, $state()]);

    // Backup, files, another rule
    $run = $go($make($rule([['type' => 'backup', 'room' => false]], name: 'Backup')), 120);
    $is('backup', ['done', 1], [$run->status, Backup::query()->where('server_id', $server->id)->where('is_successful', true)->count()]);
    $files->putContent('/logs/old-1.log.gz', 'x');
    $files->putContent('/logs/old-2.log.gz', 'x');
    $clear = ['type' => 'files', 'folder' => 'logs', 'pattern' => 'old-*.log.gz', 'days' => 1, 'keep' => 0];
    $is('nothing is old enough', ['done', 'no_files'], [($run = $go($make($rule([$clear], name: 'Files'))))->status, $run->log[0]['note'] ?? null]);
    $is('and both are there', 2, count(array_filter($files->getDirectory('/logs'), fn (array $one): bool => str_starts_with($one['name'], 'old-'))));
    $is('no such folder', 'no_folder', $go($make($rule([['folder' => 'nowhere'] + $clear], name: 'No folder')))->note);
    // An archive keeps the age of its files.
    $tar = '';
    foreach (['old-3.log.gz', 'old-4.log.gz', 'other.txt'] as $n => $name) {
        $head = str_pad($name, 100, "\0").sprintf("%07o\0%07o\0%07o\0%011o\0%011o\0", 0644, 0, 0, 1, time() - (30 + $n) * 86400).'        0'.str_repeat("\0", 100)."ustar\x0000".str_repeat("\0", 247);
        $tar .= substr_replace($head, sprintf("%06o\0 ", array_sum(array_map(ord(...), str_split($head)))), 148, 8).str_pad('x', 512, "\0");
    }
    $files->putContent('/logs/old.tar.gz', (string) gzencode($tar.str_repeat("\0", 1024)));
    $files->decompressFile('/logs', 'old.tar.gz');
    $is('look at old files', [200, ['old-4.log.gz', 'old-3.log.gz']], [$ask($admin, 'POST', '/files', ['step' => $clear]), array_column($json('files') ?? [], 'name')]);
    $run = $go((int) Rule::query()->where('server_id', $server->id)->where('name', 'Files')->value('id'));
    $there = array_column($files->getDirectory('/logs'), 'name');
    $is('old files go, new ones and others stay', ['done', 2, false, false, true, true, true], [$run->status, $run->log[0]['count'] ?? null, ...array_map(fn (string $name): bool => in_array($name, $there, true), ['old-3.log.gz', 'old-4.log.gz', 'other.txt', 'old-1.log.gz', 'old-2.log.gz'])]);
    $is('the panel wrote it down', true, DB::table('activity_logs')->where('event', 'server:file.delete')->where('properties', 'like', '%old-3.log.gz%')->exists());
    $is('look at the files', [200, []], [$ask($admin, 'POST', '/files', ['step' => $clear]), $json('files')]);
    foreach (['https://localhost/x', 'https://127.0.0.1/x', 'https://169.254.169.254/latest', 'https://[::1]/'] as $url) {
        $code = $ask($admin, 'POST', '/rules', $rule([['type' => 'web', 'method' => 'GET', 'url' => $url]], name: 'Inside'));
        $is("$url", 'outside', $code === 422 ? 'outside' : $go((int) $json('id'))->note);
    }
    $caller = $make($rule([['type' => 'rule', 'rule' => $strong], $say], name: 'Caller'));
    $is('a rule that runs another', ['done', 'done'], [$go($caller)->status, Run::query()->where('rule_id', $strong)->latest('id')->value('status')]);
    $is('in a circle', [422, 'circle'], [$ask($admin, 'PUT', "/rules/$strong", $rule([['type' => 'rule', 'rule' => $caller]], name: 'Strong')), $json('stop')]);
    $is('one that is used stays', [409, 'used', 'Caller'], [$ask($admin, 'DELETE', "/rules/$strong"), $json('stop'), $json('about.name')]);
    $run = $go($make($rule([['type' => 'files', 'folder' => 'nowhere', 'go_on' => true] + $clear, $say], name: 'Goes on')));
    $is('go on even if it fails', ['failed', 'some', ['failed', 'done']], [$run->status, $run->note, array_column($run->log, 'status')]);
    $is('mail', ['done', 'a…@example.test'], [($run = $go($make($rule([['type' => 'mail', 'text' => 'Look at {server}.']], name: 'Mail'))))->status, $run->log[0]['name'] ?? null]);
    $is('a mail to nobody', [[422, 'to'], [422, 'text']], [[$ask($admin, 'POST', '/rules', $rule([['type' => 'mail', 'to' => 'x@example.com', 'text' => 'x']])), $json('stop')], [$ask($admin, 'POST', '/rules', $rule([['type' => 'mail', 'text' => ' ']])), $json('stop')]]);
    $is('a mail to the person who asks', 'a…@example.test', $ask($full, 'POST', '/trial', $rule([['type' => 'mail', 'text' => 'x']])) === 200 ? $json('steps.0.name') : null);
    $idle = $make($rule([['type' => 'start']], name: 'Idle'));
    $go($idle);
    $ask($admin, 'GET', "/rules/$idle/runs");
    $is('nothing to do is skipped', ['skipped', 'is_on', 'skipped'], [$json('runs.0.status'), $json('runs.0.note'), $json('runs.0.log.0.status')]);

    // A look without doing
    $count = Backup::query()->where('server_id', $server->id)->count();
    $uptime_ = $uptime();
    $is('test run', 200, $ask($admin, 'POST', '/trial', $rule([['type' => 'message', 'text' => 'Trial', 'with' => 'say {text}'], ['type' => 'backup', 'room' => false], ['type' => 'stop', 'ahead' => 0], $say, $wait], only: ['state' => 'off'])));
    $is('says what would be', ['on', false, ['do', 'do', 'do', 'fail']], [$json('state'), $json('only.0.good'), array_column($json('steps'), 'would')]);
    $is('and does nothing', [$count, true, false, 'running'], [Backup::query()->where('server_id', $server->id)->count(), $uptime() >= $uptime_, str_contains($console(), 'Trial'), $state()]);

    $is('test run of a saved rule', [200, 'example.com'], [$ask($admin, 'POST', '/trial', ['id' => $web]), $json('steps.0.host')]);

    // Times: due, twice, missed
    $timed = $make($rule([$wait], $daily, name: 'Timed'));
    Rule::query()->whereKey($timed)->update(['next_at' => now()->subSeconds(30)]);
    Clock::tick();
    Clock::tick();
    $is('due once', 1, Run::query()->where('rule_id', $timed)->count());
    $is('and planned again', true, Rule::query()->findOrFail($timed)->next_at->isFuture());
    $ended((int) Run::query()->where('rule_id', $timed)->max('id'));
    Rule::query()->whereKey($timed)->update(['next_at' => now()->subHours(3)]);
    Clock::tick();
    $is('too late is left out', ['skipped', 'missed'], array_values(Run::query()->where('rule_id', $timed)->latest('id')->firstOrFail()->only(['status', 'note'])));
    $one = Rule::query()->findOrFail($timed);
    $is('the same mark twice', [true, true], [Begin::rule($one, ['type' => 'time'], 'same') !== null, Begin::now($one, $server, $admin, ['type' => 'time'], 'same') === null]);
    $run = Run::query()->where('rule_id', $timed)->where('mark', 'same')->firstOrFail();
    $ended($run->id);
    // Two workers get the same piece of work at the same time.
    $two = Begin::now(Rule::query()->findOrFail($strong), $server, $admin, ['type' => 'hand'], 'twice');
    dispatch(new Work($two->id, $two->turn));
    dispatch(new Work($two->id, $two->turn));
    $is('three pieces of the same work', ['done', 1], [$ended($two->id)->status, count($two->fresh()->log)]);

    // Conditions, limits, the brake
    $limited = $make($rule([$wait], ['type' => 'on'], ['limit' => ['times' => 2, 'minutes' => 60, 'tell' => true]], 'Limited'));
    foreach (['a', 'b', 'c', 'd'] as $mark) {
        $run = Begin::rule(Rule::query()->findOrFail($limited), ['type' => 'on'], $mark);
        $run && $ended($run->id);
    }
    $is('twice, then no more', [2, 1, 2], [Run::query()->where('rule_id', $limited)->where('status', 'done')->count(), Run::query()->where('rule_id', $limited)->where('note', 'limit')->count(), (int) (Run::query()->where('rule_id', $limited)->where('note', 'limit')->first()?->data['times'] ?? 1)]);
    $settings->setMany(['often' => 2] + $before);
    $brake = $make($rule([$wait], ['type' => 'on'], name: 'Brake'));
    foreach (['a', 'b', 'c'] as $mark) {
        $run = Begin::rule(Rule::query()->findOrFail($brake), ['type' => 'on'], $mark);
        $run && $ended($run->id);
    }
    $back();
    $is('too often switches it off', [false, 'often'], array_values(Rule::query()->findOrFail($brake)->only(['on', 'note'])));
    $is('only when it is off', 'on', (function () use ($make, $rule, $wait): ?string {
        Begin::rule(Rule::query()->findOrFail($id = $make($rule([$wait], ['type' => 'on'], ['state' => 'off'], 'Only off'))), ['type' => 'on'], 'a');

        return Run::query()->where('rule_id', $id)->value('note');
    })());

    // The person goes
    $theirs = $make($rule([$say], $daily, name: 'Theirs'), $full);
    $long = $make($rule([['type' => 'wait', 'seconds' => 12], $say], name: 'Long'), $full);
    $ask($full, 'POST', "/rules/$long/run");
    $running = (int) $json('id');
    $until(fn (): bool => count(Run::query()->findOrFail($running)->log) > 0, 20);
    Subuser::query()->where('server_id', $server->id)->where('user_id', $full->id)->delete();
    Rule::query()->whereKey($theirs)->update(['next_at' => now()->subSeconds(5)]);
    Clock::tick();
    $is('a rule of somebody who left rests', [false, 'rights', 'skipped'], [...array_values(Rule::query()->findOrFail($theirs)->only(['on', 'note'])), Run::query()->where('rule_id', $theirs)->value('status')]);
    $is('and one that is running ends', ['failed', 'rights'], array_values($ended($running, 40)->only(['status', 'note'])));

    // Suspended
    Rule::query()->whereKey($timed)->update(['next_at' => now()->subSeconds(5)]);
    $server->update(['status' => Server::STATUS_SUSPENDED]);
    Clock::tick();
    $is('suspended', 'suspended', Run::query()->where('rule_id', $timed)->latest('id')->value('note'));
    $is('suspended by hand', true, in_array($ask($admin, 'POST', "/rules/$timed/run"), [403, 409], true));
    $server->update(['status' => null]);

    // Files with rules
    $ask($admin, 'GET', '/export');
    $file = $json();
    $have = Rule::query()->where('server_id', $server->id)->count();
    $is('all of them again', [201, $have * 2], [$ask($admin, 'POST', '/import', $file), Rule::query()->where('server_id', $server->id)->count()]);
    $made = collect($json('rules'));
    $is('all off, and they call the new ones', [true, true], [$made->every(fn (array $one): bool => ! $one['on']), $made->contains('id', $made->firstWhere('name', 'Caller')['steps'][0]['rule'])]);
    $file['rules'][] = ['name' => 'Bad'] + $file['rules'][0] + [];
    $file['rules'][count($file['rules']) - 1]['steps'] = [];
    $is('one wrong rule, none taken', [422, $have * 2], [$ask($admin, 'POST', '/import', $file), Rule::query()->where('server_id', $server->id)->count()]);

    // The panel's schedules
    $plan = Schedule::query()->forceCreate(['server_id' => $server->id, 'name' => 'Nightly', 'cron_minute' => '0', 'cron_hour' => '4', 'cron_day_of_month' => '*', 'cron_month' => '*', 'cron_day_of_week' => '*', 'is_active' => true, 'is_processing' => false, 'only_when_online' => true, 'next_run_at' => now()->addDay()]);
    foreach ([['command', 'say soon', 0], ['power', 'restart', 60], ['power', 'kill', 0], ['backup', '', 0]] as $n => [$action, $payload, $later]) {
        Task::query()->forceCreate(['schedule_id' => $plan->id, 'sequence_id' => $n + 1, 'action' => $action, 'payload' => $payload, 'time_offset' => $later, 'is_queued' => false, 'continue_on_failure' => false]);
    }
    $is('schedules', 200, $ask($admin, 'GET', '/schedules'));
    $is('as a rule', ['daily', 'on', ['command', 'wait', 'restart', 'backup'], 1], [$json('schedules.0.rule.when.at.kind'), $json('schedules.0.rule.only.state'), array_column($json('schedules.0.rule.steps') ?? [], 'type'), count($json('schedules.0.left') ?? [])]);
    $is('taken over', 201, $ask($admin, 'POST', '/import', ['rules' => [$json('schedules.0.rule')]]));
    $is('the schedule is as it was', true, $plan->fresh()->is_active);
    $back();

    // What an audit found on 2026-12-23
    $folder = function (string $path, array $names, string $kind = '0', string $to = '') use ($files): void {
        $tar = '';
        foreach ($names as $name) {
            $body = $kind === '0' ? 'x' : '';
            $head = str_pad($name, 100, "\0").sprintf("%07o\0%07o\0%07o\0%011o\0%011o\0", 0755, 988, 988, strlen($body), time() - 40 * 86400).'        '.$kind.str_pad($to, 100, "\0")."ustar\x0000".str_repeat("\0", 247);
            $tar .= substr_replace($head, sprintf("%06o\0 ", array_sum(array_map(ord(...), str_split($head)))), 148, 8).($body === '' ? '' : str_pad($body, 512, "\0"));
        }
        $files->putContent("$path/pack.tar.gz", (string) gzencode($tar.str_repeat("\0", 1024)));
        $files->decompressFile($path, 'pack.tar.gz');
    };
    $sweep = ['type' => 'files', 'folder' => 'logs', 'pattern' => 'gone*.log', 'days' => 1, 'keep' => 0, 'go_on' => false];
    foreach (['.trash', '.network'] as $closed) {
        rescue(fn () => $files->createDirectory($closed, '/'), report: false);
        $files->createDirectory('batch', "/$closed");
        $folder("/$closed/batch", ['gone1.log']);
        foreach (["$closed/batch", "/$closed/batch/", "./$closed/batch", "logs/../$closed/batch", "$closed\\batch", "$closed/./batch", "$closed//batch"] as $way) {
            $is("save $way", 422, $ask($admin, 'POST', '/rules', $rule([['folder' => $way] + $sweep], name: 'Closed')));
            $is("import $way", 422, $ask($admin, 'POST', '/import', ['rules' => [$rule([['folder' => $way] + $sweep], name: 'Closed')]]));
            $is("preview $way", [422, false], [$ask($admin, 'POST', '/files', ['step' => ['folder' => $way] + $sweep]), str_contains((string) $last->getContent(), 'gone1')]);
            $ask($admin, 'POST', '/trial', $rule([['folder' => $way] + $sweep]));
            $is("test run $way", false, str_contains((string) $last->getContent(), 'gone1'));
        }
        // One that was saved before this was refused.
        $kept = $make($rule([$sweep], name: "Kept $closed"));
        Rule::query()->findOrFail($kept)->update(['steps' => [['folder' => "$closed/batch"] + $sweep]]);
        $ask($admin, 'POST', '/trial', ['id' => $kept]);
        $is("test run of the saved one in $closed", false, str_contains((string) $last->getContent(), 'gone1'));
        $is("and it does not run in $closed", ['failed', 'closed'], array_values($go($kept)->only(['status', 'note'])));
        $is("still in $closed", true, in_array('gone1.log', array_column($files->getDirectory("/$closed/batch"), 'name'), true));
    }
    $files->createDirectory('.Trash', '/');
    $is('another name is another folder', 201, $ask($admin, 'POST', '/rules', $rule([['folder' => '.Trash'] + $sweep], name: 'Capital')));

    // Folders that are links
    $files->createDirectory('real', '/');
    $folder('/real', ['gone2.log']);
    rescue(fn () => $folder('/', ['linked'], '2', 'real'), report: false);
    $link = array_find($files->getDirectory('/'), fn (array $one): bool => $one['name'] === 'linked');
    echo $link === null ? "The node makes no links from archives, so links were not tried here.\n" : '';
    if ($link !== null) {
        echo 'a link is listed as ', json_encode($link), "\n";
        $is('not through a link', [422, 'link'], [$ask($admin, 'POST', '/files', ['step' => ['folder' => 'linked'] + $sweep]), $json('stop')]);
        $kept = $make($rule([['folder' => 'linked'] + $sweep], name: 'Through a link'));
        $is('nor when it runs', ['failed', 'link'], array_values($go($kept)->only(['status', 'note'])));
        $is('and the file behind it is there', true, in_array('gone2.log', array_column($files->getDirectory('/real'), 'name'), true));
    }

    // Who may not delete does not get the list of what would be deleted.
    Subuser::query()->where('server_id', $server->id)->where('user_id', $viewer->id)->update(['permissions' => json_encode(['websocket.connect', 'ext.automation.view', 'ext.automation.manage', 'file.read'])]);
    $is('files without the right to delete', 403, $ask($viewer, 'POST', '/files', ['step' => $sweep]));

    // Settings that are broken allow nothing and are not looser than the usual.
    foreach (['x', null, 7] as $broken) {
        $settings->setMany(['actions' => $broken, 'shortest' => 'x', 'often' => 'x', 'days' => []] + $before);
        $is('broken actions '.json_encode($broken), [422, 'action'], [$ask($admin, 'POST', '/rules', $rule([$say])), $json('stop')]);
        $ask($admin, 'GET', '/');
        $is('broken numbers', [5, 20, 30], [$json('limits.shortest'), $json('limits.often'), $json('limits.days')]);
    }
    $back();

    // Somebody else has the lock.
    foreach (['save' => ['POST', '/rules', $rule([$wait])], 'save ' => ['POST', '/import', ['rules' => [$rule([$wait])]]], 'begin' => ['POST', "/rules/$first/run", []]] as $name => [$method, $path, $body]) {
        $lock = Illuminate\Support\Facades\Cache::lock('automation:'.trim($name).":$server->id", 30);
        $lock->get();
        $is("$path while it is locked", [409, 'taken'], [$ask($admin, $method, $path, $body), $json('stop')]);
        $lock->release();
    }

    // A schedule with an endless pause, and one whose backup leaves files out
    $odd = Schedule::query()->forceCreate(['server_id' => $server->id, 'name' => 'Odd', 'cron_minute' => '0', 'cron_hour' => '4', 'cron_day_of_month' => '*', 'cron_month' => '*', 'cron_day_of_week' => '*', 'is_active' => false, 'is_processing' => false, 'only_when_online' => false, 'next_run_at' => now()->addDay()]);
    foreach ([['backup', "logs\ncache", 0], ['command', 'say later', 8_000_000]] as $n => [$action, $payload, $later]) {
        Task::query()->forceCreate(['schedule_id' => $odd->id, 'sequence_id' => $n + 1, 'action' => $action, 'payload' => $payload, 'time_offset' => $later, 'is_queued' => false, 'continue_on_failure' => false]);
    }
    $ask($admin, 'GET', '/schedules');
    $copied = collect($json('schedules'))->first(fn (array $one): bool => $one['id'] === $odd->id);
    $is('an endless pause', [true, 'steps'], [count($copied['rule']['steps']) <= 17, $copied['problem']]);
    $is('its backup makes room as the panel does', true, $copied['rule']['steps'][0]['room']);
    $is('what the backup left out is said', ['logs', 'cache'], $copied['skips'] ?? null);
    $odd->delete();

    // Words of the activity
    $is('activity', true, DB::table('activity_logs')->where('event', 'server:automation.create')->exists());

    if (! $quick) {
        // What happens to the server, seen by the scheduler of the panel itself.
        $happens = [];
        foreach ([['on', ['type' => 'on']], ['off', ['type' => 'off']], ['crash', ['type' => 'crash']], ['console', ['type' => 'console', 'text' => 'pineapple']], ['memory', ['type' => 'memory', 'over' => 1, 'minutes' => 1]], ['cpu', ['type' => 'cpu', 'over' => 900, 'minutes' => 1]], ['empty', ['type' => 'empty', 'minutes' => 5]], ['backup', ['type' => 'backup', 'result' => 'done']],
            ['heard', ['type' => 'console', 'text' => 'mango joined', 'ignore_chat' => false]], ['deaf', ['type' => 'console', 'text' => 'mango joined']]] as [$name, $when]) {
            $happens[$name] = $make($rule([match ($name) {
                'console' => ['type' => 'command', 'text' => 'say pineapple again'],
                'heard' => ['type' => 'mail', 'text' => 'Heard: {line}'],
                'crash' => ['type' => 'start'],
                default => $wait,
            }, ...($name === 'crash' ? [['type' => 'mail', 'text' => 'Fell over: {server}']] : [])], $when, name: "Seen $name"));
        }
        $times = fn (string $name): int => Run::query()->where('rule_id', $happens[$name])->where('status', '!=', 'skipped')->count();
        $send = fn (string $text) => app(SendsServerCommands::class)->send($server, $text);
        $is('looked at', true, $until(fn (): bool => Watched::query()->find($server->id)?->lines_at !== null, 150));
        $send('say a pineapple');
        $is('console', true, $until(fn (): bool => $times('console') === 1, 90));
        // The mails of the tests before would use up the six of this hour.
        RateLimiter::clear("automation:mail:$server->id");
        // What a player writes in the chat, and the same word from somewhere else.
        // The pretended game knows no chat, but this line of it looks like one. The terminal repeats what is typed, and that has no "joined" in it.
        $send('join <Alma>mango');
        $is('the game wrote the chat', true, $until(fn (): bool => str_contains($console(), '<Alma>mango joined'), 10));
        $is('the chat is heard when it is wanted', true, $until(fn (): bool => $times('heard') === 1, 90));
        $is('and not when it is not', 0, $times('deaf'));
        $is('only the text of the rule is kept', 'mango joined', Run::query()->where('rule_id', $happens['heard'])->first()?->why['line']);
        $is('but the mail has the line', true, $until(fn (): bool => str_contains((string) $written(), 'Heard: ') && preg_match('/Heard: .*Alma.*mango joined/', (string) $written()) === 1, 60));
        $send('join mango');
        $is('the same word not from the chat', true, $until(fn (): bool => $times('deaf') === 1, 90));
        $send('leave <Alma>mango');
        $send('leave mango');
        $is('memory', true, $until(fn (): bool => $times('memory') === 1, 200));
        // A restart somebody wanted, just before: the server came back from it, so it does not explain the crash.
        app(Pterodactyl\Contracts\Servers\SendsServerPower::class)->send($server, 'restart');
        $begun = now();
        $is('it came back', true, $until(fn (): bool => ($one = Watched::query()->find($server->id)) !== null && $one->state === 'running' && $one->uptime > 0 && $one->seen_at->subMilliseconds($one->uptime)->gt($begun), 60));
        $before_ = time();
        $send('crash');
        $is('crash', true, $until(fn (): bool => $times('crash') === 1, 260));
        $run = $ended((int) Run::query()->where('rule_id', $happens['crash'])->value('id'), 240);
        $is('started again and told', ['done', ['start', 'mail'], 'done', 'running'], [$run->status, array_column($run->log, 'type'), $run->log[1]['note'] ?? $run->log[1]['status'] ?? null, $state()]);
        // The step is done when the mail is handed to the queue; it is written a moment later.
        $is('the mail went to whoever made the rule', true, $until(function () use ($written): bool {
            $mail = (string) $written();
            $head = strstr($mail, 'Fell over: Automation test', true);

            return $head !== false && str_contains(substr($head, (int) strrpos($head, 'To: '), 60), 'autom-admin@example.test');
        }, 60));
        $ask($viewer, 'GET', "/rules/{$happens['crash']}/runs");
        $is('and the history says all of it', ['done', 'crash', ['start', 'mail'], 'a…@example.test'], [$json('runs.0.status'), $json('runs.0.why.type'), array_column($json('runs.0.log') ?? [], 'type'), $json('runs.0.log.1.name')]);
        echo 'crash seen after ', time() - $before_, " s\n";
        $is('went off and on, twice with the restart', [2, 2], [$times('off'), $times('on')]);
        $is('it answers itself only once', 1, $times('console'));
        // The game begins with three players. When they leave it is empty.
        foreach (json_decode((string) $files->getContent('/usercache.json'), true) as $one) {
            $send("leave {$one['name']}");
        }
        $go($make($rule([['type' => 'backup', 'room' => true]], name: 'Backup 2')), 120);
        $is('a backup', true, $until(fn (): bool => $times('backup') >= 1, 30));
        // Switched off by a rule and by hand: no crash.
        app(Pterodactyl\Contracts\Servers\SendsServerPower::class)->send($server, 'restart');
        $is('restarted by hand', true, $until(fn (): bool => $times('off') === 3, 150));
        $is('is no crash', false, $until(fn (): bool => $times('crash') > 1, 60));
        $is('memory only once while it stays high, or again after a restart', true, $times('memory') <= 3);
        foreach (['Alex', 'Sam', 'Mia', 'Noah', 'Lena'] as $name) {
            $send("leave $name");
        }
        preg_match_all('/(\S+) joined the game/', $console(), $who);
        foreach ($who[1] as $name) {
            $send("leave $name");
        }
        // A panel in a container may not reach a game that listens on the machine itself. The page says so then, and the rule waits.
        if ($until(fn (): bool => Automation\Ping::count($server->fresh()) !== null, 10)) {
            $is('nobody online', true, $until(fn (): bool => $times('empty') === 1, 480));
        } else {
            $ask($viewer, 'GET', '/players');
            $is('nobody knows how many play, and the page can say so', [null, 0], [$json('players'), $times('empty')]);
            echo "This panel does not reach the game, so the rule for an empty server was not tried here.\n";
        }
        $is('no load, no answer', 0, $times('cpu'));
    }
} catch (Throwable $problem) {
    $wrong++;
    echo get_class($problem), ': ', $problem->getMessage(), ' in ', $problem->getFile(), ':', $problem->getLine(), "\n";
} finally {
    $before = $original;
    $back();
    $clean();
}

echo $wrong === 0 ? "$asked fine\n" : "$wrong of $asked wrong\n";
exit($wrong === 0 ? 0 : 1);
