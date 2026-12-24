<?php

declare(strict_types=1);

namespace Automation;

use Pterodactyl\Models\Schedule;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\Task;

/** The panel's own schedules, written as rules. They stay as they are. */
final class Copy
{
    /** @return list<array<string, mixed>> */
    public static function of(Server $server): array
    {
        $all = [];
        foreach (Schedule::query()->where('server_id', $server->id)->with(['tasks' => fn ($query) => $query->orderBy('sequence_id')])->orderBy('name')->get() as $schedule) {
            $steps = [];
            $left = $skips = [];
            foreach ($schedule->tasks as $task) {
                // What the panel calls the time offset is a pause before the task. One step more than a rule may have is enough to be told so.
                for ($pause = $task->time_offset; $pause >= 5 && $steps !== [] && count($steps) <= Shape::STEPS; $pause -= 7200) {
                    $steps[] = ['type' => 'wait', 'seconds' => max(5, min(7200, $pause)), 'go_on' => false];
                }
                $payload = trim((string) $task->payload);
                $step = match (true) {
                    $task->action === Task::ACTION_COMMAND => ['type' => 'command', 'text' => $payload],
                    $task->action === Task::ACTION_BACKUP => ['type' => 'backup', 'room' => true], // as the schedules of the panel do it (RunTaskJob)
                    $task->action === Task::ACTION_POWER && in_array($payload, ['start', 'stop', 'restart'], true) => ['type' => $payload] + ($payload === 'start' ? [] : ['ahead' => 0]),
                    default => null,
                };
                if ($step === null) {
                    $left[] = $payload;

                    continue;
                }
                if ($task->action === Task::ACTION_BACKUP && $payload !== '') {
                    // Files the schedule leaves out of the backup. A rule backs up everything.
                    array_push($skips, ...array_values(array_filter(array_map(trim(...), explode("\n", $payload)))));
                }
                $steps[] = $step + ['go_on' => $task->continue_on_failure];
            }
            $rule = ['name' => mb_substr($schedule->name, 0, 80), 'when' => ['type' => 'time', 'at' => self::at($schedule, (string) config('app.timezone', 'UTC'))], 'only' => $schedule->only_when_online ? ['state' => 'on'] : [], 'steps' => $steps];
            try {
                $problem = null;
                Shape::starts($rule['when']);
                Shape::steps($steps);
            } catch (Refused $refused) {
                $problem = $refused->getMessage();
            }
            $all[] = ['id' => $schedule->id, 'active' => $schedule->is_active, 'left' => $left, 'skips' => $skips, 'problem' => $problem, 'rule' => $rule];
        }

        return $all;
    }

    /** A plain choice where there is one for these five fields. @return array<string, mixed> */
    public static function at(Schedule $schedule, string $zone): array
    {
        $fields = array_map(fn (mixed $field): string => trim((string) $field), [$schedule->cron_minute, $schedule->cron_hour, $schedule->cron_day_of_month, $schedule->cron_month, $schedule->cron_day_of_week]);
        [$minute, $hour, $day, $month, $week] = $fields;
        $number = fn (string $field): bool => preg_match('/^\d+$/', $field) === 1;
        $list = fn (string $field): bool => preg_match('/^\d+(,\d+)*$/', $field) === 1;
        $at = null;
        if ($month === '*' && $day === '*' && $week === '*' && $hour === '*' && preg_match('#^\*/(5|10|15|20|30)$#', $minute, $part) === 1) {
            $at = ['kind' => 'minutes', 'every' => (int) $part[1]];
        } elseif ($month === '*' && $day === '*' && $week === '*' && $number($minute) && preg_match('#^\*(?:/(1|2|3|4|6|8|12))?$#', $hour, $part) === 1) {
            $at = ['kind' => 'hours', 'every' => (int) ($part[1] ?? 1), 'minute' => (int) $minute];
        } elseif ($month === '*' && $number($minute) && $list($hour)) {
            $times = array_map(fn (string $one): string => sprintf('%02d:%02d', $one, $minute), explode(',', $hour));
            if ($day === '*') {
                $at = $week === '*' ? ['kind' => 'daily', 'times' => $times] : (($days = self::days($week)) !== [] ? ['kind' => 'weekly', 'days' => $days, 'times' => $times] : null);
            } elseif ($week === '*' && $number($day) && (int) $day <= 28) {
                $at = ['kind' => 'monthly', 'day' => (int) $day, 'times' => $times];
            }
        }

        return ($at ?? ['kind' => 'cron', 'cron' => implode(' ', $fields)]) + ['zone' => $zone];
    }

    /** The days of a field such as "1,3", "1-5" or "mon-fri", Sunday is 0. Nothing when it is something else. @return list<int> */
    private static function days(string $week): array
    {
        $names = ['sun' => '0', 'mon' => '1', 'tue' => '2', 'wed' => '3', 'thu' => '4', 'fri' => '5', 'sat' => '6'];
        $days = [];
        foreach (explode(',', strtr(strtolower($week), $names)) as $part) {
            if (preg_match('/^([0-7])(?:-([0-7]))?$/D', $part, $ends) !== 1 || (int) ($ends[2] ?? 7) < (int) $ends[1]) {
                return [];
            }
            array_push($days, ...array_map(fn (int $day): int => $day % 7, range((int) $ends[1], (int) ($ends[2] ?? $ends[1]))));
        }
        $days = array_values(array_unique($days));
        sort($days);

        return $days;
    }
}
