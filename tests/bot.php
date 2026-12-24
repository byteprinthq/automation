<?php

// With the real Zrzur Bot: what it takes into its queue and how it words it. Everything is rolled back.
// docker cp . <panel>:/tmp/wire-automation && docker exec <panel> php /tmp/wire-automation/tests/bot.php   (Automation and Zrzur Bot installed and set up)
declare(strict_types=1);

use Automation\Bots;
use Automation\Zrzur;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Pterodactyl\Models\Server;
use ZrzurBot\Entry;
use ZrzurBot\Link;
use ZrzurBot\Prefs;
use ZrzurBot\ToPerson;

require __DIR__.'/stand.php';

Queue::fake();
$server = Server::query()->orderBy('id')->firstOrFail();
$user = $server->user;
$url = url("/server/$server->uuidShort");
config(['cache.default' => 'array']);
DB::beginTransaction();
try {
    installed(false);
    // A bot that was never set up takes nothing. Made-up sign-in values for the time of this test, rolled back with the rest.
    if (! ZrzurBot\Bot::ready()) {
        foreach (['token' => 'wire-test-token', 'bot_id' => '01ZB0T000000000000000000AA', 'server_id' => '01SERVER0000000000000000AA'] as $key => $value) {
            ZrzurBot\Bot::settings()->set($key, $value);
        }
    }
    is('the bot is there', true, Bots::present());
    Link::query()->where('user_id', $user->id)->delete();
    Prefs::query()->whereKey($user->id)->delete();
    $words = ['rule' => 'wire rule', 'server' => 'wire server', 'text' => 'wire text'];
    is('not connected: false, mail as before', false, Zrzur::person($user, 'message', $words, $url));
    Link::query()->forceCreate(['user_id' => $user->id, 'zrzur_id' => '01WIRE0000000000000000TEST', 'name' => 'wire']);
    Prefs::query()->forceCreate(['user_id' => $user->id, 'chosen_at' => now(), 'choices' => []]);
    Entry::query()->where('user_id', $user->id)->delete();
    foreach (['message' => false, 'stopped' => false, 'limit' => false, 'failed' => true] as $kind => $noMail) {
        // A kind that was mailed before keeps the mail until the person switches it off: the bot answers false and sends too.
        is("$kind is taken", $noMail, Zrzur::person($user, $kind, $words, $url));
        $entry = Entry::query()->where('user_id', $user->id)->where('event', "automation.$kind")->first();
        foreach (['en', 'ar', 'zh-Hans'] as $language) {
            $text = $entry === null ? '' : ToPerson::message($entry, $language)['content'];
            is("$kind has its words in $language", true, str_contains($text, 'wire rule') && str_contains($text, 'wire server') && ! str_contains($text, ':rule'));
        }
    }
} finally {
    DB::rollBack();
}
done();
