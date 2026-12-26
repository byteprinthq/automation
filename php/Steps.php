<?php

declare(strict_types=1);

namespace Automation;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Pterodactyl\Contracts\Backups\InitiatesBackups;
use Pterodactyl\Contracts\Servers\SendsServerCommands;
use Pterodactyl\Contracts\Servers\SendsServerPower;
use Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException;
use Pterodactyl\Exceptions\Service\Backup\TooManyBackupsException;
use Pterodactyl\Models\Backup;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Throwable;

/**
 * Does the steps of a run, one after the other. Before anything is sent the node is asked how the server is; only that question is repeated
 * when there is no answer. What was sent once is never sent again.
 */
final class Steps
{
    /** Seconds between two looks, and how long a server may take to stop, to start and to make a backup. */
    private const int LOOK = 5;

    private const int SLOW = 900;

    private const int BACKUP = 4 * 3600;

    /** Seconds before a stop or a restart at which the players hear of it. */
    private const array WARN = [1800, 900, 600, 300, 60, 30, 10];

    /** Tries until a silent node is given up, with this many seconds between them. */
    private const int TRIES = 8;

    private const int PAUSE = 30;

    /** What is done to the server, and so waits for others who are at work on it. */
    private const array CHANGES = ['command', 'start', 'stop', 'restart', 'backup', 'files'];

    /** How long a step waits for them. */
    private const int PATIENT = 1800;

    /** One piece of work ends in time for the worker of the panel. */
    private const int PIECE = 15;

    private Server $server;

    private User $user;

    public function __construct(private readonly SendsServerPower $power, private readonly SendsServerCommands $commands, private readonly InitiatesBackups $backups) {}

    /** @return int seconds until it goes on; without meaning when the run has ended */
    public function go(Run $run): int
    {
        $until = microtime(true) + self::PIECE;
        try {
            do {
                $wait = $this->one($run);
            } while ($wait === 0 && $run->status === 'running' && microtime(true) < $until);

            return $wait;
        } finally {
            Auth::forgetGuards();
        }
    }

    private function one(Run $run): int
    {
        $server = $run->server();
        $user = $run->user();
        if ($server === null) {
            return self::end($run, 'failed', 'gone');
        }
        if (Run::query()->whereKey($run->id)->value('cancel')) {
            return self::end($run, 'cancelled', null);
        }
        $step = $run->steps[$run->step] ?? null;
        if ($step === null) {
            return self::end($run, 'done', null);
        }
        if ($step['type'] === 'jump') {
            $run->step = $step['to'];
            $run->data = [];

            return 0;
        }
        if ($server->status !== null || $server->transfer !== null) {
            return self::end($run, 'failed', $server->isSuspended() ? 'suspended' : 'busy');
        }
        // Rights can be taken away while a run is waiting.
        $rights = [...Shape::rights([$step]), ...(isset($run->why['as']) ? ['ext.automation.'.$run->why['as']] : [])];
        if ($user === null || ! array_all($rights, fn (string $right): bool => $user->can($right, $server))) {
            return self::end($run, 'failed', 'rights');
        }
        // A rule that was there before may hold a step the server's plan leaves out now: it is passed over, and runs again once the plan has it.
        if (in_array($step['type'], Limits::withheld($server), true)) {
            self::open($run, $step);

            return self::close($run, 'skipped', 'not_in_plan');
        }
        if (! Limits::allows($step['type'])) {
            return self::end($run, 'failed', 'action');
        }
        $this->server = $server;
        $this->user = $user;
        // What is written down on the way belongs to the person the rule acts for.
        Auth::setUser($user);
        self::open($run, $step);
        // Somebody else at work on this server: nothing is done to it until they are through.
        if (in_array($step['type'], self::CHANGES, true) && ! isset($run->data['sent']) && ! isset($run->data['backup']) && ($who = Others::atWork($server)) !== null) {
            $run->data = ['busy' => $since = $run->data['busy'] ?? time()] + $run->data;
            self::tell($run, ['waited' => $who]);

            return time() - $since < self::PATIENT ? self::PAUSE : $this->failed($run, $step, 'busy_other', []);
        }
        self::free($run);
        try {
            $wait = $this->{$step['type']}($run, $step);
        } catch (Refused $problem) {
            return $this->failed($run, $step, $problem->getMessage(), $problem->about);
        } catch (Throwable $problem) {
            report($problem);

            return $this->failed($run, $step, 'unknown', []);
        }

        // A note without a failure says why nothing had to be done.
        return $wait ?? self::close($run, isset($run->log[self::entry($run)]['note']) ? 'skipped' : 'done');
    }

