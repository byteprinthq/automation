<?php

declare(strict_types=1);

namespace Automation;

use Pterodactyl\Contracts\Files\DeletesFiles;
use Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException;
use Pterodactyl\Models\Server;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Old files in one folder. Only files: no folders, nothing in folders below, no links. */
final class Old
{
    /** At once; what is left comes the next time. */
    public const int MOST = 500;

    /** @param array<string, mixed> $step @return array{files: list<array{name: string, size: int, changed: string}>, more: int} oldest first */
    public static function find(Server $server, array $step): array
    {
        // Rules saved before this was refused, and a preview, come here without the check of Shape.
        throw_if(Shape::closed($step['folder']), new Refused('closed'));
        try {
            // Asking for a folder that is not there leaves an error in the log of the node, so the way to it is looked at first.
            $at = '/';
            foreach (array_filter(explode('/', $step['folder']), strlen(...)) as $part) {
                $there = null;
                foreach (Listing::each($server, $at) as $one) {
                    if ($one['name'] === $part) {
                        $there = $one;
                        break;
                    }
                }
                throw_if($there !== null && self::link($there), new Refused('link'));
                throw_unless(($there['directory'] ?? false) === true, new Refused('no_folder'));
                $at = rtrim($at, '/').'/'.$part;
            }
            [$old, $count] = self::oldest(Listing::each($server, $at), $step, time(), self::MOST);
        } catch (DaemonConnectionException $problem) {
            throw_if(in_array($problem->getStatusCode(), [400, 404, 500], true), new Refused('no_folder'));

            throw new Refused('node');
        }

        return ['files' => $old, 'more' => $count - count($old)];
    }

    /**
     * Of a folder with tens of thousands of files only what is needed stays in memory: the worker that does this has 128 MB for the whole panel.
     *
     * @param iterable<array<string, mixed>> $all as the node lists them
     * @param array<string, mixed> $step
     * @return array{list<array{name: string, size: int, changed: string}>, int} the oldest ones, and how many there are in all
     */
    public static function oldest(iterable $all, array $step, int $now, int $most): array
    {
        $names = $sizes = $times = [];
        foreach ($all as $one) {
            $changed = strtotime((string) ($one['modified'] ?? ''));
            if (($one['file'] ?? false) === true && ! self::link($one) && $changed !== false && self::matches($step['pattern'], (string) $one['name'])) {
                $names[] = (string) $one['name'];
                $sizes[] = (int) ($one['size'] ?? 0);
                $times[] = $changed;
            }
        }
        // The newest last; of two from the same second the one that comes first by name counts as newer.
        array_multisort($times, SORT_ASC, SORT_NUMERIC, $names, SORT_DESC, SORT_STRING, $sizes);
        $count = max(0, count($times) - $step['keep']);
        while ($count > 0 && $times[$count - 1] >= $now - $step['days'] * 86400) {
            $count--;
        }
        $old = [];
        for ($at = 0; $at < min($count, $most); $at++) {
            $old[] = ['name' => $names[$at], 'size' => $sizes[$at], 'changed' => date(DATE_ATOM, $times[$at])];
        }

        return [$old, $count];
    }

    /** A link leads somewhere else, also into another folder that is closed. The node says so in two ways. @param array<string, mixed> $one */
    private static function link(array $one): bool
    {
        return ($one['symlink'] ?? false) === true || str_contains((string) ($one['mode'] ?? ''), 'L');
    }

    /** "*" is any text, "?" one character; everything else is itself. */
    public static function matches(string $pattern, string $name): bool
    {
        return preg_match('/^'.strtr(preg_quote($pattern, '/'), ['\*' => '.*', '\?' => '.']).'$/iusD', $name) === 1;
    }

    /** @param array<string, mixed> $step @param list<array{name: string, size: int, changed: string}> $files */
    public static function delete(Server $server, array $step, array $files): void
    {
        foreach (array_chunk(array_column($files, 'name'), 100) as $names) {
            try {
                app(DeletesFiles::class)->delete($server, '/'.$step['folder'], $names);
            } catch (DaemonConnectionException) {
                throw new Refused('unsure');
            } catch (HttpException $problem) {
                throw $problem->getStatusCode() === 403 ? new Refused('closed') : $problem;
            }
        }
    }
}
