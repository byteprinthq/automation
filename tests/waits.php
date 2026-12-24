<?php

// What the scheduler asks every minute: nothing to do costs one query and starts nothing. Everything is rolled back.
// docker cp . <panel>:/tmp/wire-automation && docker exec <panel> php /tmp/wire-automation/tests/waits.php   (the extension has to be installed)
declare(strict_types=1);

use Automation\Clock;
use Automation\Eyes;
use Automation\Rule;
use Automation\Run;
use Illuminate\Support\Facades\DB;
use Pterodactyl\Models\Server;

require __DIR__.'/stand.php';

$server = Server::query()->orderBy('id')->firstOrFail();
$queries = 0;
DB::listen(function () use (&$queries): void {
    $queries++;
});
/** @return array{bool, int} the answer and the queries it cost */
$ask = function (Closure $waits) use (&$queries): array {
    $queries = 0;

    return [$waits(), $queries];
};

DB::beginTransaction();
try {
    Run::query()->delete();
    Rule::query()->delete();
    is('nothing set up: the clock', [false, 1], $ask(Clock::waits(...)));
    is('nothing set up: the eyes', [false, 1], $ask(Eyes::waits(...)));
    $rule = fn (string $kind, ?DateTimeInterface $next) => Rule::query()->forceCreate(['server_id' => $server->id, 'name' => 'wire test', 'on' => true, 'kind' => $kind, 'next_at' => $next, 'starts' => ['type' => $kind], 'only' => [], 'steps' => [], 'user_id' => $server->owner_id, 'user_name' => 'wire']);
    $timed = $rule('time', now()->addHour());
    is('a time that has not come', false, Clock::waits());
    $timed->forceFill(['next_at' => now()->subSecond()])->save();
    is('a time that has come', true, Clock::waits());
    $rule('crash', null);
    is('a rule that watches', true, Eyes::waits());
} finally {
    DB::rollBack();
}
done();