    /** Nobody is at work any more. A countdown whose end passed in the meantime begins anew, or the players would be thrown out without a word. */
    private static function free(Run $run): void
    {
        if (isset($run->data['busy'])) {
            $over = ($run->data['until'] ?? PHP_INT_MAX) <= time();
            $run->data = array_diff_key($run->data, ['busy' => 0] + ($over ? ['until' => 0, 'warned' => 0] : []));
        }
    }

    /** @param array<string, mixed> $step */
    private function command(Run $run, array $step): ?int
    {
        if (($state = $this->state($run)) === null) {
            return self::PAUSE;
        }
        throw_if($state === 'offline', new Refused('off'));
        $this->say($step['text']);

        return null;
    }

    /** @param array<string, mixed> $step */
    private function message(Run $run, array $step): ?int
    {
        if (($state = $this->state($run)) === null) {
            return self::PAUSE;
        }
        // Nobody is there to read it, so nothing is wrong.
        if ($state === 'offline') {
            return self::note($run, 'is_off');
        }
        $this->say(self::spoken($step, $step['text']));

        return null;
    }

    private function start(Run $run): ?int
    {
        if (($state = $this->state($run)) === null) {
            return self::PAUSE;
        }
        if (! isset($run->data['sent'])) {
            if ($state === 'running' || $state === 'starting') {
                return self::note($run, 'is_on');
            }
            throw_if($state === 'stopping', new Refused('stopping'));
            $this->switch($run, 'start');

            return self::LOOK;
        }

        return $this->up($run, $state);
    }

    /** @param array<string, mixed> $step */
    private function stop(Run $run, array $step): ?int
    {
        if (($state = $this->state($run)) === null) {
            return self::PAUSE;
        }
        if ($state === 'offline') {
            return isset($run->data['sent']) ? null : self::note($run, 'is_off');
        }
        if (! isset($run->data['sent'])) {
            if (($wait = $this->countdown($run, $step, $state)) !== null) {
                return $wait;
            }
            $this->switch($run, 'stop');
        }
        throw_if(time() - $run->data['sent'] > self::SLOW, new Refused('not_off'));

        return self::LOOK;
    }

    /** @param array<string, mixed> $step */
    private function restart(Run $run, array $step): ?int
    {
        if (($state = $this->state($run)) === null) {
            return self::PAUSE;
        }
        if (! isset($run->data['sent'])) {
            // Somebody wanted it off; a restart is not the one to change that.
            if ($state === 'offline') {
                return self::note($run, 'is_off');
            }
            if (($wait = $this->countdown($run, $step, $state)) !== null) {
                return $wait;
            }
            $this->switch($run, 'restart');

            return self::LOOK;
        }

        return $this->up($run, $state);
    }

    /** @param array<string, mixed> $step */
    private function backup(Run $run, array $step): ?int
    {
        if (! isset($run->data['backup'])) {
            if ($this->state($run) === null) {
                return self::PAUSE;
            }
            try {
                $run->data = ['backup' => $this->backups->setIgnoredFiles([])->initiate($this->server, mb_substr($this->name($run), 0, 150).' '.now()->format('Y-m-d H:i'), $step['room'])->uuid];
            } catch (TooManyBackupsException) {
                throw new Refused('backups_full');
            } catch (TooManyRequestsHttpException) {
                throw new Refused('backups_fast');
            } catch (DaemonConnectionException) {
                throw new Refused('unsure');
            }

            return self::LOOK;
        }
        $backup = Backup::query()->where('uuid', $run->data['backup'])->first();
        throw_if($backup === null || $backup->completed_at !== null && ! $backup->is_successful, new Refused('backup'));
        if ($backup->completed_at !== null) {
            self::tell($run, ['bytes' => $backup->bytes]);

            return null;
        }
        throw_if($backup->created_at->lt(now()->subSeconds(self::BACKUP)), new Refused('backup_slow'));

        return self::LOOK * 2;
    }

