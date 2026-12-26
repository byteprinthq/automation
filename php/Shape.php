<?php

declare(strict_types=1);

namespace Automation;

use Cron\CronExpression;
use DateTimeZone;
use Pterodactyl\Models\Server;
use Throwable;
use Pterodactyl\Services\Extensions\ExtensionRepository;

/**
 * What a rule may look like. Everything that comes in goes through here and comes out with exactly the fields that are known.
 *
 * starts: {type: time, at: see Times} | on | off | crash | hand | {cpu|memory|disk, over: percent, minutes} | {console, text, ignore_chat} | {empty, minutes} | {backup, result: done|failed}
 * only:   {state: on|off, hours: {from, to}, days: 0-6, zone, limit: {times, minutes, tell}}, each only when wanted
 * steps:  {type, go_on, …}: command text | message text with | start | stop, restart ahead text with | backup room | files folder pattern days keep
 *         | web method url body | mail to: me|owner, text | wait seconds | rule rule
 */
final class Shape
{
    public const array KINDS = ['time', 'on', 'off', 'crash', 'cpu', 'memory', 'disk', 'console', 'empty', 'backup', 'hand'];

    public const array MEASURES = ['cpu', 'memory', 'disk'];

    public const int STEPS = 15;

    /** Folders of a server in which other extensions keep their things. They have a page and rights of their own, so no rule gets at them by the path. */
    private const array CLOSED = ['.appsx', '.arktools', '.backups-plus', '.cfxtools', '.factorio', '.files-uploads', '.games', '.market', '.network', '.rusttools', '.palworld', '.saves', '.templates', '.terraria', '.trash', '.versions', '.worlds', '.zomboidtools'];

    /** Programs have folders of these names themselves, so an extension of such a name closes nothing by it. */
    private const array PROGRAMS = ['cache', 'config', 'local', 'node', 'steam'];

    /** The list, and by the same rule the folder of every installed extension: ".<its id>". One added later is respected as well. @return list<string> */
    private static function folders(): array
    {
        try {
            $installed = app(ExtensionRepository::class)->discovered()->keys()->all();
        } catch (Throwable) {
            $installed = [];
        }

        return [...self::CLOSED, ...array_map(fn (string $id): string => ".$id", array_values(array_diff(array_map(strval(...), $installed), self::PROGRAMS)))];
    }

    /** What a person needs to have on the server for a step, by the names of the panel. */
    private const array RIGHTS = [
        'command' => ['control.console'], 'message' => ['control.console'], 'start' => ['control.start'], 'stop' => ['control.stop'], 'restart' => ['control.restart'],
        'backup' => ['backup.create'], 'files' => ['file.read', 'file.delete'], 'web' => [], 'mail' => [], 'wait' => [], 'rule' => [],
    ];

    /** @param array<array-key, mixed> $in @return array<string, mixed> */
    public static function starts(array $in): array
    {
        $type = $in['type'] ?? null;
        self::must(in_array($type, self::KINDS, true), 'when');
        self::must($type !== 'console' || Limits::console(), 'console_off');

        return ['type' => $type] + match (true) {
            $type === 'time' => ['at' => self::at(is_array($in['at'] ?? null) ? $in['at'] : [])],
            in_array($type, self::MEASURES, true) => ['over' => self::number($in['over'] ?? null, 1, $type === 'cpu' ? 1000 : 100, 'over'), 'minutes' => self::number($in['minutes'] ?? null, 1, 240, 'minutes')],
            $type === 'console' => ['text' => self::text($in['text'] ?? null, 3, 120, 'text'), 'ignore_chat' => ($in['ignore_chat'] ?? true) !== false],
            $type === 'empty' => ['minutes' => self::number($in['minutes'] ?? null, 5, 1440, 'minutes')],
            $type === 'backup' => ['result' => self::one($in['result'] ?? null, ['done', 'failed'], 'when')],
            default => [],
        };
    }

