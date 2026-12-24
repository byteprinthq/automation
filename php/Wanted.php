<?php

declare(strict_types=1);

namespace Automation;

use Carbon\CarbonImmutable;
use Pterodactyl\Models\ActivityLog;
use Pterodactyl\Models\Schedule;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\Task;

/** Did somebody switch this server off? The node does not say why a server went off, so the panel's own records have to. */
final class Wanted
{
    public static function off(Server $server, CarbonImmutable $from, CarbonImmutable $to): bool
    {
        $between = [$from, $to->addSeconds(5)];
        $stop = trim((string) $server->egg->config_stop);
        $said = fn (mixed $command): bool => is_string($command) && $stop !== '' && ltrim(trim($command), '/') === ltrim($stop, '/');
        $written = ActivityLog::query()->whereBetween('timestamp', $between)
            ->whereIn('event', ['server:power.stop', 'server:power.restart', 'server:power.kill', 'server:console.command'])
            ->whereHas('subjects', fn ($query) => $query->where('subject_type', $server->getMorphClass())->where('subject_id', $server->id))->get();
        if ($written->contains(fn (ActivityLog $one): bool => $one->event !== 'server:console.command' || $said($one->properties['command'] ?? null))) {
            return true;
        }

        // The panel's schedules leave no word in its records.
        return Schedule::query()->where('server_id', $server->id)->where(fn ($query) => $query->where('is_processing', true)->orWhere('last_run_at', '>=', $between[0]))->with('tasks')->get()
            ->contains(fn (Schedule $schedule): bool => $schedule->tasks->contains(fn (Task $task): bool => $task->action === Task::ACTION_POWER && $task->payload !== 'start' || $task->action === Task::ACTION_COMMAND && $said($task->payload)));
    }
}