    /** @param array<string, mixed> $step */
    private function files(Run $run, array $step): ?int
    {
        if ($this->state($run) === null) {
            return self::PAUSE;
        }
        $old = Old::find($this->server, $step);
        if ($old['files'] === []) {
            return self::note($run, 'no_files');
        }
        Old::delete($this->server, $step, $old['files']);
        self::tell($run, ['count' => count($old['files']), 'bytes' => array_sum(array_column($old['files'], 'size')), 'more' => $old['more']]);

        return null;
    }

    /** @param array<string, mixed> $step */
    private function web(Run $run, array $step): ?int
    {
        self::tell($run, ['host' => Shape::host($step['url'])]);
        $status = Web::call($step, $this->values($run, $step));
        self::tell($run, ['code' => $status]);
        throw_if($status < 200 || $status > 299, new Refused('answer', about: ['code' => $status]));

        return null;
    }

    /** @param array<string, mixed> $step */
    private function mail(Run $run, array $step): ?int
    {
        $reader = Letter::reader($this->server, $step, Rule::query()->find($run->rule_id)?->user());
        throw_if($reader === null, new Refused('no_person'));
        self::tell($run, ['name' => Letter::shortened($reader)]);
        throw_unless(Letter::send($reader, $this->server, $this->name($run), Web::fill($step['text'], $this->values($run, $step))), new Refused('mails'));

        return null;
    }

    /** @param array<string, mixed> $step */
    private function wait(Run $run, array $step): ?int
    {
        $run->data = ['until' => $until = $run->data['until'] ?? time() + $step['seconds']];

        return $until > time() ? $until - time() : null;
    }

    /** "If … otherwise": goes to one side, or past both when the answer is not known. @param array<string, mixed> $step */
    private function if(Run $run, array $step): ?int
    {
        if (($now = $this->look($run, $step['if'])) === false) {
            return self::PAUSE;
        }
        $judged = Cond::judge($step['if'], $step['match'], $this->server, $this->user, $now, now()->toImmutable());
        $took = $judged['good'] === null ? 'neither' : ($judged['good'] ? 'then' : 'else');
        self::tell($run, ['took' => $took, 'checks' => $judged['checks'], 'status' => 'done', 'to' => time()]);
        $run->step = match ($took) {
            'then' => $run->step + 1,
            // The first step of the other side stands after the jump that ends this one.
            'else' => $step['other'],
            default => $step['end'],
        };
        $run->data = [];

        // Not "null": that would close the step that now stands there.
        return 0;
    }

    /** "Wait until …, but no longer than": what is not known counts as not yet. @param array<string, mixed> $step */
    private function await(Run $run, array $step): ?int
    {
        // The time runs from the first look on, also while the node is silent.
        $until = $run->data['until'] ?? time() + $step['minutes'] * 60;
        $run->data = ['until' => $until] + $run->data;
        if (($now = $this->look($run, $step['if'])) === false && time() < $until) {
            return max(1, min(self::PAUSE, $until - time()));
        }
        $judged = Cond::judge($step['if'], $step['match'], $this->server, $this->user, $now ?: null, now()->toImmutable());
        self::tell($run, ['checks' => $judged['checks'], 'seconds' => $step['minutes'] * 60]);
        if ($judged['good'] === true) {
            return null;
        }
        if (time() >= $until) {
            throw_unless($step['go_on'], new Refused('not_in_time'));
            // "Go on anyway" is what was asked for, so it is no failure.
            self::tell($run, ['note' => 'not_in_time']);

            return null;
        }

        return max(1, min(self::PAUSE, $until - time()));
    }

