<?php

declare(strict_types=1);

namespace Automation;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;

/** A mail about a rule, in the language of whoever gets it. */
final class Letter extends Notification implements ShouldQueue
{
    use Queueable;

    /** Mails about one server in an hour. */
    public const int MOST = 6;

    /** @param array<string, string|int> $values */
    public function __construct(private readonly string $about, private readonly array $values, private readonly ?string $text, private readonly string $link)
    {
        $this->queue = 'low';
    }

    /**
     * Who gets the mail of a step: the person who made the rule, as long as they may still see it, or the owner of the server.
     *
     * @param array<string, mixed> $step
     */
    public static function reader(Server $server, array $step, ?User $maker): ?User
    {
        if (($step['to'] ?? 'me') === 'owner') {
            return $server->user;
        }

        return $maker?->can('ext.automation.view', $server) ? $maker : null;
    }

    /** "m…@example.com": enough to know it again. */
    public static function shortened(User $user): string
    {
        return mb_substr($user->email, 0, 1).'…'.strrchr($user->email, '@');
    }

    /** @return bool false: there were enough mails already */
    public static function send(User $reader, Server $server, string $rule, string $text): bool
    {
        return self::to($reader, $server, 'own', ['rule' => $rule], $text);
    }

    public static function stopped(Rule $rule, string $note): void
    {
        $server = $rule->server();
        if ($server === null) {
            return;
        }
        $values = ['rule' => $rule->name, 'name' => $rule->user_name, 'count' => Limits::often()];
        self::to($server->user, $server, "stopped_$note", $values);
        // Whoever made it hears it too, through Zrzur only: the mail stays with the owner of the server.
        $maker = $rule->user();
        if ($maker !== null && $maker->id !== $server->owner_id && $maker->can('ext.automation.view', $server)) {
            self::zrzur($maker, $server, "stopped_$note", $values + ['server' => $server->name], null, url("/server/$server->uuidShort/automation"));
        }
    }

    public static function limit(Rule $rule): void
    {
        $server = $rule->server();
        $server === null || self::to($server->user, $server, 'limit', ['rule' => $rule->name, 'count' => $rule->only['limit']['times']]);
    }

    /** @param array<string, string|int> $values */
    private static function to(User $reader, Server $server, string $about, array $values, ?string $text = null): bool
    {
        if (! RateLimiter::attempt("automation:mail:$server->id", self::MOST, fn (): bool => true, 3600)) {
            return false;
        }
        $url = url("/server/$server->uuidShort/automation");
        if (self::zrzur($reader, $server, $about, $values + ['server' => $server->name], $text, $url)) {
            return true;
        }
        $reader->notify((new self($about, $values + ['server' => $server->name], $text, $url))->locale($reader->language ?? 'en'));

        return true;
    }

    /**
     * Through Zrzur Bot first. True: it has the message, or the person wants nothing. A message too long for it goes by mail.
     *
     * @param array<string, string|int> $values
     */
    private static function zrzur(User $reader, Server $server, string $about, array $values, ?string $text, string $url): bool
    {
        if ($text !== null && mb_strlen($text) > 500) {
            return false;
        }
        $kind = $about === 'own' ? 'message' : ($about === 'limit' ? 'limit' : 'stopped');
        $said = $text ?? (string) trans("ext-automation::said.$about", $values, $reader->language ?? 'en');

        return Zrzur::person($reader, $kind, ['rule' => (string) $values['rule'], 'server' => $server->name, 'text' => $said], $url);
    }

    /** A run did not work: a word to whoever made the rule, through Zrzur only, and about one rule once an hour. */
    public static function failed(Run $run): void
    {
        $rule = Rule::query()->find($run->rule_id);
        $server = $rule?->server();
        $maker = $rule?->user();
        if ($server === null || $maker === null || ! $maker->can('ext.automation.view', $server) || ! Allowed::open($server) || ! Cache::add("automation:failed:$rule->id", true, 3600)) {
            return;
        }
        Zrzur::person($maker, 'failed', ['rule' => $rule->name, 'server' => $server->name], url("/server/$server->uuidShort/automation"));
    }

    /** @return list<string> */
    public function via(): array
    {
        return ['mail'];
    }

    public function toMail(): MailMessage
    {
        $say = fn (string $word): string => (string) trans("ext-automation::said.$word", $this->values);
        $mail = (new MailMessage)->subject($say('subject'))->greeting($say('subject'));
        // Lines of a mail understand signs like # and [ ]; what a player wrote in the chat must not become a link.
        foreach (explode("\n", $this->text ?? $say($this->about)) as $line) {
            $mail->line(preg_replace('/([\\\\`*_{}\[\]()#+\-!|<>])/', '\\\\$1', $line));
        }

        return $mail->line($say('why'))->action($say('open'), $this->link);
    }
}
