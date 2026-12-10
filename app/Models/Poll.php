<?php

declare(strict_types=1);

namespace App\Models;

use App\Tenancy\BelongsToBuilding;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Translatable\HasTranslations;

/**
 * Non-binding poll (INFO-010, "Aptaujas"). Always labelled "Nav oficiāls balsojums — oficiāli balso BIS".
 * One vote per APARTMENT (UNIQUE), results as counts only, close date (+ early close by staff). Options are written
 * by staff (no free text from residents).
 *
 * @property string $id
 * @property int $building_id
 * @property int|null $section_id
 * @property CarbonImmutable $opens_at
 * @property CarbonImmutable $closes_at
 * @property CarbonImmutable|null $closed_at
 * @property bool $push_requested
 * @property CarbonImmutable|null $pushed_at
 * @property CarbonImmutable|null $voters_released_at
 * @property int|null $created_by
 * @property CarbonImmutable $created_at
 * @property-read Section|null $section
 */
class Poll extends Model
{
    use BelongsToBuilding;
    use HasTranslations;
    use HasUlids;

    /** @var list<string> */
    public array $translatable = ['question', 'body'];

    protected $fillable = [
        'building_id', 'section_id', 'question', 'body', 'opens_at', 'closes_at', 'closed_at', 'push_requested',
        'pushed_at', 'voters_released_at', 'created_by',
    ];

    protected $attributes = ['push_requested' => false];

    protected function casts(): array
    {
        return [
            'section_id' => 'integer',
            'opens_at' => 'immutable_datetime',
            'closes_at' => 'immutable_datetime',
            'closed_at' => 'immutable_datetime',
            'push_requested' => 'boolean',
            'pushed_at' => 'immutable_datetime',
            'voters_released_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }

    public function isOpen(?CarbonImmutable $now = null): bool
    {
        $now ??= CarbonImmutable::now();

        return $this->closed_at === null && $this->opens_at->lessThanOrEqualTo($now) && $this->closes_at->greaterThan($now);
    }

    public function isClosed(?CarbonImmutable $now = null): bool
    {
        $now ??= CarbonImmutable::now();

        return $this->closed_at !== null || $this->closes_at->lessThanOrEqualTo($now);
    }

    /**
     * When voting ended (manual close or the close date).
     */
    public function endedAt(): CarbonImmutable
    {
        return $this->closed_at !== null && $this->closed_at->lessThan($this->closes_at) ? $this->closed_at : $this->closes_at;
    }

    /**
     * Already opened (open or closed; drafts with a future opening are staff-only).
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeStarted(Builder $query, ?CarbonImmutable $now = null): Builder
    {
        return $query->where('opens_at', '<=', $now ?? CarbonImmutable::now());
    }

    /**
     * @param  Builder<self>  $query
     * @param  list<int>|null  $sectionIds
     * @return Builder<self>
     */
    public function scopeForSections(Builder $query, ?array $sectionIds): Builder
    {
        if ($sectionIds === null) {
            return $query;
        }

        return $query->where(fn (Builder $q) => $q->whereNull('section_id')->orWhereIn('section_id', $sectionIds));
    }

    /** @return HasMany<PollOption, $this> */
    public function options(): HasMany
    {
        return $this->hasMany(PollOption::class)->orderBy('position');
    }

    /** @return HasMany<PollVote, $this> */
    public function votes(): HasMany
    {
        return $this->hasMany(PollVote::class);
    }

    /** @return BelongsTo<Section, $this> */
    public function section(): BelongsTo
    {
        return $this->belongsTo(Section::class);
    }
}
