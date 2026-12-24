<?php

declare(strict_types=1);

namespace Automation;

use Illuminate\Support\Facades\Cache;

/** What rules said to a server a moment ago. The console repeats it, and a rule must not answer to itself. */
final class Said
{
    private const int SECONDS = 150;

    public static function add(int $server, string $text): void
    {
        $key = "automation:said:$server";
        $all = array_filter((array) Cache::get($key, []), fn (mixed $at): bool => $at > time() - self::SECONDS);
        $all[mb_strtolower($text)] = time();
        Cache::put($key, array_slice($all, -50, null, true), self::SECONDS);
    }

    /** @return list<string> */
    public static function lately(int $server): array
    {
        return array_map(strval(...), array_keys(array_filter((array) Cache::get("automation:said:$server", []), fn (mixed $at): bool => $at > time() - self::SECONDS)));
    }
}
