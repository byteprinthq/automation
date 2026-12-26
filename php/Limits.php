<?php

declare(strict_types=1);

namespace Automation;

use Pterodactyl\Facades\Extensions;
use Pterodactyl\Models\Server;

/** What the owner of the panel allows. */
final class Limits
{
    /** Most first, as the form of the administrator shows them. */
    public const array ACTIONS = ['command', 'message', 'start', 'stop', 'restart', 'backup', 'files', 'web', 'mail'];

    public static function rules(): int
    {
        return self::number('rules', 20);
    }

    /** The number of the settings, or the one of the server's plan when that is lower. */
    public static function rulesFor(Server $server): int
    {
        $planned = (int) Allowed::limit($server, 'rules', 0);

        return $planned > 0 ? min(self::rules(), $planned) : self::rules();
    }

    /** @return list<string> the actions, and "console", that the plan of this server leaves out */
    public static function withheld(Server $server): array
    {
        $out = array_values(array_diff(self::ACTIONS, (array) Allowed::limit($server, 'actions', self::ACTIONS)));

        return Allowed::limit($server, 'console', true) ? $out : [...$out, 'console'];
    }

    /** The worker of the panel runs for hours and keeps the settings it read first. */
    public static function read(): void
    {
        Extensions::settings('automation')->all();
    }

    /** Minutes between two times of one rule. */
    public static function shortest(): int
    {
        return self::number('shortest', 5);
    }

    /** How often one rule may answer to something that happens, in an hour. */
    public static function often(): int
    {
        return self::number('often', 20);
    }

    public static function days(): int
    {
        return self::number('days', 30);
    }

    public static function console(): bool
    {
        return filter_var(Extensions::settings('automation')->get('console', true), FILTER_VALIDATE_BOOL);
    }

    /** Never set is everything; a value that is no list is damaged and allows nothing. @return list<string> */
    public static function actions(): array
    {
        $chosen = Extensions::settings('automation')->get('actions', self::ACTIONS);

        return is_array($chosen) ? array_values(array_filter(self::ACTIONS, fn (string $action): bool => in_array($action, $chosen, true))) : [];
    }

    public static function allows(string $action): bool
    {
        return in_array($action, ['wait', 'rule', 'branch', 'await', 'if', 'jump'], true) || in_array($action, self::actions(), true);
    }

    /** @return array<string, mixed> */
    public static function shown(Server $server): array
    {
        return ['rules' => self::rulesFor($server), 'planned' => (int) Allowed::limit($server, 'rules', 0) > 0, 'withheld' => self::withheld($server), 'shortest' => self::shortest(), 'often' => self::often(), 'days' => self::days(), 'console' => self::console(), 'actions' => [...self::actions(), 'wait', 'rule', 'await', 'branch']];
    }

    /** A damaged number is the usual one. */
    private static function number(string $key, int $usual): int
    {
        $value = Extensions::settings('automation')->get($key, $usual);

        return is_numeric($value) && $value >= 1 ? (int) $value : $usual;
    }
}
