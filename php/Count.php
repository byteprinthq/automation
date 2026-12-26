<?php

declare(strict_types=1);

namespace Automation;

use Illuminate\Support\Facades\Cache;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use Pterodactyl\Services\Extensions\ExtensionRepository;
use Throwable;

/**
 * How many play: the game's own answer to the server list (Minecraft Java), and otherwise what the extension Players can tell, when it is there
 * and the person the rule acts for may see its page. Null is "nobody knows", which is never "nobody".
 */
final class Count
{
    public static function players(Server $server, ?User $maker): ?int
    {
        $ping = Ping::count($server);
        if ($ping !== null) {
            return $ping;
        }
        if (! self::others($server) || $maker === null || ! $maker->can('ext.players.view', $server)) {
            return null;
        }
        try {
            // Kept for a moment, so that several rules of one server ask once.
            return Cache::remember("automation:count:$server->id", 20, fn (): array => [self::ask($server)])[0];
        } catch (Throwable $problem) {
            report($problem);

            return null;
        }
    }

    /** Whether the number may be told to this person's rules: Minecraft tells everybody, the rest is the page of Players. */
    public static function may(Server $server, ?User $maker): bool
    {
        return Ping::knows($server) || $maker !== null && $maker->can('ext.players.view', $server);
    }

    /** Whether it is worth offering: asked without a question to the game. */
    public static function knows(Server $server): bool
    {
        if (Ping::knows($server)) {
            return true;
        }
        if (! self::others($server)) {
            return false;
        }

        return (bool) rescue(function () use ($server): bool {
            $profile = \Players\Others\Profiles::of($server);

            return $profile !== null ? isset($profile['list']) || $profile['way'] === 'fivem' : in_array('eula', (array) $server->egg->inherit_features, true) || stripos((string) $server->egg->name, 'bedrock') !== false;
        }, false, false);
    }

    private static function others(Server $server): bool
    {
        return (bool) rescue(fn (): bool => class_exists(\Players\Online::class) && app(ExtensionRepository::class)->enabled()->has('players') && \Players\Allowed::open($server), false, false);
    }

    private static function ask(Server $server): ?int
    {
        $profile = \Players\Others\Profiles::of($server);
        if ($profile !== null) {
            $count = (new \Players\Others\Games($server, $profile))->read('running')['count'] ?? null;

            return is_int($count) ? $count : null;
        }
        $game = \Players\Game::of($server);
        if ($game->kind === null) {
            return null;
        }
        $seen = \Players\Online::of($server, $game, 'running');
        // What is read from the log can miss people, so "nobody" in it is not to be believed.
        if ($seen['source'] === 'log' && ($seen['count'] === 0 || ! $seen['whole'])) {
            return $seen['count'] > 0 ? $seen['count'] : null;
        }

        return $seen['source'] === 'off' ? null : $seen['count'];
    }
}
