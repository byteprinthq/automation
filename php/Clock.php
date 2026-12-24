<?php

declare(strict_types=1);

namespace Automation;

use Illuminate\Support\Facades\DB;
use Throwable;

/** Every minute: the rules with a time. */
final class Clock
{
    /** The panel was away for longer than this: then the time is left out. Nobody expects a restart hours later. */
    private const int LATE = 600;

    /** Whether tick() has anything to do: a run on its way, or a time that has come. One query. */
    public static function waits(): bool
    {
        try {
            return (bool) DB::selectOne('select exists(select 1 from automation_runs where status = ?) or exists(select 1 from automation_rules where `on` = 1 and kind = ? and next_at <= ?) as yes', ['running', 'time', now()->format('Y-m-d H:i:s')])->yes;
        } catch (Throwable) {
            // The tables are not there yet, or not any more.
            return false;
        }
    }

    public static function tick(): void
    {
        Work::wake();
        foreach (Rule::query()->where('on', true)->where('kind', 'time')->where('next_at', '<=', now())->orderBy('next_at')->limit(500)->get() as $rule) {
            rescue(fn () => self::due($rule));
        }
    }

    private static function due(Rule $rule): void
    {
        $due = $rule->next_at;
        // The owner may have made the shortest pause longer since the rule was saved.
        $next = Times::next($rule->starts['at'], max(now()->toImmutable(), $due->addMinutes(Limits::shortest())->subSecond()));
        // Whoever moves the time on has it; a second scheduler finds it moved.
        if (Rule::query()->whereKey($rule->id)->where('on', true)->where('next_at', $due)->update(['next_at' => Rule::stored($next)]) === 0) {
            return;
        }
        $why = ['type' => 'time', 'at' => $due->toAtomString()];
        $mark = 't:'.$due->getTimestamp();
        if ($due->lt(now()->subSeconds(self::LATE))) {
            Begin::skipped($rule, $why, $mark, 'missed');

            return;
        }
        Begin::rule($rule, $why, $mark);
    }

    /** Every night: what is too old, and of each rule only so much. */
    public static function tidy(): void
    {
        Run::query()->where('status', '!=', 'running')->where('started_at', '<', now()->subDays(Limits::days()))->delete();
        foreach (Run::query()->groupBy('rule_id')->havingRaw('count(*) > ?', [self::KEPT])->pluck('rule_id') as $id) {
            $last = Run::query()->where('rule_id', $id)->latest('id')->skip(self::KEPT)->value('id');
            Run::query()->where('rule_id', $id)->where('status', '!=', 'running')->where('id', '<=', $last)->delete();
        }
        Watched::query()->whereNotIn('server_id', Rule::query()->where('on', true)->whereIn('kind', Eyes::KINDS)->select('server_id'))->delete();
    }

    /** Runs kept of one rule. */
    private const int KEPT = 200;
}
