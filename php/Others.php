<?php

declare(strict_types=1);

namespace Automation;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Pterodactyl\Models\Backup;
use Pterodactyl\Models\Schedule;
use Pterodactyl\Models\Server;
use Throwable;

/** Is somebody else at work on this server? Then a rule waits before it sends a command, switches it, backs it up or deletes files. */
final class Others
{
    /**
     * Where our other extensions write down what they are doing: the name the person reads, then the table. A table is read with the
     * columns `server_id`, `status` and `updated_at` unless it is said here otherwise.
     */
    public const array WORK = [
        'templates' => ['tplx_jobs'], 'eggs' => ['eggsx_changes'], 'versions' => ['versions_changes'], 'worlds' => ['worldx_jobs'], 'saves' => ['savex_jobs'],
        'rusttools' => ['rusttools_wipes'], 'importer' => ['impo_imports'], 'market' => ['market_changes', 'states' => ['running', 'undoing']],
        'backups-plus' => ['bakplus_runs', 'server' => 'uuid'], 'factorio' => ['factorio_changes', 'state' => 'state', 'time' => 'beat', 'unix' => true],
        'arktools' => ['arktl_jobs'], 'palworld' => ['palworld_jobs'], 'terraria' => ['terraria_changes', 'state' => 'state', 'time' => 'beat', 'unix' => true],
        'apps' => ['appsx_jobs', 'state' => 'state', 'time' => 'touched', 'unix' => true],
        // A row is there as long as folders are moved; "why" says what stopped it.
        'zomboidtools' => ['zomboidtools_moves', 'state' => 'why', 'states' => null, 'time' => 'beat', 'unix' => true],
    ];

    /** Longer than this nothing takes; the row was left behind. */
    private const int HOURS = 3;

    /** The name of who works here, or null. A question that could not be answered counts as work: whoever is about to change something waits. */
    public static function atWork(Server $server): ?string
    {
        try {
            $since = now()->subHours(self::HOURS);
            if (Backup::query()->where('server_id', $server->id)->whereNull('completed_at')->where('created_at', '>', now()->subHours(6))->exists()) {
                return 'backup';
            }
            if (Schedule::query()->where('server_id', $server->id)->where('is_processing', true)->where('updated_at', '>', $since)->exists()) {
                return 'schedule';
            }
        } catch (Throwable $problem) {
            report($problem);

            return 'unknown';
        }
        foreach (self::WORK as $name => $how) {
            try {
                if (self::busy($server, $how)) {
                    return $name;
                }
            } catch (Throwable $problem) {
                report($problem);

                return 'unknown';
            }
        }

        return null;
    }

    /** @param array<int|string, mixed> $how */
    private static function busy(Server $server, array $how): bool
    {
        $table = $how[0];
        if (! Schema::hasTable($table)) {
            return false;
        }
        $column = $how['server'] ?? 'server_id';
        $state = $how['state'] ?? 'status';
        $time = $how['time'] ?? 'updated_at';
        // A version of that extension with a table we do not know: it cannot be asked, which is said once a day.
        if (! Schema::hasColumns($table, [$column, $state, $time])) {
            if (Cache::add("automation:unknown:$table", true, 86400)) {
                Log::warning("automation: the table $table is not as expected, so work of that extension is not seen");
            }

            return false;
        }
        $since = now()->subHours(self::HOURS);

        return DB::table($table)->where($column, $column === 'uuid' ? $server->uuid : $server->id)
            ->when(array_key_exists('states', $how) && $how['states'] === null, fn ($query) => $query->whereNull($state), fn ($query) => $query->whereIn($state, $how['states'] ?? ['running']))
            ->where($time, '>', ($how['unix'] ?? false) ? $since->getTimestamp() : $since)->exists();
    }
}
