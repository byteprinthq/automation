<?php

// With Plans and without: docker cp . <panel>:/tmp/wire-automation && docker exec <panel> php /tmp/wire-automation/tests/plans.php
// On the first server of the panel, as its owner; everything is rolled back at the end. The extension has to be installed (its tables).
declare(strict_types=1);

use Automation\Allowed;
use Automation\Begin;
use Automation\Limits;
use Automation\Rule;
use Automation\Run;
use Automation\Steps;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Plans\Plans;
use Pterodactyl\Models\Server;

require __DIR__.'/stand.php';

$server = Server::query()->orderBy('id')->firstOrFail();
$user = $server->user;
$at = "/api/client/servers/$server->uuid/extensions/automation";
$rule = fn (string $type = 'wait', string $when = 'hand'): array => ['name' => 'wire test', 'when' => ['type' => $when, 'text' => 'hello there'], 'only' => [], 'steps' => [$type === 'wait' ? ['type' => 'wait', 'seconds' => 60] : ['type' => 'command', 'text' => 'list']]];

// Two at once, as two processes: only one of them gets the last place.
if (($argv[1] ?? '') === 'one') {
    installed(true);
    Plans::$limits = ['rules' => (int) $argv[3]];
    time_sleep_until(max((float) $argv[2], microtime(true) + 0.01));
    echo ask($user, 'POST', "$at/rules", $rule())[0];
    exit;
}
$before = Rule::query()->where('server_id', $server->id)->count();
$both = twice(__FILE__, [$before + 1]);
sort($both);
is('two at once', ['201', '409'], $both);
is('two at once: one more', $before + 1, Rule::query()->where('server_id', $server->id)->count());
Rule::query()->where('server_id', $server->id)->where('name', 'wire test')->delete();

DB::beginTransaction();
try {
    Rule::query()->where('server_id', $server->id)->delete();
    Plans::$open = false;
    Plans::$limits = ['rules' => 1, 'actions' => [], 'console' => false];

    installed(false);
    is('without Plans: open', true, Allowed::open($server));
    is('without Plans: the number of the settings', Limits::rules(), Limits::rulesFor($server));
    is('without Plans: nothing withheld', [], Limits::withheld($server));

    installed(true);
    Plans::$open = true;
    Plans::$limits = [];
    is('plan defaults change nothing', [Limits::rules(), []], [Limits::rulesFor($server), Limits::withheld($server)]);

    Plans::$limits = ['rules' => 2, 'actions' => ['wait'], 'console' => false];
    is('first', 201, ask($user, 'POST', "$at/rules", $rule())[0]);
    [$status, $said] = ask($user, 'POST', "$at/rules", $rule('command'));
    is('a command is not allowed', [403, 'plan_action'], [$status, $said['stop'] ?? null]);
    [$status, $said] = ask($user, 'POST', "$at/rules", $rule('wait', 'console'));
    is('nor a console rule', [403, 'plan_console'], [$status, $said['stop'] ?? null]);
    is('second', 201, ask($user, 'POST', "$at/rules", $rule())[0]);
    [$status, $said] = ask($user, 'POST', "$at/rules", $rule());
    is('the third is refused with the number', [409, 'full', 2], [$status, $said['stop'] ?? null, $said['about']['count'] ?? null]);
    [$status, $said] = ask($user, 'POST', "$at/import", ['version' => 1, 'rules' => [$rule()]]);
    is('also by import', [409, 'full'], [$status, $said['stop'] ?? null]);
    is('the page knows', [2, true], (fn (array $all): array => [$all['limits']['rules'], $all['limits']['planned']])(ask($user, 'GET', $at)[1]));

    Plans::$limits = ['rules' => 1];
    $kept = Rule::query()->where('server_id', $server->id)->firstOrFail();
    is('lowered: what exists stays', 2, Rule::query()->where('server_id', $server->id)->count());
    is('lowered: it can still be changed', 200, ask($user, 'PUT', "$at/rules/$kept->id", $rule())[0]);
    is('lowered: no new one', 409, ask($user, 'POST', "$at/rules", $rule())[0]);

    Plans::$limits = [];
    $with = ['name' => 'wire test', 'when' => ['type' => 'hand'], 'only' => [], 'steps' => [['type' => 'command', 'text' => 'list']]];
    ask($user, 'PUT', "$at/rules/$kept->id", $with);
    Plans::$limits = ['actions' => []];
    is('a rule keeps the step it has', 200, ask($user, 'PUT', "$at/rules/$kept->id", $with)[0]);
    [$status, $said] = ask($user, 'POST', "$at/import", ['version' => 1, 'rules' => [$rule('command')]]);
    is('import cannot bring it in', [403, 'plan_action'], [$status, $said['stop'] ?? null]);

    // A rule that was there before the plan lost the action: the step is passed over, and runs again with the plan.
    Queue::fake();
    Plans::$open = true;
    Plans::$limits = ['actions' => []];
    $go = function (string $mark) use ($kept, $server, $user): array {
        Run::query()->where('rule_id', $kept->id)->delete();
        $run = Begin::now($kept->fresh(), $server, $user, ['type' => 'hand'], $mark);
        app(Steps::class)->go($run);

        // go() leaves saving to the job; what it wrote is on the object.
        return $run->log[0] ?? ['status' => $run->status];
    };
    $step = $go('wire:a');
    is('withheld action is passed over', ['skipped', 'not_in_plan'], [$step['status'] ?? null, $step['note'] ?? null]);
    Plans::$limits = [];
    is('with the plan again it is tried', false, ($go('wire:b')['note'] ?? null) === 'not_in_plan');

    Plans::$open = false;
    Plans::$limits = [];
    is('closed: it does not start', null, Begin::rule($kept->fresh(), ['type' => 'hand'], 'wire:1'));
    is('closed: and says why', 'plan', Run::query()->where('rule_id', $kept->id)->latest('id')->value('note'));
} finally {
    DB::rollBack();
}
done();
