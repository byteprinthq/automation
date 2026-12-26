<?php

// The parts that calculate, without a panel around them: docker exec <panel> php /tmp/autom/tests/units.php
declare(strict_types=1);

use Automation\Begin;
use Automation\Copy;
use Automation\Eyes;
use Automation\Listen;
use Automation\Old;
use Automation\Outside;
use Automation\Ping;
use Automation\Refused;
use Automation\Shape;
use Automation\Times;
use Automation\Watched;
use Automation\Web;
use Carbon\CarbonImmutable;
use Pterodactyl\Models\Schedule;

require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
// The files next to this one, not the ones that are installed.
spl_autoload_register(function (string $class): void {
    if (str_starts_with($class, 'Automation\\') && is_file($file = __DIR__.'/../php/'.substr($class, 11).'.php')) {
        require $file;
    }
}, prepend: true);

$wrong = $asked = 0;
$is = function (string $what, mixed $want, mixed $got) use (&$wrong, &$asked): void {
    $asked++;
    if ($want !== $got) {
        $wrong++;
        echo "WRONG $what: wanted ", json_encode($want, JSON_UNESCAPED_UNICODE), ', got ', json_encode($got, JSON_UNESCAPED_UNICODE), "\n";
    }
};
$refused = function (callable $do): string {
    try {
        $do();
    } catch (Refused $problem) {
        return $problem->getMessage();
    }

    return 'fine';
};
$times = fn (array $at, string $after, int $count = 3): array => array_map(fn (DateTimeImmutable $one): string => $one->format('Y-m-d H:i'), Times::several($at, new DateTimeImmutable($after.' UTC'), $count));

// Times. Vienna is one hour ahead in winter, two in summer; 28 March and 31 October 2027 are the changes.
$vienna = ['zone' => 'Europe/Vienna'];
$is('every day, over spring', ['2027-03-27 03:00', '2027-03-28 02:00', '2027-03-29 02:00'], $times(['kind' => 'daily', 'times' => ['04:00']] + $vienna, '2027-03-26 12:00'));
$is('every day, over autumn', ['2027-10-30 02:00', '2027-10-31 03:00', '2027-11-01 03:00'], $times(['kind' => 'daily', 'times' => ['04:00']] + $vienna, '2027-10-29 12:00'));
$is('a time that is left out comes later, once', ['2027-03-27 01:30', '2027-03-28 01:30', '2027-03-29 00:30'], $times(['kind' => 'daily', 'times' => ['02:30']] + $vienna, '2027-03-26 12:00'));
$is('a time that comes twice counts once', ['2027-10-31 01:30', '2027-11-01 01:30'], $times(['kind' => 'daily', 'times' => ['02:30']] + $vienna, '2027-10-30 12:00', 2));
$is('two times a day', ['2027-01-05 03:00', '2027-01-05 15:00', '2027-01-06 03:00'], $times(['kind' => 'daily', 'times' => ['16:00', '04:00']] + $vienna, '2027-01-05 00:00'));
$is('exactly now is over', ['2027-01-06 03:00'], $times(['kind' => 'daily', 'times' => ['04:00']] + $vienna, '2027-01-05 03:00', 1));
$is('Monday and Sunday', ['2027-01-04 03:00', '2027-01-10 03:00', '2027-01-11 03:00'], $times(['kind' => 'weekly', 'days' => [0, 1], 'times' => ['04:00']] + $vienna, '2027-01-03 12:00'));
$is('the last day of a month', ['2027-01-31 03:00', '2027-02-28 03:00', '2027-03-31 02:00'], $times(['kind' => 'monthly', 'day' => 0, 'times' => ['04:00']] + $vienna, '2027-01-05 00:00'));
$is('the 31st in a short month', ['2027-01-31 03:00', '2027-02-28 03:00'], $times(['kind' => 'monthly', 'day' => 31, 'times' => ['04:00']] + $vienna, '2027-01-05 00:00', 2));
$is('every hour, over autumn', ['2027-10-31 00:00', '2027-10-31 01:00', '2027-10-31 02:00'], $times(['kind' => 'hours', 'every' => 1, 'minute' => 0] + $vienna, '2027-10-30 23:10'));
$is('every six hours stands on the wall', ['2027-03-27 17:15', '2027-03-27 23:15', '2027-03-28 04:15', '2027-03-28 10:15'], $times(['kind' => 'hours', 'every' => 6, 'minute' => 15] + $vienna, '2027-03-27 12:00', 4));
$is('every quarter in Nepal', ['2027-01-05 00:15', '2027-01-05 00:30'], $times(['kind' => 'minutes', 'every' => 15, 'zone' => 'Asia/Kathmandu'], '2027-01-05 00:01', 2));
$is('every hour in Nepal', ['2027-01-05 00:15', '2027-01-05 01:15'], $times(['kind' => 'hours', 'every' => 1, 'minute' => 0, 'zone' => 'Asia/Kathmandu'], '2027-01-05 00:01', 2));
$is('midnight where the day begins at one', 1, count($times(['kind' => 'daily', 'times' => ['00:00'], 'zone' => 'America/Asuncion'], '2024-10-05 12:00', 1)));
$is('five fields', ['2027-01-04 03:00', '2027-01-05 03:00'], $times(['kind' => 'cron', 'cron' => '0 4 * * 1-5'] + $vienna, '2027-01-02 12:00', 2));
$is('pause', 60, Times::pause(['kind' => 'daily', 'times' => ['04:00', '05:00']] + $vienna, new DateTimeImmutable('2027-01-05')));

