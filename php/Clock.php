<?php

declare(strict_types=1);

namespace Automation;

use Illuminate\Support\Facades\DB;
use Pterodactyl\Models\Server;
use Throwable;

/** Every minute: the rules with a time. */
final class Clock
{
    /** The panel was away for longer than this: then the time is left out. Nobody expects a restart hours later. */
    private const int LATE = 600;

    /** Seconds that have to be left to begin asking a game. */
    private const int GAME = 15;

    /** Whether tick() has anything to do: a run on its way, or a time that has come. One query. */
    public static function waits(): bool
    {
        try {
            $now = now()->format('Y-m-d H:i:s');

            return (bool) DB::selectOne('select exists(select 1 from automation_runs where status = ?) or exists(select 1 from automation_rules where `on` = 1 and kind = ? and next_at <= ?) or exists(select 1 from automation_rules where kind = ? and plus_on = 1 and plus_kind = ? and next_at <= ?) as yes', ['running', 'time', $now, Rule::NEWER, 'time', $now])->yes;
        } catch (Throwable) {
            // The tables are not there yet, or not any more.
            return false;
        }
    }

    /**
     * The rules whose time has come. A rule that is not reached stays due and comes with the next minute; its time is what the table says,
     * however late it is looked at. Those that need no node go first.
     */
    public static function tick(?float $until = null): void
    {
        Work::wake();
        $late = static fn (): bool => $until !== null && microtime(true) > $until;
        [$asking, $quick] = Rule::query()->live(['time'])->where('next_at', '<=', now())->orderBy('next_at')->limit(500)->get()
            ->partition(fn (Rule $rule): bool => isset($rule->only['state']) || Cond::needsNode($rule->only['check'] ?? []));
        foreach ($quick as $rule) {
            if ($late()) {
                return;
            }
            rescue(fn () => self::due($rule));
        }
        if ($asking->isEmpty() || $late()) {
            return;
        }
        // Each node is asked once, side by side, however many rules wait for its servers.
        $servers = Server::query()->with('node')->whereIn('id', $asking->pluck('server_id')->unique())->get()->keyBy('id');
        Begin::$states = Node::all($servers->pluck('node')->filter()->unique('id')->values());
        try {
            // The servers of nodes that answered first.
            foreach ($asking->sortByDesc(fn (Rule $rule): bool => isset(Begin::$states[(string) $servers->get($rule->server_id)?->uuid])) as $rule) {
                if ($late()) {
                    return;
                }
                // A game may take a while to say how many play. Without that much time left, the rule waits for the next minute.
                if ($until !== null && $until - microtime(true) < self::GAME && Cond::asksGame($rule->only['check'] ?? [])) {
                    continue;
                }
                rescue(fn () => self::due($rule));
            }
        } finally {
            Begin::$states = null;
        }
    }

    /** Whether the night has anything to tidy. */
    public static function old(): bool
    {
        try {
            return Run::query()->exists() || Watched::query()->exists();
        } catch (Throwable) {
            return false;
        }
    }

    private static function due(Rule $rule): void
    {
        $due = $rule->next_at;
        // The owner may have made the shortest pause longer since the rule was saved.
        $next = $rule->following(max(now()->toImmutable(), $due->addMinutes(Limits::shortest())->subSecond()));
        // Whoever moves the time on has it; a second scheduler finds it moved.
        if (Rule::query()->whereKey($rule->id)->where($rule->switch(), true)->where('next_at', $due)->update(['next_at' => Rule::stored($next)]) === 0) {
            return;
        }
        $why = ['type' => 'time', 'at' => $due->toAtomString()];
        $mark = 't:'.$due->getTimestamp();
        if ($due->lt(now()->subSeconds(self::LATE))) {
            Begin::skipped($rule, $why, $mark, 'missed');

            return;
        }
        Begin::$moment = $due->toImmutable();
        try {
            Begin::rule($rule, $why, $mark);
        } finally {
            Begin::$moment = null;
        }
    }

    /** Every night: what is too old, and of each rule only so much. */
    public static function tidy(): void
    {
        Run::query()->where('status', '!=', 'running')->where('started_at', '<', now()->subDays(Limits::days()))->delete();
        foreach (Run::query()->groupBy('rule_id')->havingRaw('count(*) > ?', [self::KEPT])->pluck('rule_id') as $id) {
            $last = Run::query()->where('rule_id', $id)->latest('id')->skip(self::KEPT)->value('id');
            Run::query()->where('rule_id', $id)->where('status', '!=', 'running')->where('id', '<=', $last)->delete();
        }
        Watched::query()->whereNotIn('server_id', Rule::query()->live(Eyes::KINDS)->select('server_id'))->delete();
    }

    /** Runs kept of one rule. */
    private const int KEPT = 200;
}
