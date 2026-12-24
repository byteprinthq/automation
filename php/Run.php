<?php

declare(strict_types=1);

namespace Automation;

use Illuminate\Database\Eloquent\Model;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;

/**
 * One time a rule was at work, or why it was not.
 *
 * @property int $id
 * @property int $server_id
 * @property int $rule_id
 * @property int|null $user_id
 * @property string $user_name
 * @property string $mark
 * @property string $status running, done, failed, cancelled or skipped
 * @property array<string, mixed> $why
 * @property list<array<string, mixed>> $steps as they were when it began
 * @property int $step
 * @property int $turn
 * @property list<array<string, mixed>> $log
 * @property array<string, mixed> $data what the step of now has to remember
 * @property string|null $note
 * @property bool $cancel
 * @property bool $power it switches the server on or off
 * @property int $depth
 * @property \Carbon\CarbonImmutable|null $wake_at
 * @property \Carbon\CarbonImmutable $started_at
 * @property \Carbon\CarbonImmutable|null $finished_at
 */
final class Run extends Model
{
    public $timestamps = false;

    protected $table = 'automation_runs';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['why' => 'array', 'steps' => 'encrypted:array', 'log' => 'array', 'data' => 'array', 'cancel' => 'boolean', 'power' => 'boolean',
            'wake_at' => 'immutable_datetime', 'busy_at' => 'immutable_datetime', 'started_at' => 'immutable_datetime', 'finished_at' => 'immutable_datetime'];
    }

    public function server(): ?Server
    {
        return Server::query()->find($this->server_id);
    }

    public function user(): ?User
    {
        return User::query()->find($this->user_id);
    }

    /** @return array<string, mixed> */
    public function shown(): array
    {
        // Nothing had to be done in any step: that is no success to show in green.
        $idle = $this->status === 'done' && $this->log !== [] && array_all($this->log, fn (array $one): bool => $one['status'] === 'skipped');

        return ['id' => $this->id, 'rule' => $this->rule_id, 'status' => $idle ? 'skipped' : $this->status, 'why' => $this->why, 'note' => $idle ? $this->log[0]['note'] : $this->note, 'by' => $this->user_name, 'log' => $this->log, 'step' => $this->step, 'steps' => count($this->steps),
            'until' => isset($this->data['until']) ? date(DATE_ATOM, $this->data['until']) : null, 'again' => $this->data['times'] ?? 1, 'started' => $this->started_at->toAtomString(), 'finished' => $this->finished_at?->toAtomString()];
    }
}