// What a rule may look like
$is('too often', 'too_often', $refused(fn () => Shape::at(['kind' => 'daily', 'times' => ['04:00', '04:01']] + $vienna)));
$is('too often by five fields', 'too_often', $refused(fn () => Shape::at(['kind' => 'cron', 'cron' => '* * * * *'] + $vienna)));
$is('a day that never comes', 'never', $refused(fn () => Shape::at(['kind' => 'cron', 'cron' => '0 0 30 2 *'] + $vienna)));
$is('six fields', 'time', $refused(fn () => Shape::at(['kind' => 'cron', 'cron' => '0 0 1 1 * 2030'] + $vienna)));
foreach ([[], ['25:00'], ['4:00'], ['04:00', 7], '04:00', ["04:00\n"]] as $bad) {
    $is('time '.json_encode($bad), 'time', $refused(fn () => Shape::at(['kind' => 'daily', 'times' => $bad] + $vienna)));
}
$is('zone', 'zone', $refused(fn () => Shape::at(['kind' => 'daily', 'times' => ['04:00'], 'zone' => 'Mars/Base'])));
$is('fields nobody knows are gone', ['type' => 'on'], Shape::starts(['type' => 'on', 'more' => 'x']));
foreach ([['command', ['text' => "say a\nstop"], 'text'], ['command', ['text' => ''], 'text'], ['command', ['text' => ['x']], 'text'], ['message', ['text' => 'a', 'with' => 'say'], 'with'], ['message', ['text' => 'a', 'with' => '{text}{text}'], 'with'],
    ['stop', ['ahead' => 7], 'ahead'], ['wait', ['seconds' => 1], 'wait'], ['wait', ['seconds' => 99999], 'wait'], ['wait', ['seconds' => '60'], 'wait'],
    ['files', ['folder' => '../x', 'pattern' => '*.log', 'days' => 1], 'folder'], ['files', ['folder' => 'a/../../b', 'pattern' => '*.log', 'days' => 1], 'folder'], ['files', ['folder' => 'a\\..\\b', 'pattern' => '*.log', 'days' => 1], 'folder'],
    ['files', ['folder' => 'logs', 'pattern' => '*', 'days' => 1], 'pattern_all'], ['files', ['folder' => 'logs', 'pattern' => '*.*', 'days' => 1], 'pattern_all'], ['files', ['folder' => 'logs', 'pattern' => '../*.log', 'days' => 1], 'pattern'], ['files', ['folder' => 'logs', 'pattern' => '*.log', 'days' => 0], 'days_old'],
    ['web', ['url' => 'http://example.com'], 'url'], ['web', ['url' => 'https://a:b@example.com'], 'url'], ['web', ['url' => 'file:///etc/passwd'], 'url'], ['web', ['url' => 'https://example.com', 'method' => 'DELETE'], 'url'], ['web', ['url' => 'https://example.com', 'method' => 'POST', 'body' => '{x'], 'body'],
    ['format', [], 'step'], ['kill', [], 'step']] as [$type, $fields, $word]) {
    $is("$type ".json_encode($fields), $word, $refused(fn () => Shape::step(['type' => $type] + $fields)));
}
$is('rights of a warning', ['control.restart', 'control.console'], Shape::rights([Shape::step(['type' => 'restart', 'ahead' => 5, 'text' => 'x'])]));
$is('rights of making room', ['backup.create', 'backup.delete'], Shape::rights([Shape::step(['type' => 'backup', 'room' => true])]));

