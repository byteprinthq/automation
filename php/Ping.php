<?php

declare(strict_types=1);

namespace Automation;

use Pterodactyl\Models\Server;
use RuntimeException;

/** How many play. Known for Minecraft (Java Edition): these servers tell it to every game client that shows them in its list. */
final class Ping
{
    private const float SECONDS = 1.5;

    public static function knows(Server $server): bool
    {
        return in_array('eula', (array) $server->egg->inherit_features, true) && $server->allocation !== null;
    }

    /** @return int|null null: no answer */
    public static function count(Server $server): ?int
    {
        if (! self::knows($server)) {
            return null;
        }
        $given = $server->allocation->ip;
        foreach (array_unique(array_filter([in_array($given, ['0.0.0.0', '::'], true) ? null : $given, $server->node->fqdn])) as $host) {
            $count = self::ask($host, $server->allocation->port);
            if ($count !== null) {
                return $count;
            }
        }

        return null;
    }

    private static function ask(string $host, int $port): ?int
    {
        $until = microtime(true) + 2 * self::SECONDS;
        $line = @stream_socket_client('tcp://'.(str_contains($host, ':') ? "[$host]" : $host).":$port", $code, $problem, self::SECONDS);
        if ($line === false) {
            return null;
        }
        try {
            stream_set_timeout($line, 0, (int) (self::SECONDS * 1e6));
            $hello = "\0".self::number(767).self::number(strlen($host)).$host.pack('n', $port)."\1";
            fwrite($line, self::number(strlen($hello)).$hello."\1\0");
            $length = self::readNumber($line, $until);
            throw_if($length < 3 || $length > 512_000, RuntimeException::class);

            return self::online(self::read($line, $length, $until));
        } catch (RuntimeException) {
            return null;
        } finally {
            fclose($line);
        }
    }

    /** @param string $answer number of the message, length of the text, text */
    public static function online(string $answer): ?int
    {
        $start = strpos($answer, '{');
        $players = $start === false ? null : json_decode(substr($answer, $start), true, 64)['players'] ?? null;

        return is_array($players) && is_int($players['online'] ?? null) ? max(0, $players['online']) : null;
    }

    private static function number(int $value): string
    {
        $out = '';
        do {
            $low = $value & 127;
            $value >>= 7;
            $out .= chr($low | ($value > 0 ? 128 : 0));
        } while ($value > 0);

        return $out;
    }

    /** @param resource $line */
    private static function readNumber($line, float $until): int
    {
        $value = $shift = 0;
        do {
            $byte = ord(self::read($line, 1, $until));
            $value |= ($byte & 127) << $shift;
            $shift += 7;
        } while ($byte > 127 && $shift < 35);

        return $value;
    }

    /** @param resource $line */
    private static function read($line, int $length, float $until): string
    {
        $all = '';
        while (strlen($all) < $length) {
            $part = microtime(true) < $until ? fread($line, $length - strlen($all)) : false;
            throw_if($part === false || $part === '', RuntimeException::class);
            $all .= $part;
        }

        return $all;
    }
}
