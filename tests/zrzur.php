<?php

// With a stand-in for Zrzur Bot (the real one: tests/bot.php). Everything is rolled back, no mail leaves and nothing reaches the queue.
// docker cp . <panel>:/tmp/wire-automation && docker exec <panel> php /tmp/wire-automation/tests/zrzur.php   (the extension has to be installed)
declare(strict_types=1);

namespace Automation {
    final class Zrzur
    {
        /** @var list<array{int, string, array<string, string>}> */
        public static array $told = [];

        public static bool $takes = true;

        public static function person(mixed $user, string $kind, array $words, ?string $url = null, array $actions = []): bool
        {
            self::$told[] = [$user->id, $kind, $words];

            return self::$takes;
        }
    }
}

namespace {
    use Automation\Letter;
    use Automation\Rule;
    use Automation\Run;
    use Automation\Zrzur;
    use Illuminate\Support\Facades\Cache;
    use Illuminate\Support\Facades\DB;
    use Illuminate\Support\Facades\Notification;
    use Illuminate\Support\Facades\Queue;
    use Illuminate\Support\Facades\RateLimiter;
    use Pterodactyl\Models\Server;

    require __DIR__.'/stand.php';

    Queue::fake();
    Notification::fake();
    $server = Server::query()->orderBy('id')->firstOrFail();
    $user = $server->user;
    DB::beginTransaction();
    try {
        installed(false);
        RateLimiter::clear("automation:mail:$server->id");
        is('a message goes to the bot', [true, 'message', 'say hello'], [Letter::send($user, $server, 'wire rule', 'say hello'), Zrzur::$told[0][1] ?? null, Zrzur::$told[0][2]['text'] ?? null]);
        is('no mail of our own', 0, count(Notification::sentNotifications()));
        Zrzur::$takes = false;
        is('the bot says no: by mail', true, Letter::send($user, $server, 'wire rule', 'say hello'));
        is('the mail went', 1, Notification::sent($user, Letter::class)->count());
        Zrzur::$takes = true;
        Zrzur::$told = [];
        is('a text too long for the bot goes by mail', [true, []], [Letter::send($user, $server, 'wire rule', str_repeat('a', 501)), Zrzur::$told]);

        $rule = Rule::query()->forceCreate(['server_id' => $server->id, 'name' => 'wire test', 'on' => true, 'kind' => 'crash', 'starts' => ['type' => 'crash'], 'only' => [], 'steps' => [], 'user_id' => $user->id, 'user_name' => $user->username]);
        $run = new Run;
        $run->forceFill(['rule_id' => $rule->id]);
        Cache::forget("automation:failed:$rule->id");
        Zrzur::$told = [];
        Letter::failed($run);
        Letter::failed($run);
        is('a failed run tells the maker once', [[$user->id, 'failed', ['rule' => 'wire test', 'server' => $server->name]]], Zrzur::$told);
        Cache::forget("automation:failed:$rule->id");
    } finally {
        DB::rollBack();
        RateLimiter::clear("automation:mail:$server->id");
    }
    done();
}