    /** @param array<array-key, mixed> $in @return array<string, mixed> */
    public static function at(array $in): array
    {
        $kind = self::one($in['kind'] ?? null, ['daily', 'weekly', 'monthly', 'minutes', 'hours', 'cron'], 'time');
        $at = ['kind' => $kind, 'zone' => self::zone($in['zone'] ?? null)];
        if ($kind === 'minutes') {
            $at['every'] = self::one($in['every'] ?? null, [5, 10, 15, 20, 30], 'time');
        } elseif ($kind === 'hours') {
            $at += ['every' => self::one($in['every'] ?? null, [1, 2, 3, 4, 6, 8, 12], 'time'), 'minute' => self::number($in['minute'] ?? 0, 0, 59, 'time')];
        } elseif ($kind === 'cron') {
            $cron = is_string($in['cron'] ?? null) ? trim($in['cron']) : '';
            self::must(strlen($cron) <= 100 && count(preg_split('/\s+/', $cron) ?: []) === 5 && CronExpression::isValidExpression($cron), 'time');
            $at['cron'] = $cron;
        } else {
            $times = array_values(array_unique(is_array($in['times'] ?? null) ? $in['times'] : [], SORT_REGULAR));
            self::must($times !== [] && count($times) <= 12 && array_all($times, fn (mixed $time): bool => is_string($time) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/D', $time) === 1), 'time');
            sort($times);
            $at['times'] = $times;
            if ($kind === 'weekly') {
                $at['days'] = self::days($in['days'] ?? null);
            } elseif ($kind === 'monthly') {
                $at['day'] = self::number($in['day'] ?? null, 0, 31, 'time');
            }
        }
        try {
            self::must(Times::pause($at, now()->toImmutable()) >= Limits::shortest(), 'too_often', ['minutes' => Limits::shortest()]);
        } catch (\RuntimeException $problem) {
            throw $problem instanceof Refused ? $problem : new Refused('never');
        }

        return $at;
    }

    /** @param array<array-key, mixed> $in @return array<string, mixed> */
    public static function only(array $in): array
    {
        $only = [];
        if (($in['state'] ?? null) !== null) {
            $only['state'] = self::one($in['state'], ['on', 'off'], 'only');
        }
        if (is_array($in['hours'] ?? null)) {
            $only['hours'] = [];
            foreach (['from', 'to'] as $end) {
                $time = $in['hours'][$end] ?? null;
                self::must(is_string($time) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/D', $time) === 1, 'hours');
                $only['hours'][$end] = $time;
            }
            self::must($only['hours']['from'] !== $only['hours']['to'], 'hours');
        }
        if (is_array($in['days'] ?? null)) {
            $only['days'] = self::days($in['days']);
        }
        if (isset($only['hours']) || isset($only['days'])) {
            $only['zone'] = self::zone($in['zone'] ?? null);
        }
        if (is_array($in['limit'] ?? null)) {
            $only['limit'] = ['times' => self::number($in['limit']['times'] ?? null, 1, 50, 'limit'), 'minutes' => self::number($in['limit']['minutes'] ?? null, 1, 10080, 'limit'), 'tell' => ($in['limit']['tell'] ?? false) === true];
        }

        return $only;
    }

    /** @param array<array-key, mixed> $in @return list<array<string, mixed>> */
    public static function steps(array $in): array
    {
        self::must($in !== [] && count($in) <= self::STEPS && array_is_list($in), 'steps');
        $steps = [];
        foreach ($in as $place => $step) {
            try {
                $steps[] = self::step(is_array($step) ? $step : []);
            } catch (Refused $problem) {
                throw new Refused($problem->getMessage(), $problem->status, $problem->about + ['step' => $place]);
            }
        }

        return $steps;
    }

    /** @param array<array-key, mixed> $in @return array<string, mixed> */
    public static function step(array $in): array
    {
        $type = $in['type'] ?? null;
        self::must(is_string($type) && isset(self::RIGHTS[$type]), 'step');
        self::must(Limits::allows($type), 'action');
        $say = fn (): array => ['text' => self::text($in['text'] ?? null, 1, 300, 'text'), 'with' => self::with($in['with'] ?? null)];

        return ['type' => $type, 'go_on' => ($in['go_on'] ?? false) === true] + match ($type) {
            'command' => ['text' => self::text($in['text'] ?? null, 1, 500, 'text')],
            'message' => $say(),
            'stop', 'restart' => ['ahead' => $ahead = self::one($in['ahead'] ?? 0, [0, 1, 5, 10, 15, 30], 'ahead')] + ($ahead > 0 ? $say() : []),
            'backup' => ['room' => ($in['room'] ?? false) === true],
            'files' => self::files($in),
            'web' => self::web($in),
            'mail' => ['to' => self::one($in['to'] ?? 'me', ['me', 'owner'], 'to'), 'text' => self::text($in['text'] ?? null, 1, 1000, 'text', true)],
            'wait' => ['seconds' => self::number($in['seconds'] ?? null, 5, 7200, 'wait')],
            'rule' => ['rule' => self::number($in['rule'] ?? null, 1, PHP_INT_MAX, 'rule')],
            default => [],
        };
    }

    /** @param list<array<string, mixed>> $steps @return list<string> */
    public static function rights(array $steps): array
    {
        $rights = [];
        foreach ($steps as $step) {
            array_push($rights, ...self::RIGHTS[$step['type']]);
            if ($step['type'] === 'backup' && $step['room']) {
                $rights[] = 'backup.delete';
            }
            if (($step['ahead'] ?? 0) > 0) {
                $rights[] = 'control.console';
            }
        }

        return array_values(array_unique($rights));
    }

    /** Who may not see something may not have a rule wait for it either. @param array<string, mixed> $starts @return list<string> */
    public static function sees(array $starts): array
    {
        return match ($starts['type']) {
            'console' => ['websocket.connect'],
            'backup' => ['backup.read'],
            default => [],
        };
    }

    /** @param list<array<string, mixed>> $steps */
    public static function powers(array $steps): bool
    {
        return array_any($steps, fn (array $step): bool => in_array($step['type'], ['start', 'stop', 'restart'], true));
    }

    /** Rules that run rules never come back to where they began. @param list<array<string, mixed>> $steps */
    public static function chain(Server $server, ?int $id, array $steps): void
    {
        $all = Rule::query()->where('server_id', $server->id)->get()->keyBy('id');
        $look = function (array $steps, array $above) use (&$look, $all, $id): void {
            foreach ($steps as $step) {
                if ($step['type'] !== 'rule') {
                    continue;
                }
                $next = $all->get($step['rule']);
                throw_if($next === null, new Refused('rule'));
                throw_if($next->id === $id || in_array($next->id, $above, true), new Refused('circle'));
                throw_if(count($above) >= Begin::DEPTH, new Refused('deep'));
                $look($next->steps, [...$above, $next->id]);
            }
        };
        $look($steps, []);
    }

    /** Seen the way the node joins a path. Its disk tells capitals apart, so ".Trash" is a folder like any other. */
    public static function closed(string $folder): bool
    {
        $path = [];
        foreach (explode('/', str_replace('\\', '/', $folder)) as $part) {
            if ($part === '..') {
                array_pop($path);
            } elseif ($part !== '' && $part !== '.') {
                $path[] = $part;
            }
        }

        return in_array($path[0] ?? '', self::folders(), true);
    }

    public static function host(string $url): string
    {
        return (string) (parse_url($url, PHP_URL_HOST) ?: '');
    }

    /** @param array<array-key, mixed> $in @return array<string, mixed> */
    private static function files(array $in): array
    {
        $folder = is_string($in['folder'] ?? null) ? trim(str_replace('\\', '/', $in['folder']), " /") : '';
        self::must(strlen($folder) <= 200 && preg_match('/[\x00-\x1f]/', $folder) !== 1 && ! array_intersect(explode('/', $folder), ['.', '..']) && ! str_contains($folder, '//'), 'folder');
        self::must(! self::closed($folder), 'closed');
        $pattern = is_string($in['pattern'] ?? null) ? trim($in['pattern']) : '';
        self::must($pattern !== '' && strlen($pattern) <= 100 && preg_match('#[/\\\\\x00-\x1f]#', $pattern) !== 1, 'pattern');
        // "*" alone would clear whatever lies there, a world or a plugin as well.
        self::must(preg_match('/[\p{L}\p{N}]/u', $pattern) === 1, 'pattern_all');

        return ['folder' => $folder, 'pattern' => $pattern, 'days' => self::number($in['days'] ?? null, 1, 3650, 'days_old'), 'keep' => self::number($in['keep'] ?? 0, 0, 1000, 'keep')];
    }

    /** @param array<array-key, mixed> $in @return array<string, mixed> */
    private static function web(array $in): array
    {
        $url = is_string($in['url'] ?? null) ? trim($in['url']) : '';
        $parts = parse_url($url);
        self::must(strlen($url) <= 1000 && is_array($parts) && strtolower($parts['scheme'] ?? '') === 'https' && ($parts['host'] ?? '') !== '' && ! isset($parts['user']) && ! isset($parts['pass']) && preg_match('/[\s\x00-\x1f]/', $url) !== 1, 'url');
        $method = self::one($in['method'] ?? 'GET', ['GET', 'POST'], 'url');
        $body = is_string($in['body'] ?? null) ? trim($in['body']) : '';
        if ($method === 'POST') {
            self::must(strlen($body) <= 4000 && ($body === '' || is_array(json_decode($body, true))), 'body');
        }

        return ['method' => $method, 'url' => $url] + ($method === 'POST' ? ['body' => $body] : []);
    }

    /** How this game says something to everybody: a command with {text} in it. */
    private static function with(mixed $in): string
    {
        $with = is_string($in) && trim($in) !== '' ? self::text($in, 1, 100, 'with') : 'say {text}';
        self::must(substr_count($with, '{text}') === 1, 'with');

        return $with;
    }

    private static function text(mixed $in, int $least, int $most, string $word, bool $lines = false): string
    {
        $text = is_string($in) ? trim($lines ? str_replace("\r\n", "\n", $in) : $in) : '';
        // A second line in a command would be a second command.
        self::must(mb_check_encoding($text, 'UTF-8') && mb_strlen($text) >= $least && mb_strlen($text) <= $most && preg_match($lines ? '/[\x00-\x09\x0b-\x1f\x7f]/' : '/[\x00-\x1f\x7f]/', $text) !== 1, $word);

        return $text;
    }

    /** @return list<int> */
    private static function days(mixed $in): array
    {
        $days = is_array($in) ? array_values(array_unique($in, SORT_REGULAR)) : [];
        self::must($days !== [] && array_all($days, fn (mixed $day): bool => is_int($day) && $day >= 0 && $day <= 6), 'days');
        sort($days);

        return $days;
    }

    private static function zone(mixed $in): string
    {
        self::must(is_string($in) && in_array($in, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true), 'zone');

        return $in;
    }

    private static function number(mixed $in, int $least, int $most, string $word): int
    {
        self::must(is_int($in) && $in >= $least && $in <= $most, $word, ['least' => $least, 'most' => $most]);

        return $in;
    }

    /**
     * @template T
     *
     * @param  list<T>  $all
     * @return T
     */
    private static function one(mixed $in, array $all, string $word): mixed
    {
        self::must(in_array($in, $all, true), $word);

        return $in;
    }

    /** @param array<string, string|int> $about */
    private static function must(bool $good, string $word, array $about = []): void
    {
        $good || throw new Refused($word, 422, $about);
    }
}
