<?php

declare(strict_types=1);

namespace Automation;

use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;

/** The look at the servers, in the queue: it asks nodes and games. One at a time. */
final class Looking implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;

    public int $tries = 1;

    /** The worker of the panel stops everything after 60 seconds. */
    public int $timeout = 55;

    /** A worker that died leaves no lock behind for longer. */
    public int $uniqueFor = 120;

    public string $queue = 'standard';

    /** Seconds of work, after which nothing new is asked: the one worker of the panel has others waiting. */
    private const int BUDGET = 20;

    public function handle(): void
    {
        gc_collect_cycles(); // What the jobs before left lying. PHP itself waits with that until the worker is nearly full.
        Limits::read();
        Eyes::look(microtime(true) + self::BUDGET);
    }
}