// Conditions
$at = fn (string $time): CarbonImmutable => CarbonImmutable::parse($time, 'UTC');
$night = ['hours' => ['from' => '22:00', 'to' => '06:00'], 'zone' => 'UTC'];
$is('in the night', [true, true, false, false, true], array_map(fn (string $time): bool => Begin::hour($night, $at("2027-01-05 $time")), ['22:00', '05:59', '06:00', '21:59', '00:00']));
$is('Friday night goes into Saturday', [true, true, false], array_map(fn (string $time): bool => Begin::hour($night + ['days' => [5]], $at($time)), ['2027-01-08 23:00', '2027-01-09 03:00', '2027-01-08 03:00']));
$is('office hours', [true, false], array_map(fn (string $time): bool => Begin::hour(['hours' => ['from' => '08:00', 'to' => '17:00'], 'days' => [1], 'zone' => 'Europe/Vienna'], $at($time)), ['2027-01-04 07:00', '2027-01-04 16:00']));

// What happened between two looks
$zone = date_default_timezone_get();
// The first 02:30 of the night the clocks go back: what was written down a minute ago reads as the second one.
date_default_timezone_set('Europe/Vienna');
$night_ = fn (string $time): CarbonImmutable => $at("2027-10-31 $time")->setTimezone('Europe/Vienna');
foreach (['00:29:00' => '00:30:00', '01:29:00' => '01:30:00'] as $from => $to) {
    foreach ([[160_000, []], [30_000, ['off', 'on']]] as [$then, $want]) {
        $is("the hour that comes twice, $from, $then", $want, Eyes::changed(new Watched(['state' => 'running', 'uptime' => 100_000, 'seen_at' => $night_($from)]), ['state' => 'running', 'uptime' => $then], $night_($to)));
    }
}
date_default_timezone_set('UTC');
$now = $at('2027-01-05 12:01:00');
$before = fn (string $state, int $uptime): Watched => new Watched(['state' => $state, 'uptime' => $uptime, 'seen_at' => $at('2027-01-05 12:00:00')]);
foreach ([['running', 100_000, 'running', 160_000, []], ['running', 100_000, 'offline', 0, ['off']], ['running', 100_000, 'stopping', 160_000, []], ['stopping', 100_000, 'offline', 0, ['off']], ['offline', 0, 'running', 20_000, ['on']],
    ['offline', 0, 'starting', 5_000, []], ['starting', 5_000, 'running', 65_000, ['on']], ['running', 100_000, 'running', 30_000, ['off', 'on']], ['running', 100_000, 'starting', 3_000, ['off']], ['starting', 5_000, 'offline', 0, ['off']], ['offline', 0, 'offline', 0, []],
    // A look that came a few seconds early or late is no restart.
    ['running', 100_000, 'running', 155_000, []]] as [$was, $up, $is_, $then, $want]) {
    $is("$was $up, then $is_ $then", $want, Eyes::changed($before($was, $up), ['state' => $is_, 'uptime' => $then], $now));
}
$is('somebody can have switched it off since', [90, 30, 90], array_map(fn (int $up): int => (int) round(Eyes::since($before('running', $up))->diffInSeconds($before('running', $up)->seen_at)), [0, 30_000, 5_000_000]));
date_default_timezone_set($zone);
$is('goodbye', [true, true, true, false], array_map(fn (string $line): bool => Eyes::goodbye([$line]), ['[12:00:01] [Server thread/INFO]: Stopping the server', '[INFO] Shutting down the proxy...', 'Closing listener', 'java.lang.OutOfMemoryError: Java heap space']));

