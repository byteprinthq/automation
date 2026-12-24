<?php

declare(strict_types=1);

namespace Automation;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Pterodactyl\Models\Server;

/**
 * Reads the last lines of the console of a few servers. The node gives a hundred at most, so there are three looks in a minute; what a server
 * writes beyond that is not seen, and the page says so.
 */
final class Listen implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue;

    private const int AT_ONCE = 25;

    private const array LOOKS = [0, 20, 40];

    /** Seconds since the last look after which it begins anew. A busy worker may be minutes late, and lines may be answered that late. */
    private const int FORGET = 600;

    public int $tries = 1;

    public int $timeout = 50;

    public string $queue = 'low';

    public mixed $delay = null;

    /** @param list<int> $servers */
    public function __construct(private readonly array $servers, private readonly int $due) {}

    /** @param list<int> $servers */
    public static function plan(array $servers): void
    {
        if (! Limits::console()) {
            return;
        }
        foreach (array_chunk($servers, self::AT_ONCE) as $some) {
            foreach (self::LOOKS as $later) {
                $job = new self($some, time() + $later);
                $job->delay = $later > 0 ? $later : null;
                dispatch($job);
            }
        }
    }

    public function handle(): void
    {
        gc_collect_cycles(); // What the jobs before left lying. PHP itself waits with that until the worker is nearly full.
        Limits::read();
        // A worker that is behind does not need to catch up: the next look sees the same lines.
        if (abs(time() - $this->due) > 25) {
            return;
        }
        $lock = Cache::lock('automation:listen:'.$this->servers[0], 50);
        if (! $lock->get()) {
            return;
        }
        try {
            $rules = Rule::query()->where('on', true)->where('kind', 'console')->whereIn('server_id', $this->servers)->get()->groupBy('server_id');
            $servers = Server::query()->with(['node', 'egg'])->whereIn('id', $rules->keys())->whereNull('status')->get()
                ->filter(fn (Server $server): bool => Allowed::open($server) && ! in_array('console', Limits::withheld($server), true));
            foreach (Node::lines($servers) as $id => $lines) {
                rescue(fn () => self::one($id, $lines, $rules->get($id), self::knows($servers->firstWhere('id', $id))));
            }
        } finally {
            $lock->release();
        }
    }

    /** @param list<string> $lines @param Collection<int, Rule> $rules */
    private static function one(int $server, array $lines, Collection $rules, bool $minecraft): void
    {
        $watched = Watched::query()->find($server);
        if ($watched === null) {
            return;
        }
        $marks = array_map(fn (string $line): string => substr(md5($line), 0, 10), $lines);
        $known = $watched->lines_at?->gt(now()->subSeconds(self::FORGET)) ? $watched->lines : null;
        [$new, $gap] = $known === null ? [0, false] : self::fresh($known, $marks);
        // Only these fields: the look of the minute writes the others.
        Watched::query()->whereKey($server)->toBase()->update(['lines' => json_encode($marks), 'lines_at' => now()] + ($gap ? ['gap_at' => now()] : []));
        $own = Said::lately($server);
        foreach (array_slice($lines, count($lines) - $new) as $line) {
            if (self::echoes(mb_strtolower($line), $own)) {
                continue;
            }
            $chat = $minecraft && self::chat($line);
            foreach ($rules as $place => $rule) {
                if (! ($chat && ($rule->starts['ignore_chat'] ?? true)) && mb_stripos($line, $rule->starts['text']) !== false) {
                    // One answer for one look, however often it is written there.
                    Begin::rule($rule, ['type' => 'console', 'line' => $rule->starts['text'], 'heard' => mb_strimwidth($line, 0, 300, '…')], 'l:'.time());
                    $rules->forget($place);
                }
            }
        }
    }

    /** Whether it is known how this game writes down what players say. */
    public static function knows(Server $server): bool
    {
        return in_array('eula', (array) $server->egg->inherit_features, true);
    }

    /**
     * What a player wrote, as Minecraft and its usual server programs write it down: "<Name> text", also with a group in front of the name,
     * "* Name text" (/me), "Name issued server command: /text", "Name whispers to you: text", "[Name -> Name] text" and everything the thread of the chat says.
     */
    public static function chat(string $line): bool
    {
        // "[12:00:00] [Server thread/INFO]: ", "[12:00:00 INFO]: ", "[12Dec2026 12:00:00.000] [Server thread/INFO] [minecraft/DedicatedServer]: ", "2026-12-23 12:00:00 [INFO] "
        if (preg_match('/^(?<head>[\d\s:.,-]*(?:\[[^\]]*\]\s*)+:?\s*)(?<text>.*)$/su', $line, $parts) !== 1) {
            $parts = ['head' => '', 'text' => $line];
        }
        if (preg_match('/\bchat thread\b/i', $parts['head']) === 1) {
            return true;
        }
        // A line that is too much for the pattern counts as chat, so that nobody gets through by writing one.
        $name = '[\w.*~+-]{1,40}';

        return preg_match('/^(?:\[[^\]]{1,30}\]\s*)*(?:<[^<>]{1,80}>|\*\s+'.$name.'\s|'.$name.' issued server command: |'.$name.' whispers to )/u', $parts['text']) !== 0
            || preg_match('/\['.$name.'\s*->\s*'.$name.'\]/u', $line) !== 0;
    }

    /** "say Hello" comes back as "[Server] Hello". Very short words would hide too much. @param list<string> $own */
    private static function echoes(string $line, array $own): bool
    {
        return array_any($own, function (string $said) use ($line): bool {
            $rest = trim((string) strstr($said, ' '));

            return mb_strlen($said) > 5 && str_contains($line, $said) || mb_strlen($rest) > 3 && str_contains($line, $rest);
        });
    }

    /**
     * How many lines at the end are new, and whether some in between were never seen.
     *
     * @param list<string> $before
     * @param list<string> $now
     * @return array{int, bool}
     */
    public static function fresh(array $before, array $now): array
    {
        for ($same = min(count($before), count($now)); $same > 0; $same--) {
            if (array_slice($before, -$same) === array_slice($now, 0, $same)) {
                return [count($now) - $same, false];
            }
        }

        return [count($now), $before !== [] && count($now) >= 100];
    }
}
