<?php

declare(strict_types=1);

namespace Automation;

use Illuminate\Database\Eloquent\Model;

/**
 * What was seen of a server the last time.
 *
 * @property int $server_id
 * @property string|null $state
 * @property int $uptime milliseconds
 * @property \Carbon\CarbonImmutable|null $seen_at
 * @property \Carbon\CarbonImmutable|null $out_at when it was first seen off
 * @property \Carbon\CarbonImmutable|null $out_from since when somebody can have switched it off, see Eyes::since
 * @property bool $out_said its last lines say that it was closed in order
 * @property int|null $players
 * @property list<string>|null $lines short marks of the last lines of the console, not the lines
 * @property \Carbon\CarbonImmutable|null $lines_at
 * @property \Carbon\CarbonImmutable|null $gap_at
 */
final class Watched extends Model
{
    public $timestamps = false;

    public $incrementing = false;

    protected $table = 'automation_servers';

    protected $primaryKey = 'server_id';

    protected $guarded = [];

    protected $attributes = ['uptime' => 0, 'out_said' => false];

    protected function casts(): array
    {
        return ['uptime' => 'integer', 'out_said' => 'boolean', 'lines' => 'array', 'seen_at' => 'immutable_datetime', 'out_at' => 'immutable_datetime', 'out_from' => 'immutable_datetime', 'lines_at' => 'immutable_datetime', 'gap_at' => 'immutable_datetime'];
    }
}
