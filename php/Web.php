<?php

declare(strict_types=1);

namespace Automation;

use Illuminate\Http\Client\ConnectionException;
use RuntimeException;

/** Calls a web address. The answer is not kept, only its number. */
final class Web
{
    /** @param array<string, mixed> $step @param array<string, string> $values */
    public static function call(array $step, array $values): int
    {
        try {
            $request = Outside::to($step['url'], 10)->withOptions(['stream' => true]);
        } catch (RuntimeException) {
            throw new Refused('outside');
        }
        try {
            $answer = $step['method'] === 'GET'
                ? $request->get($step['url'])
                : $request->withBody($step['body'] === '' ? (string) json_encode(array_diff_key($values, ['line' => 0]), JSON_UNESCAPED_UNICODE) : self::json($step['body'], $values), 'application/json')->post($step['url']);
            $answer->toPsrResponse()->getBody()->close();

            return $answer->status();
        } catch (ConnectionException|RuntimeException) {
            throw new Refused('no_answer');
        }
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
