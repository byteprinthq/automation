<?php

declare(strict_types=1);

namespace Automation;

use Illuminate\Database\Eloquent\Model;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;

/**
 * "When this happens, do that."
 *
 * @property int $id
 * @property int $server_id
 * @property int|null $user_id
 * @property string $user_name
 * @property string $name
 * @property bool $on
 * @property string $kind
 * @property array<string, mixed> $starts see Shape
 * @property array<string, mixed> $only see Shape
 * @property list<array<string, mixed>> $steps see Shape
 * @property array<string, mixed> $memory since when a value is over its limit, and whether that was told
 * @property string|null $note
 * @property \Carbon\CarbonImmutable|null $next_at
 */
final class Rule extends Model
{
    protected $table = 'automation_rules';

    protected $guarded = [];

    protected $attributes = ['memory' => '{}'];

    protected function casts(): array
    {
        return ['on' => 'boolean', 'starts' => 'array', 'only' => 'array', 'steps' => 'encrypted:array', 'memory' => 'array', 'next_at' => 'immutable_datetime'];
    }

    /** Dates come in UTC. The panel reads what is stored in its own time zone, so they are written down in that one. */
    public static function stored(\DateTimeInterface $at): string
    {
        return now()->setTimestamp($at->getTimestamp())->format('Y-m-d H:i:s');
    }

    public function setNextAtAttribute(?\DateTimeInterface $at): void
    {
        $this->attributes['next_at'] = $at === null ? null : self::stored($at);
    }

    public function server(): ?Server
    {
        return Server::query()->find($this->server_id);
    }

    public function user(): ?User
    {
        return User::query()->find($this->user_id);
    }

    public function plan(): void
    {
        $this->next_at = $this->on && $this->kind === 'time' ? Times::next($this->starts['at'], now()->toImmutable()) : null;
    }

    /** The rule switches itself off and says why. */
    public function rest(string $note): void
    {
        $changed = self::query()->whereKey($this->id)->where('on', true)->update(['on' => false, 'note' => $note, 'next_at' => null]);
        if ($changed === 1) {
            Letter::stopped($this, $note);
        }
    }

    /** @return array<string, mixed> */
    public function shown(bool $whole): array
    {
        $steps = $whole ? $this->steps : array_map(function (array $step): array {
            if ($step['type'] === 'web') {
                $step['url'] = Shape::host($step['url']);
                unset($step['body']);
            }

            return $step;
        }, $this->steps);

        return ['id' => $this->id, 'name' => $this->name, 'on' => $this->on, 'when' => $this->starts, 'only' => (object) $this->only, 'steps' => $steps, 'note' => $this->note, 'by' => $this->user_name, 'next' => $this->next_at?->toAtomString()];
    }
}
