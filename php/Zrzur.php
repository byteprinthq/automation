<?php

// Copied by ext/zrzurbot/share.sh, the same file in every extension: change it there, not here.

declare(strict_types=1);

namespace Automation;

use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use Pterodactyl\Services\Extensions\ExtensionRepository;
use Throwable;

/** The way to Zrzur, through the extension Zrzur Bot. Without it, or if it fails, nothing happens here and false is returned. */
final class Zrzur
{
    private const ID = 'automation';

    /**
     * To one person, privately, as far as they want it. True: Zrzur Bot has it (and sends an e-mail itself should Zrzur fail), or the person wants
     * nothing: send nothing of your own. False: do what you did before, e-mail.
     *
     * @param  array<string, string|int>  $words  the :names in your text of this kind
     * @param  list<array{label: string, action?: string, data?: string, url?: string, style?: string, sure?: bool}>  $actions
     */
    public static function person(User $user, string $kind, array $words, ?string $url = null, array $actions = []): bool
    {
        return self::ask(fn (): bool => \ZrzurBot\Hand::person(self::ID, $user, $kind, $words, $url, $actions));
    }

    /**
     * To the rules of the administrator (channel or webhook). True when at least one rule took it.
     *
     * @param  array<string, string|int>  $facts  the :names in your text of this kind
     */
    public static function event(string $kind, ?Server $server, array $facts, ?string $url = null): bool
    {
        return self::ask(fn (): bool => \ZrzurBot\Hand::event(self::ID, $kind, $server, $facts, $url));
    }

    private static function ask(callable $question): bool
    {
        try {
            return class_exists(\ZrzurBot\Hand::class) && app(ExtensionRepository::class)->enabled()->has('zrzurbot') && $question();
        } catch (Throwable $trouble) {
            report($trouble);

            return false;
        }
    }
}