    /**
     * What the node says, when a condition needs it. False: it is silent and there is still time to ask again.
     *
     * @param list<array<string, mixed>> $conditions
     * @return array{state: string, uptime: int, cpu: float, memory: int, disk: int}|false|null
     */
    private function look(Run $run, array $conditions): array|false|null
    {
        if (! Cond::needsNode($conditions)) {
            return null;
        }
        try {
            return Node::details($this->server);
        } catch (DaemonConnectionException) {
            $data = $run->data;
            $data['silent'] = ($data['silent'] ?? 0) + 1;
            $run->data = $data;

            // Given up asking: then the answer is "not known".
            return $data['silent'] >= self::TRIES ? null : false;
        }
    }

    /** The other rule goes its own way, with the rights of the person this run acts for. @param array<string, mixed> $step */
    private function rule(Run $run, array $step): ?int
    {
        $rule = Rule::query()->where('server_id', $this->server->id)->find($step['rule']);
        throw_if($rule === null, new Refused('rule'));
        self::tell($run, ['name' => $rule->name]);
        if (! isset($run->data['run'])) {
            throw_if($run->depth >= Begin::DEPTH, new Refused('deep'));
            throw_unless(array_all(Shape::rights($rule->steps), fn (string $right): bool => $this->user->can($right, $this->server)), new Refused('rights'));
            $begun = Begin::now($rule, $this->server, $this->user, ['type' => 'rule', 'name' => $this->name($run), 'run' => $run->id, 'chain' => [...($run->why['chain'] ?? []), $run->rule_id], 'as' => $run->why['as'] ?? 'manage'], "r:$run->id:$run->step", $run->depth + 1);
            throw_if($begun === null, new Refused('rule_busy'));
            $run->data = ['run' => $begun->id];

            return self::LOOK;
        }
        $other = Run::query()->find($run->data['run']);
        if ($other?->status === 'running') {
            return self::LOOK;
        }
        throw_if($other?->status !== 'done', new Refused('rule_failed'));

        return null;
    }

    /**
     * Seconds to wait while the players are warned; null when it is time.
     *
     * @param array<string, mixed> $step
     */
    private function countdown(Run $run, array $step, string $state): ?int
    {
        if ($step['ahead'] === 0) {
            return null;
        }
        $data = $run->data;
        $data['until'] ??= time() + $step['ahead'] * 60;
        $left = $data['until'] - time();
        $next = array_values(array_filter(self::WARN, fn (int $at): bool => $at <= $step['ahead'] * 60 && $at < ($data['warned'] ?? PHP_INT_MAX)));
        if ($left <= 0) {
            return null;
        }
        // The queue may come a little late. Then the last warning that still fits is given, and the ones it missed are not.
        $now = array_values(array_filter($next, fn (int $at): bool => $at >= $left - 1));
        if ($now !== []) {
            $data['warned'] = min($now);
            if ($state === 'running') {
                $this->say(self::spoken($step, str_replace('{time}', self::time($left >= $data['warned'] - 5 ? $data['warned'] : $left, $this->user->language), $step['text'])));
            }
        }
        $run->data = $data;
        $then = max([0, ...array_filter($next, fn (int $at): bool => $at < ($data['warned'] ?? PHP_INT_MAX))]);

        return max(1, $data['until'] - $then - time());
    }

    private function up(Run $run, string $state): ?int
    {
        $sent = $run->data['sent'];
        // Only what began after the button was pressed counts as the new start.
        if ($state === 'running' && Node::details($this->server)['uptime'] <= (time() - $sent + 5) * 1000) {
            return null;
        }
        throw_if($state === 'offline' && time() - $sent > 60, new Refused('not_on'));
        throw_if(time() - $sent > self::SLOW, new Refused('slow_on'));

        return self::LOOK;
    }

    private function switch(Run $run, string $signal): void
    {
        $run->data = ['sent' => time()];
        try {
            $this->power->send($this->server, $signal);
        } catch (DaemonConnectionException) {
            throw new Refused('unsure');
        }
        Cache::forget("resources:{$this->server->uuid}");
    }

    private function say(string $command): void
    {
        Said::add($this->server->id, $command);
        try {
            $this->commands->send($this->server, $command);
        } catch (HttpException $problem) {
            throw new Refused($problem->getStatusCode() === 502 ? 'off' : 'unsure');
        }
    }

