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
    /** The word in the column "kind" of a rule that 1.0.3 does not understand. */
    public const string NEWER = 'newer';

    protected $table = 'automation_rules';

    protected $guarded = [];

    protected $attributes = ['memory' => '{}'];

    protected function casts(): array
    {
        return ['on' => 'boolean', 'starts' => 'array', 'only' => 'array', 'steps' => 'encrypted:array', 'memory' => 'array', 'next_at' => 'immutable_datetime', 'plus' => 'encrypted:array', 'plus_on' => 'boolean'];
    }

    /** What the database holds of a newer rule, while the model shows what it means. @var array<string, mixed>|null */
    private ?array $held = null;

    protected static function booted(): void
    {
        self::retrieved(static fn (Rule $rule) => $rule->unpack());
        self::saving(static fn (Rule $rule) => $rule->pack());
        self::saved(static function (Rule $rule): void {
            $rule->unpack();
            $rule->turned && $rule->tell();
        });
    }

    /**
     * A rule with something new lies beside the old columns, which hold a rule that is off, begins only by hand and has no steps: going back to
     * 1.0.3 keeps it and runs none of it. Whoever changes it there writes another word in "kind", and then that is the rule.
     */
    private function unpack(): void
    {
        $this->held = null;
        if (($this->attributes['kind'] ?? null) !== self::NEWER || ($this->attributes['plus'] ?? null) === null) {
            return;
        }
        $this->held = $this->attributes;
        $plus = $this->plus;
        $this->kind = $this->attributes['plus_kind'];
        $this->on = (bool) $this->attributes['plus_on'];
        $this->starts = $plus['starts'];
        $this->only = $plus['only'];
        $this->steps = $plus['steps'];
        $this->syncOriginal();
    }

    /** Whether the last save made a rule of 1.0 a newer one, or the other way round. */
    private bool $turned = false;

    private function pack(): void
    {
        $held = $this->held;
        $newer = Shape::newer($this->starts, $this->only, $this->steps) || $this->runsNewer();
        $this->turned = $this->exists && $newer !== ($held !== null);
        if (! $newer) {
            $this->plus = null;
            $this->plus_kind = null;
            $this->plus_on = false;
        } else {
            $this->plus = ['starts' => $this->starts, 'only' => $this->only, 'steps' => $this->steps];
            $this->plus_kind = $this->kind;
            $this->plus_on = $this->on;
            $this->kind = self::NEWER;
            $this->on = false;
            $this->starts = ['type' => 'hand'];
            $this->only = [];
            $this->steps = [];
        }
        // What changed is measured against what the database holds, not against what the model showed.
        if ($held !== null) {
            $this->original = $held;
        }
    }

    /** @return list<int> the rules that this one runs */
    private function runs(): array
    {
        return array_values(array_unique(array_column(array_filter(Shape::every($this->steps), fn (array $step): bool => $step['type'] === 'rule'), 'rule')));
    }

    /** 1.0 finds no steps in a newer rule, takes that for "done" and goes on with what was to come after it. So who runs a newer rule is one, too. */
    private function runsNewer(): bool
    {
        $runs = $this->runs();

        return $runs !== [] && self::query()->toBase()->where('server_id', $this->server_id)->whereIn('id', $runs)->where('kind', self::NEWER)->exists();
    }

    /** Whoever runs this rule is stored anew. */
    private function tell(): void
    {
        foreach (self::query()->where('server_id', $this->server_id)->whereKeyNot($this->id)->get() as $rule) {
            in_array($this->id, $rule->runs(), true) && $rule->save();
        }
    }

    /** The column that says whether this rule is on. */
    public function switch(): string
    {
        return $this->held === null ? 'on' : 'plus_on';
    }

    /**
     * The rules that are on and wait for one of these.
     *
     * @param  \Illuminate\Database\Eloquent\Builder<Rule>  $query
     * @param  list<string>  $kinds
     */
    public function scopeLive($query, array $kinds): void
    {
        $query->where(fn ($either) => $either
            ->where(fn ($old) => $old->where('on', true)->whereIn('kind', $kinds))
            ->orWhere(fn ($new) => $new->where('on', false)->where('kind', self::NEWER)->where('plus_on', true)->whereIn('plus_kind', $kinds))
            ->orWhere(fn ($new) => $new->where('on', true)->where('kind', self::NEWER)->where('plus_on', true)->whereIn('plus_kind', $kinds)));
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
        $this->next_at = $this->on && $this->kind === 'time' ? $this->following(now()->toImmutable()) : null;
    }

    /** The next time after this one that nobody left out. */
    public function following(\DateTimeImmutable $after): \DateTimeImmutable
    {
        $left = $this->leftOut();
        do {
            $after = Times::next($this->starts['at'], $after);
        } while (in_array($after->getTimestamp(), $left, true));

        return $after;
    }

    /** Times left out on purpose that are still to come, the soonest first. @return list<int> */
    public function leftOut(): array
    {
        $left = array_values(array_filter((array) ($this->memory['skipped'] ?? []), fn (mixed $at): bool => is_int($at) && $at > time()));
        sort($left);

        return $left;
    }

    /** The rule switches itself off and says why. */
    public function rest(string $note): void
    {
        $changed = self::query()->whereKey($this->id)->where($this->switch(), true)->update([$this->switch() => false, 'note' => $note, 'next_at' => null]);
        if ($changed === 1) {
            Letter::stopped($this, $note);
        }
    }

    /** @return array<string, mixed> */
    public function shown(bool $whole): array
    {
        $steps = $whole ? $this->steps : self::masked($this->steps);

        return ['id' => $this->id, 'name' => $this->name, 'on' => $this->on, 'when' => $this->starts, 'only' => (object) $this->only, 'steps' => $steps, 'note' => $this->note, 'by' => $this->user_name, 'next' => $this->next_at?->toAtomString(),
            'left_out' => $this->on ? array_map(fn (int $at): string => date(DATE_ATOM, $at), $this->leftOut()) : []];
    }

    /** For a person who may only look: of an address only the name of the host. @param list<array<string, mixed>> $steps @return list<array<string, mixed>> */
    private static function masked(array $steps): array
    {
        return array_map(function (array $step): array {
            if ($step['type'] === 'web') {
                $step['url'] = Shape::host($step['url']);
                unset($step['body']);
            } elseif ($step['type'] === 'branch') {
                $step['then'] = self::masked($step['then']);
                $step['else'] = self::masked($step['else']);
            }

            return $step;
        }, $steps);
    }
}
