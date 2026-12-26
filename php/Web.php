<?php

declare(strict_types=1);

namespace Automation;

use GuzzleHttp\TransferStats;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Throwable;

/** Calls a web address. The answer is not kept, only its number. */
final class Web
{
    /** @param array<string, mixed> $step @param array<string, string> $values */
    public static function call(array $step, array $values): int
    {
        try {
            $url = Outside::url($step['url']);
            $request = Outside::to($url, 10, $address);
        } catch (RuntimeException) {
            throw new Refused('outside');
        }
        // Only the number of the answer is wanted: the transfer ends when it is known, so a large answer is never loaded.
        $status = $reached = null;
        $request = $request->withOptions([
            'on_headers' => function (ResponseInterface $answer) use (&$status): void {
                if ($answer->getStatusCode() < 200) {
                    return; // "go on" and the like, the answer itself is still to come
                }
                $status = $answer->getStatusCode();
                throw new RuntimeException('enough');
            },
            'on_stats' => function (TransferStats $stats) use (&$reached): void {
                $reached = $stats->getHandlerStats()['primary_ip'] ?? null;
            },
        ]);
        try {
            $step['method'] === 'GET'
                ? $request->get($url)
                : $request->withBody($step['body'] === '' ? (string) json_encode(array_diff_key($values, ['line' => 0]), JSON_UNESCAPED_UNICODE) : self::json($step['body'], $values), 'application/json')->post($url);
        } catch (Throwable) {
            // The answer is read above; without one there is nothing to read.
        }
        // The second line: whoever answered is the address that was checked.
        if ($reached !== null && $reached !== '' && inet_pton($reached) !== inet_pton($address)) {
            throw new Refused('outside');
        }

        return $status ?? throw new Refused('no_answer');
    }

    /** @param array<string, string> $values */
    public static function fill(string $text, array $values): string
    {
        return strtr($text, array_combine(array_map(fn (string $name): string => '{'.$name.'}', array_keys($values)), array_values($values)));
    }

    /** Filled in after it was read, so that a quote in a name cannot change what is sent. @param array<string, string> $values */
    public static function json(string $body, array $values): string
    {
        $data = json_decode($body);
        $fill = function (mixed $part) use (&$fill, $values): mixed {
            if (is_string($part)) {
                return self::fill($part, $values);
            }
            if (is_array($part)) {
                return array_map($fill, $part);
            }
            if (is_object($part)) {
                foreach (get_object_vars($part) as $name => $value) {
                    $part->{$name} = $fill($value);
                }
            }

            return $part;
        };

        return (string) json_encode($fill($data), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
