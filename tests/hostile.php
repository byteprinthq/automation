<?php

// What somebody sends who does not use the page: wrong types, deep nesting, giants, other people's servers and rules. No answer may be an error of the panel.
// docker exec -u nginx <panel> php <here>/tests/hostile.php   (needs two servers; everything is rolled back)
declare(strict_types=1);

use Automation\Rule;
use Automation\Run;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Pterodactyl\Models\Server;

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

[$server, $other] = Server::query()->whereNull('status')->orderBy('id')->limit(2)->get()->all();
$owner = $server->user;
$url = "/api/client/servers/$server->uuid/extensions/automation";
$wait = ['type' => 'wait', 'seconds' => 5];
$good = ['name' => 'hostile', 'when' => ['type' => 'hand'], 'only' => [], 'steps' => [$wait]];
$deep = 'x';
for ($i = 0; $i < 400; $i++) {
    $deep = [$deep];
}
$state = ['type' => 'state', 'is' => 'on'];
$branch = ['type' => 'branch', 'match' => 'all', 'if' => [$state], 'then' => [$wait], 'else' => []];
$odd = [null, true, false, 0, -1, 1.5, 1e300, '', '0', 'x', "\0", "a\nb", str_repeat('ü', 100000), [], [[]], [null], ['type' => []], ['type' => ['a']], $deep, (object) [], '../../etc/passwd', '{line}', '<script>', "\u{202e}abc", PHP_INT_MAX, '9999999999999999999999'];

/** Every place inside a value, each time with one odd thing in it. */
$spoil = function (mixed $value) use (&$spoil, $odd): Generator {
    foreach ($odd as $one) {
        yield $one;
    }
    if (is_array($value)) {
        foreach ($value as $key => $inner) {
            foreach ($spoil($inner) as $bad) {
                yield [$key => $bad] + $value;
            }
        }
    }
};
$rules = [
    $good,
    ['steps' => [$branch, ['type' => 'await', 'match' => 'any', 'if' => [['type' => 'players', 'is' => 'atleast', 'count' => 1], ['type' => 'hours', 'from' => '01:00', 'to' => '02:00', 'zone' => 'UTC'], ['type' => 'days', 'days' => [1], 'zone' => 'UTC']], 'minutes' => 5, 'go_on' => true]]] + $good,
    ['when' => ['type' => 'time', 'at' => ['kind' => 'weekly', 'days' => [1], 'times' => ['04:00'], 'zone' => 'UTC']], 'only' => ['match' => 'any', 'check' => [['type' => 'cpu', 'is' => 'over', 'percent' => 5], ['type' => 'uptime', 'is' => 'over', 'minutes' => 5], ['type' => 'backup', 'hours' => 5]], 'limit' => ['times' => 1, 'minutes' => 5, 'tell' => true]]] + $good,
    ['when' => ['type' => 'time', 'at' => ['kind' => 'cron', 'cron' => '0 4 * * *', 'zone' => 'UTC']], 'steps' => [['type' => 'web', 'method' => 'POST', 'url' => 'https://example.com/', 'body' => '{"a":1}'], ['type' => 'files', 'folder' => 'logs', 'pattern' => '*.gz', 'days' => 1, 'keep' => 0], ['type' => 'mail', 'to' => 'me', 'text' => 'x'], ['type' => 'restart', 'ahead' => 5, 'text' => 'x', 'with' => 'say {text}'], ['type' => 'rule', 'rule' => 1]]] + $good,
    ['when' => ['type' => 'console', 'text' => 'joined', 'ignore_chat' => true]] + $good, ['when' => ['type' => 'players', 'at_least' => 5]] + $good, ['when' => ['type' => 'offline', 'minutes' => 5]] + $good,
];

