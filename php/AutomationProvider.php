<?php

declare(strict_types=1);

namespace Automation;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Translation\FileLoader;
use Pterodactyl\Events\Extensions\ExtensionRemoved;
use Pterodactyl\Events\Server\OperationCompleted;
use Pterodactyl\Extensions\ExtensionProvider;
use Pterodactyl\Models\Backup;
use Pterodactyl\Models\Server;
use Pterodactyl\Services\Extensions\ExtensionSettingDefinition as Setting;
use Pterodactyl\Services\Extensions\ExtensionSettingsDefinition;

final class AutomationProvider extends ExtensionProvider
{
    public function boot(): void
    {
        $this->loadExtensionTranslations();
        // The sentences for the activity log of the panel, which only reads its own files.
        $loader = $this->app->make('translator')->getLoader();
        if ($loader instanceof FileLoader) {
            $loader->addPath($this->extensionPath('resources', 'activity'));
        }
        $say = fn (string $key): string => (string) trans("ext-automation::settings.$key");
        $this->registerPermissions($say('rights'), ['view' => $say('right_view'), 'manage' => $say('right_manage'), 'run' => $say('right_run')]);
        $this->registerSettings(new ExtensionSettingsDefinition($this->settings(), [
            Setting::make('rules', 'rules', 20, ['integer', 'between:1,200'])->field('number')->label($say('rules'))->help($say('rules_help')),
            Setting::make('shortest', 'shortest', 5, ['integer', 'between:1,1440'])->field('number')->label($say('shortest'))->help($say('shortest_help')),
            Setting::make('actions', 'actions', Limits::ACTIONS)->multiselect(array_map(fn (string $one): array => ['value' => $one, 'label' => $say("action_$one")], Limits::ACTIONS))->label($say('actions'))->help($say('actions_help')),
            Setting::make('console', 'console', true, ['boolean'])->field('toggle')->label($say('console'))->help($say('console_help')),
            Setting::make('often', 'often', 20, ['integer', 'between:1,200'])->field('number')->label($say('often'))->help($say('often_help')),
            Setting::make('days', 'days', 30, ['integer', 'between:1,365'])->field('number')->label($say('days'))->help($say('days_help')),
        ]));
        // Only for our own addresses: routes nobody asks for make every page of the panel slower.
        if (OwnRoutes::needed($this->id())) {
            $this->registerApiRoutes();
        }
        $this->listenToServerOperations(self::operation(...));
        $this->registerSchedule(function (Schedule $schedule): void {
            // Nodes and games are never asked here: the schedules of all servers wait in this minute. The planner asks our tables and hands on.
            $schedule->call(static function (): void {
                Ticking::dispatch();
            })->everyMinute()->when(Clock::waits(...))->name('automation:clock')->withoutOverlapping(5);
            $schedule->call(static function (): void {
                Looking::dispatch();
            })->everyMinute()->when(Eyes::waits(...))->name('automation:eyes')->withoutOverlapping(5);
            // A minute of its own, so that the nightly work of all does not start at once.
            $schedule->call(Clock::tidy(...))->dailyAt(sprintf('04:%02d', crc32($this->id()) % 60))->when(Clock::old(...))->name('automation:tidy')->withoutOverlapping(60);
        });
        // The panel takes settings and rights back by itself, but not tables. The files are gone by then, so nothing of them is used here.
        Event::listen(static function (ExtensionRemoved $event): void {
            if ($event->identifier === 'automation') {
                foreach (['servers', 'runs', 'rules'] as $table) {
                    Schema::dropIfExists("automation_$table");
                }
                DB::table('migrations')->where('migration', 'like', '%_create_automation_tables')->delete();
            }
        });
    }

    private static function operation(OperationCompleted $event): void
    {
        if (in_array($event->operation, ['install', 'reinstall'], true)) {
            $server = Server::query()->where('uuid', $event->serverUuid)->first();
            if ($event->successful && $server !== null) {
                foreach (Rule::query()->where('server_id', $server->id)->live(['installed'])->get() as $rule) {
                    // The moment of this install: a second word about it begins nothing twice.
                    Begin::rule($rule, ['type' => 'installed'], 'i:'.($server->installed_at?->getTimestamp() ?? time()));
                }
            }

            return;
        }
        if ($event->operation !== 'backup') {
            return;
        }
        $backup = Backup::query()->where('uuid', $event->resourceUuid)->first();
        if ($backup === null) {
            return;
        }
        foreach (Rule::query()->where('server_id', $backup->server_id)->live(['backup'])->get() as $rule) {
            // A backup the rule made itself is not news to it.
            $own = Run::query()->where('rule_id', $rule->id)->where('status', 'running')->get()->contains(fn (Run $run): bool => ($run->data['backup'] ?? null) === $backup->uuid);
            if ($rule->starts['result'] === ($event->successful ? 'done' : 'failed') && ! $own) {
                Begin::rule($rule, ['type' => 'backup', 'name' => $backup->name, 'result' => $rule->starts['result']], "b:$backup->uuid");
            }
        }
    }
}