    /** Null when the node is silent and there is still time to ask again. */
    private function state(Run $run): ?string
    {
        try {
            $state = Node::state($this->server);
        } catch (DaemonConnectionException) {
            $data = $run->data;
            $data['silent'] = ($data['silent'] ?? 0) + 1;
            throw_if($data['silent'] >= self::TRIES, new Refused('node'));
            $run->data = $data;

            return null;
        }
        if (isset($run->data['silent'])) {
            $run->data = array_diff_key($run->data, ['silent' => 0]);
        }

        return $state;
    }

    private function name(Run $run): string
    {
        return (string) Rule::query()->whereKey($run->rule_id)->value('name');
    }

    /** @param array<string, mixed> $step @return array<string, string> */
    private function values(Run $run, array $step): array
    {
        return ['server' => $this->server->name, 'rule' => $this->name($run), 'line' => (string) ($step['heard'] ?? ''), 'time' => now()->format('Y-m-d H:i').' UTC'];
    }

    /** @param array<string, mixed> $step */
    private static function spoken(array $step, string $text): string
    {
        return str_replace('{text}', $text, $step['with']);
    }

    private static function time(int $seconds, ?string $language): string
    {
        return (string) trans('ext-automation::said.'.($seconds >= 60 ? 'minutes' : 'seconds'), ['count' => $seconds >= 60 ? (int) round($seconds / 60) : $seconds], $language ?? 'en');
    }

    /** @param array<string, mixed> $step @param array<string, string|int> $about */
    private function failed(Run $run, array $step, string $note, array $about): int
    {
        self::tell($run, $about);

        return $step['go_on'] ? self::close($run, 'failed', $note) : self::end($run, 'failed', $note);
    }

    /**
     * Where the log speaks of the step that is now. A branch steps over some, so the log says for which step each entry is; runs begun with
     * 1.0.3 say nothing, and there the place is the step.
     */
    private static function entry(Run $run): int
    {
        for ($place = count($run->log) - 1; $place >= 0; $place--) {
            if (($run->log[$place]['at'] ?? $place) === $run->step) {
                return $place;
            }
        }

        return count($run->log);
    }

    /** @param array<string, mixed> $step */
    private static function open(Run $run, array $step): void
    {
        if (self::entry($run) === count($run->log)) {
            $run->log = [...$run->log, ['type' => $step['type'] === 'if' ? 'branch' : $step['type'], 'status' => 'running', 'from' => time(), 'at' => $run->step] + array_intersect_key($step, array_flip(['text', 'ahead', 'seconds', 'folder', 'pattern']))];
        }
    }

    /** Nothing had to be done, and why. */
    private static function note(Run $run, string $note): ?int
    {
        self::tell($run, ['note' => $note]);

        return null;
    }

    /** @param array<string, mixed> $about */
    private static function tell(Run $run, array $about): void
    {
        $log = $run->log;
        $place = self::entry($run);
        $log[$place] = $about + ($log[$place] ?? []);
        $run->log = $log;
    }

    private static function close(Run $run, string $status, ?string $note = null): int
    {
        self::tell($run, ['status' => $status, 'to' => time()] + ($note === null ? [] : ['note' => $note]));
        $run->step++;
        $run->data = [];

        return 0;
    }

    /** Ends the whole run. */
    public static function end(Run $run, string $status, ?string $note): int
    {
        if ($status !== 'done' && ($run->log[self::entry($run)]['status'] ?? null) === 'running') {
            self::tell($run, ['status' => $status, 'to' => time()] + ($note === null ? [] : ['note' => $note]));
        }
        // A line of the console can hold an address or a key.
        $run->steps = array_map(fn (array $one): array => array_diff_key($one, ['heard' => 0]), $run->steps);
        $bad = array_any($run->log, fn (array $one): bool => $one['status'] === 'failed');
        // Going on after a step that did not work is fine, saying that everything worked is not.
        $run->fill(['status' => $status === 'done' && $bad ? 'failed' : $status, 'note' => $note ?? ($status === 'done' && $bad ? 'some' : null), 'finished_at' => now()]);

        return 0;
    }
}
