<?php

declare(strict_types=1);

namespace Automation;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** One short piece of a run; the next one follows by itself. */
final class Work implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue;

    /** A piece is never done again: a command that went out twice cannot be taken back. */
    public int $tries = 3;

    /** The worker of the panel stops everything after 60 seconds. */
    public int $timeout = 55;

    public string $queue = 'standard';

    public mixed $delay = null;

    public function __construct(private readonly int $run, private readonly int $turn) {}

    public function handle(Steps $steps): void
    {
        gc_collect_cycles(); // What the jobs before left lying. PHP itself waits with that until the worker is nearly full.
        Limits::read();
        $run = Run::query()->find($this->run);
        // A queue that cannot wait would come at once; then the minute brings it back when it is time.
        if ($run === null || $run->status !== 'running' || $run->turn !== $this->turn || $run->wake_at?->gt(now()->addSeconds(3))) {
            return;
        }
        // Whoever turns the number has the piece. Everybody else finds another number.
        $mine = Run::query()->whereKey($run->id)->where('turn', $this->turn)->where('status', 'running')->whereNull('busy_at')->update(['turn' => $this->turn + 1, 'busy_at' => now()]);
        if ($mine === 0) {
            return;
        }
        $run->refresh();
        $wait = $steps->go($run);
        $run->fill(['busy_at' => null, 'wake_at' => $run->status === 'running' ? now()->addSeconds($wait) : null]);
        // "cancel" may have been set meanwhile and is not ours to write.
        $run->syncOriginalAttribute('cancel')->save();
        if ($run->status === 'running') {
            self::next($run, $wait);
        } elseif ($run->status === 'failed') {
            rescue(fn () => Letter::failed($run));
        }
    }

    public static function next(Run $run, int $seconds = 0): void
    {
        $job = new self($run->id, $run->turn);
        $job->delay = $seconds > 0 ? $seconds : null;
        dispatch($job);
    }

    /** Every minute: what the queue lost goes on, and what broke off in the middle ends with a word about it. */
    public static function wake(): void
    {
        foreach (Run::query()->where('status', 'running')->where('busy_at', '<', now()->subMinutes(3))->get() as $run) {
            Steps::end($run, 'failed', 'lost');
            $run->fill(['busy_at' => null, 'wake_at' => null])->save();
            rescue(fn () => Letter::failed($run));
        }
        // A worker that is started anew can lose the piece it was about to take. The same number again: if the first one comes after all, only one counts.
        foreach (Run::query()->where('status', 'running')->whereNull('busy_at')->where('wake_at', '<', now()->subSeconds(15))->get() as $run) {
            self::next($run);
        }
    }
}