DB::beginTransaction();
try {
    Bus::fake();
    Automation\Begin::$states = [];
    $codes = [];
    $worst = 0.0;
    $try = function (string $method, string $path, array $body) use ($owner, $url, &$codes, &$worst): int {
        $from = microtime(true);
        try {
            [$code, $answer] = ask($owner, $method, "$url$path", $body);
        } catch (Throwable $problem) {
            [$code, $answer] = [599, ['message' => $problem->getMessage()]];
        }
        $worst = max($worst, microtime(true) - $from);
        $codes[$code] = ($codes[$code] ?? 0) + 1;
        if ($code >= 500 && ($codes[$code] <= 12)) {
            echo "$method $path: $code ", substr((string) json_encode($body), 0, 260), ' -> ', substr((string) json_encode($answer), 0, 260), "\n";
        }

        return $code;
    };
    // Saved and changed in turns, so that the limit of rules is not what refuses.
    config(['logging.default' => 'null']);
    Rule::query()->where('server_id', $server->id)->delete();
    [, $made] = ask($owner, 'POST', "$url/rules", $good);
    $id = $made['id'];
    foreach ($rules as $rule) {
        foreach ($spoil($rule) as $bad) {
            $code = $try('PUT', "/rules/$id", is_array($bad) ? $bad : ['name' => $bad]);
            if ($code === 200) {
                // What was taken can be read, shown and planned.
                $kept = Rule::query()->findOrFail($id);
                $kept->shown(true);
                Automation\Shape::rights($kept->steps);
            }
        }
    }
    is('changing a rule never breaks the panel', 0, array_sum(array_filter($codes, fn (int $code): bool => $code >= 500, ARRAY_FILTER_USE_KEY)));
    echo 'changes: ', json_encode($codes), ', slowest ', round($worst, 2), " s\n";
    $codes = [];
    foreach ($odd as $one) {
        foreach (['/times' => 'at', '/files' => 'step', '/import' => 'rules'] as $path => $key) {
            $try('POST', $path, [$key => $one]);
        }
        $try('POST', '/import', ['rules' => [$one]]);
        $try('POST', '/import', ['version' => $one, 'rules' => [$good]]);
        $try('PUT', "/rules/$id/on", ['on' => $one]);
        Illuminate\Support\Facades\RateLimiter::clear("automation:trial:$server->id");
        $try('POST', '/trial', ['id' => $one]);
        $try('POST', '/trial', ['id' => $one, 'steps' => $one] + $good);
    }
    $try('GET', "/rules/$id/runs?before[]=1", []);
    $try('GET', "/rules/$id/runs?before=99999999999999999999999", []);
    $try('GET', '/rules/99999999999999999999999', []);
    $try('POST', '/runs/99999999999999999999999/cancel', []);
    is('nor does any other route', 0, array_sum(array_filter($codes, fn (int $code): bool => $code >= 500, ARRAY_FILTER_USE_KEY)));
    echo 'others: ', json_encode($codes), "\n";

    // Somebody else's rule on every new route.
    Illuminate\Support\Facades\RateLimiter::clear("automation:trial:$server->id");
    $theirs = Rule::query()->forceCreate(['server_id' => $other->id, 'name' => 'theirs', 'on' => true, 'kind' => 'time', 'starts' => $rules[2]['when'], 'only' => [], 'steps' => [$wait], 'next_at' => now()->addDay(), 'user_id' => $other->owner_id, 'user_name' => 'x']);
    foreach ([['POST', "/rules/$theirs->id/skip"], ['DELETE', "/rules/$theirs->id/skip"], ['POST', "/rules/$theirs->id/run"], ['GET', "/rules/$theirs->id/runs"], ['GET', "/rules/$theirs->id"], ['PUT', "/rules/$theirs->id/on"], ['POST', '/trial', ['id' => $theirs->id]]] as $one) {
        is("$one[0] $one[1] of another server", 404, ask($owner, $one[0], $url.$one[1], $one[2] ?? [])[0]);
    }
    is('a step that runs the rule of another server', 'rule', ask($owner, 'POST', "$url/rules", ['steps' => [['type' => 'branch', 'then' => [['type' => 'rule', 'rule' => $theirs->id]]] + $branch]] + $good)[1]['stop'] ?? null);
} finally {
    DB::rollBack();
}
done();
