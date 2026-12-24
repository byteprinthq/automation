<?php

declare(strict_types=1);

namespace Automation;

use Generator;
use JsonException;
use Pterodactyl\Models\Server;
use Pterodactyl\Services\Daemon\DaemonConnection;

/**
 * What stands in a folder a person can fill. The panel's own reading checks every entry with its validator and dies with 20,000 files at the 128 MB
 * of its queue, taking the worker of the whole panel with it. So the node is asked directly, its answer is read in small pieces,
 * and only the fields we need are taken.
 */
final class Listing
{
    public const int MOST = 50_000;

    public const int BYTES = 24 * 1024 * 1024;

    /** @return list<array{name: string, size: int, modified: string, directory: bool, file: bool, symlink: bool, mode: string, mime: string}> */
    public static function of(Server $server, string $folder): array
    {
        return iterator_to_array(self::each($server, $folder), false);
    }

    /** One after the other, so that whoever needs only a few of them does not hold them all. @return Generator<int, array{name: string, size: int, modified: string, directory: bool, file: bool, symlink: bool, mode: string, mime: string}> */
    public static function each(Server $server, string $folder): Generator
    {
        $answer = DaemonConnection::forNode($server->node)->request('GET', "/api/servers/$server->uuid/files/list-directory", ['query' => ['directory' => '/'.ltrim($folder, '/')]]);
        $body = trim($answer->body());
        unset($answer);
        // A quote inside a name is escaped, so this counts entries and nothing else.
        throw_if(strlen($body) > self::BYTES || substr_count($body, '"name":') > self::MOST, Refused::class, 'crowded');
        if ($body === 'null') {
            return;
        }
        throw_unless(str_starts_with($body, '[') && str_ends_with($body, ']'), new JsonException('The node did not return a list of files.'));
        $text = fn (mixed $value): string => is_string($value) ? $value : '';
        // There are only a few different ones of these, so each is kept once.
        $kept = [];
        $few = function (mixed $value) use (&$kept, $text): string {
            return $kept[$text($value)] ??= $text($value);
        };
        $end = strlen($body) - 1;
        for ($at = 1; $at < $end; $at = $next + 1) {
            // About 64 KB at once, up to a place between two entries. A name that ends with "},{" looks like one too, but what is cut there
            // cannot be read, so the next place is taken.
            $next = $at + 65536;
            do {
                $next = $next < $end ? strpos($body, '},{"', $next) : false;
                $next = $next === false ? $end : $next + 1;
                $piece = json_decode('['.substr($body, $at, $next - $at).']', true, 16);
            } while ($piece === null && $next < $end);
            throw_if($piece === null, new JsonException('The node did not return a list of files.'));
            foreach ($piece as $one) {
                if (! is_array($one) || ($name = $text($one['name'] ?? null)) === '') {
                    continue;
                }
                yield [
                    'name' => $name, 'size' => is_int($one['size'] ?? null) ? $one['size'] : 0, 'modified' => $text($one['modified'] ?? null),
                    'directory' => ($one['directory'] ?? null) === true, 'file' => ($one['file'] ?? null) === true, 'symlink' => ($one['symlink'] ?? null) === true,
                    'mode' => $few($one['mode'] ?? null), 'mime' => $few($one['mime'] ?? null),
                ];
            }
        }
    }
}