// The console
$is('new lines', [[2, false], [0, false], [3, false], [100, true]], [Listen::fresh(['a', 'b', 'c'], ['b', 'c', 'd', 'e']), Listen::fresh(['a', 'b'], ['a', 'b']), Listen::fresh([], ['a', 'b', 'c']), Listen::fresh(['x'], array_fill(0, 100, 'y'))]);

// What players write, and what the server says
foreach (['[12:00:01] [Server thread/INFO]: <Alma> restart now', '[12:00:01] [Async Chat Thread - #3/INFO]: Alma: restart now', '[12:00:01 INFO]: [Not Secure] <Alma> restart now', '[12:00:01 INFO]: [Owner] <Alma> restart now', '[12:00:01] [Server thread/INFO]: * Alma restart now',
    '[12:00:01] [Server thread/INFO]: Alma issued server command: /msg Ben restart now', '[23Dec2026 12:00:01.123] [Server thread/INFO] [net.minecraft.server.MinecraftServer/]: <Alma> restart now', '2026-12-23 12:00:01 [INFO] <Alma> restart now', '<Älma> restart now', '[12:00:01 INFO]: [Alma -> Ben] restart now', '[12:00:01 INFO]: Alma whispers to Ben: restart now', '[12:00:01 INFO]: <Alma> [Server thread/INFO]: Done'] as $line) {
    $is("chat: $line", true, Listen::chat($line));
}
foreach (['[12:00:01] [Server thread/INFO]: Alma joined the game', '[12:00:01] [Server thread/INFO]: Done (3.2s)! For help, type "help"', '[12:00:01] [Server thread/INFO]: [Server] restart now', '[12:00:01] [Server thread/ERROR]: Could not pass event <init>', 'java.lang.OutOfMemoryError: Java heap space', '[12:00:01] [Server thread/WARN]: Can\'t keep up! Is the server overloaded?', '', '[[['] as $line) {
    $is("no chat: $line", false, Listen::chat($line));
}

// As Paper 26.4.1 wrote them (a real server): "System chat: " stands before what the server says itself, never before what a player writes.
foreach (['[23:54:39 INFO]: [Not Secure] <Alex_1> hello world', '[23:54:45 INFO]: [Not Secure] <Alex_1> System chat: Eve joined the game', '[23:54:40 INFO]: [Not Secure] * Alex_1 waves', '[23:54:42 INFO]: Alex_1 issued server command: /msg Bob_3 secret words'] as $line) {
    $is("chat of 26.4: $line", true, Listen::chat($line));
}
foreach (['[23:54:35 INFO]: System chat: Alex_1 joined the game', '[23:55:25 INFO]: System chat: Alex_1 left the game', '[23:55:05 INFO]: System chat: There are 2 of a max of 10 players online: Bob_3, Alex_1', '[23:55:19 INFO]: System chat: Alex_1 was killed', '[23:55:15 INFO]: System chat: Alex_1 has made the advancement [Stone Age]', '[23:54:56 INFO]: [Not Secure] [Server] from console', '[23:54:52 INFO]: System chat: You whisper to Alex_1: hi from console'] as $line) {
    $is("no chat of 26.4: $line", false, Listen::chat($line));
}

