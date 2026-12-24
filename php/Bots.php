<?php

declare(strict_types=1);

namespace Automation;

use Pterodactyl\Services\Extensions\ExtensionRepository;

/** Whether the extension Zrzur Bot is there, for what the pages say. Sending goes through Zrzur.php. */
final class Bots
{
    public static function present(): bool
    {
        return rescue(fn (): bool => class_exists(\ZrzurBot\Hand::class) && app(ExtensionRepository::class)->enabled()->has('zrzurbot') && \ZrzurBot\Bot::ready(), false, false);
    }
}
