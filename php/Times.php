<?php

declare(strict_types=1);

namespace Automation;

use Cron\CronExpression;
use DateTimeImmutable;
use DateTimeZone;

/**
 * When a rule is due. Every time stands on the wall of its time zone, so 04:00 stays 04:00 when the clocks change. A time that a change of the clocks
 * leaves out comes an hour later; one that comes twice counts once.
 *
 * {kind: daily, times}; {kind: weekly, days: 0-6 (0 Sunday), times}; {kind: monthly, day: 1-31 or 0 for the last, times}
 * {kind: minutes, every: 5-30}; {kind: hours, every: 1-12, minute}; {kind: cron, cron}; all with a zone
 */
final class Times
{
    /** @param array<string, mixed> $at */
    public static function next(array $at, DateTimeImmutable $after): DateTimeImmutable
    {
        $zone = new DateTimeZone($at['zone']);
        $here = $after->setTimezone($zone);
        if ($at['kind'] === 'minutes') {
            return self::step($here, $at['every'] * 60, 0);
        }
        if ($at['kind'] === 'hours' && $at['every'] === 1) {
            return self::step($here, 3600, $at['minute'] * 60);
        }
        if ($at['kind'] === 'cron') {
            $next = DateTimeImmutable::createFromInterface((new CronExpression($at['cron']))->getNextRunDate($here, 0, false, $at['zone']));
            // When the clocks go back, half past two comes twice. Who named an hour means one of them; "every half hour" means both.
            if (preg_match('/^[\d,]+\s+[\d,]+\s/', $at['cron']) === 1 && $next->setTimestamp($next->getTimestamp() - 3600)->format('Y-m-d H:i') === $next->format('Y-m-d H:i')) {
                return self::next($at, $next);
            }

            return self::utc($next);
        }
        $times = $at['kind'] === 'hours' ? array_map(fn (int $hour): string => sprintf('%02d:%02d', $hour, $at['minute']), range(0, 23, $at['every'])) : $at['times'];
        sort($times);
        // Noon is on the wall on every day, midnight is not everywhere.
        for ($day = $here->setTime(12, 0), $tries = 0; $tries < 800; $day = $day->modify('+1 day'), $tries++) {
            if (! self::fits($at, $day)) {
                continue;
            }
            foreach ($times as $time) {
                [$hour, $minute] = array_map(intval(...), explode(':', $time));
                $moment = $day->setTime($hour, $minute);
                if ($moment > $after) {
                    return self::utc($moment);
                }
            }
        }

        throw new Refused('never');
    }

    /** @param array<string, mixed> $at @return list<DateTimeImmutable> */
    public static function several(array $at, DateTimeImmutable $after, int $count): array
    {
        $all = [];
        while (count($all) < $count) {
            $all[] = $after = self::next($at, $after);
        }

        return $all;
    }

    /** The shortest pause between two of the next times, in minutes. @param array<string, mixed> $at */
    public static function pause(array $at, DateTimeImmutable $from): int
    {
        $all = array_map(fn (DateTimeImmutable $one): int => $one->getTimestamp(), self::several($at, $from, 30));
        $pauses = array_map(fn (int $a, int $b): int => $b - $a, array_slice($all, 0, -1), array_slice($all, 1));

        return intdiv(min($pauses), 60);
    }

    /** @param array<string, mixed> $at */
    private static function fits(array $at, DateTimeImmutable $day): bool
    {
        return match ($at['kind']) {
            'weekly' => in_array((int) $day->format('w'), $at['days'], true),
            // The 31st of a short month is its last day.
            'monthly' => (int) $day->format('j') === ($at['day'] === 0 ? (int) $day->format('t') : min($at['day'], (int) $day->format('t'))),
            default => true,
        };
    }

    private static function step(DateTimeImmutable $here, int $seconds, int $shift): DateTimeImmutable
    {
        $wall = $here->getTimestamp() + $here->getOffset() - $shift;
        $ahead = $seconds - ($wall % $seconds + $seconds) % $seconds;

        return self::utc($here->setTimestamp($here->getTimestamp() + $ahead));
    }

    private static function utc(DateTimeImmutable $date): DateTimeImmutable
    {
        return $date->setTimezone(new DateTimeZone('UTC'));
    }
}