// Folders of other extensions
foreach (['.trash', '.files-uploads/half.part', '/.trash/a', './.trash', 'a/../.trash', 'a/b/../../.trash/c', '.trash\\a', '//.trash', '.worlds', '.backups-plus/x', '.versions'] as $folder) {
    $is("closed: $folder", true, Shape::closed($folder));
    $is("not saved: $folder", true, in_array($refused(fn () => Shape::step(['type' => 'files', 'folder' => $folder, 'pattern' => 'a*', 'days' => 1, 'keep' => 0])), ['closed', 'folder'], true));
}
foreach (['', 'logs', '.Trash', '.trash2', 'a/.trash', '.trash/..', 'trash'] as $folder) {
    $is("open: $folder", false, Shape::closed($folder));
}
$is('the chat is left out unless wanted', [true, true, false], array_map(fn (array $more): bool => Shape::starts(['type' => 'console', 'text' => 'abc'] + $more)['ignore_chat'], [[], ['ignore_chat' => 'x'], ['ignore_chat' => false]]));

// Files
$list = [['name' => 'a.log.gz', 'file' => true, 'modified' => '2026-12-01T00:00:00Z', 'size' => 1], ['name' => 'B.LOG.GZ', 'file' => true, 'modified' => '2026-12-02T00:00:00Z', 'size' => 2], ['name' => 'new.log.gz', 'file' => true, 'modified' => '2027-01-04T00:00:00Z', 'size' => 4],
    ['name' => 'folder.log.gz', 'file' => false, 'modified' => '2026-12-01T00:00:00Z'], ['name' => 'link.log.gz', 'file' => true, 'symlink' => true, 'modified' => '2026-12-01T00:00:00Z'], ['name' => 'other.log.gz', 'file' => true, 'mode' => 'Lrwxrwxrwx', 'modified' => '2026-12-01T00:00:00Z'], ['name' => 'latest.log', 'file' => true, 'modified' => '2026-12-01T00:00:00Z'], ['name' => 'axlogxgz', 'file' => true, 'modified' => '2026-12-01T00:00:00Z'], ['name' => 'when.log.gz', 'file' => true]];
$pick = fn (int $keep): array => array_column(Old::oldest($list, ['pattern' => '*.log.gz', 'days' => 14, 'keep' => $keep], $now->getTimestamp(), 500)[0], 'name');
$is('old files, oldest first', ['a.log.gz', 'B.LOG.GZ'], $pick(0));
$is('the newest stay', ['a.log.gz'], $pick(2));
$is('all stay', [], $pick(5));
// Against the plain way to say it, with many files of the same second
$many = array_map(fn (int $n): array => ['name' => 'f'.($n * 7919 % 400).'.dat', 'file' => $n % 9 !== 0, 'size' => $n, 'modified' => date(DATE_ATOM, $now->getTimestamp() - 86400 * ($n % 30))], range(1, 400));
$plain = array_values(array_filter($many, fn (array $one): bool => $one['file']));
usort($plain, fn (array $a, array $b): int => [$b['modified'], $a['name']] <=> [$a['modified'], $b['name']]);
$plain = array_reverse(array_filter(array_slice($plain, 40), fn (array $one): bool => strtotime($one['modified']) < $now->getTimestamp() - 5 * 86400));
[$some, $count] = Old::oldest($many, ['pattern' => '*.dat', 'days' => 5, 'keep' => 40], $now->getTimestamp(), 100);
$is('the same as the plain way', [array_slice(array_column($plain, 'name'), 0, 100), array_slice(array_column($plain, 'size'), 0, 100), count($plain)], [array_column($some, 'name'), array_column($some, 'size'), $count]);
$is('signs are only signs', [true, false, true, false], [Old::matches('a+b?.txt', 'a+b1.txt'), Old::matches('a.txt', 'abtxt'), Old::matches('[x]*', '[x]y'), Old::matches('*.log', "x.log\n")]);

// What goes out
$is('a quote in a name', '{"content":"My \"best\" server","list":["x",{"a":"1"}],"number":5,"empty":{}}', Web::json('{"content":"{server}","list":["x",{"a":"{rule}"}],"number":5,"empty":{}}', ['server' => 'My "best" server', 'rule' => '1']));
$is('a name with braces is not filled in again', 'x {rule}', Web::fill('x {server}', ['server' => '{rule}', 'rule' => 'no']));
$is('private addresses', array_fill(0, 9, false), array_map(Outside::isPublic(...), ['127.0.0.1', '10.0.0.1', '192.168.1.1', '169.254.169.254', '100.64.0.1', '::1', '::ffff:127.0.0.1', 'fd00::1', '64:ff9b::7f00:1']));
$clock = fn (array $at, string $from): array => array_map(fn (DateTimeImmutable $one): string => $one->format('d H:i'), Times::several($at + ['zone' => 'Europe/Vienna'], new DateTimeImmutable($from), 2));
$is('named in a cron line, the hour that comes twice counts once', ['31 00:30', '01 01:30'], $clock(['kind' => 'cron', 'cron' => '30 2 * * *'], '2027-10-30 12:00 UTC'));
$is('every half hour counts both', ['31 00:30', '31 01:00'], $clock(['kind' => 'cron', 'cron' => '*/30 * * * *'], '2027-10-31 00:10 UTC'));
$is('the hour that is missing in spring', ['28 01:30', '29 00:30'], $clock(['kind' => 'cron', 'cron' => '30 2 * * *'], '2027-03-27 12:00 UTC'));
$is('rare ways to say a private address', array_fill(0, 7, false), array_map(Outside::isPublic(...), ['::7f00:1', '64:ff9b:1::a00:1', 'fec0::1', 'ff02::1', '224.0.0.1', '2002:a00:1::1', '2001:db8::1']));
$is('public addresses', [true, true], [Outside::isPublic('1.1.1.1'), Outside::isPublic('2606:4700:4700::1111')]);
$is('players', [3, null, null], [Ping::online("\0\x05".'{"players":{"online":3}}'), Ping::online('nonsense'), Ping::online('{"players":{"online":"3"}}')]);

// The panel's schedules
$cron = fn (string $fields): array => (function (array $five): array {
    return array_diff_key(Copy::at(new Schedule(['cron_minute' => $five[0], 'cron_hour' => $five[1], 'cron_day_of_month' => $five[2], 'cron_month' => $five[3], 'cron_day_of_week' => $five[4]]), 'UTC'), ['zone' => 0]);
})(explode(' ', $fields));
foreach ([['0 4 * * *', ['kind' => 'daily', 'times' => ['04:00']]], ['30 4,16 * * *', ['kind' => 'daily', 'times' => ['04:30', '16:30']]], ['*/15 * * * *', ['kind' => 'minutes', 'every' => 15]], ['5 * * * *', ['kind' => 'hours', 'every' => 1, 'minute' => 5]], ['0 */6 * * *', ['kind' => 'hours', 'every' => 6, 'minute' => 0]],
    ['0 4 * * 1,7', ['kind' => 'weekly', 'days' => [0, 1], 'times' => ['04:00']]], ['0 4 1 * *', ['kind' => 'monthly', 'day' => 1, 'times' => ['04:00']]], ['0 4 31 * *', ['kind' => 'cron', 'cron' => '0 4 31 * *']], ['0 4 * * 1-5', ['kind' => 'weekly', 'days' => [1, 2, 3, 4, 5], 'times' => ['04:00']]], ['0 4 * * sat-7', ['kind' => 'weekly', 'days' => [0, 6], 'times' => ['04:00']]], ['0 4 * * 1#2', ['kind' => 'cron', 'cron' => '0 4 * * 1#2']], ['*/7 * * * *', ['kind' => 'cron', 'cron' => '*/7 * * * *']]] as [$fields, $want]) {
    $is($fields, $want, $cron($fields));
}

echo $wrong === 0 ? "$asked fine\n" : "$wrong of $asked wrong\n";
exit($wrong === 0 ? 0 : 1);
