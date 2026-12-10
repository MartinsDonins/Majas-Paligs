<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\AnnouncementCategory;
use App\Enums\AnnouncementKind;
use App\Tenancy\BelongsToBuilding;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Translatable\HasTranslations;

/**
 * Official house announcement on the "Paziņojumu dēlis" (INFO-004) or the one "Jaunajiem kaimiņiem" page (INFO-002,
 * kind=welcome). Written by building_admin (whole house or a stairwell) or a section_elder (own stairwell only),
 * LV + RU text, optional pin and expiry. Every member sees the board — also a newcomer, who sees the whole history
 * of what is still valid. Read receipts exist only as a COUNT (AnnouncementRead rows are never listed).
 *
 * @property string $id
 * @property int $building_id
 * @property int|null $section_id
 * @property AnnouncementKind $kind
 * @property AnnouncementCategory $category
 * @property bool $pinned
 * @property bool $push_requested
 * @property CarbonImmutable|null $published_at
 * @property CarbonImmutable|null $expires_at
 * @property CarbonImmutable|null $pushed_at
 * @property int|null $reads_archived
 * @property int|null $created_by
 * @property int|null $updated_by
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property int|null $reads_count
 * @property-read Section|null $section
 */
class Announcement extends Model
{
    use BelongsToBuilding;
    use HasTranslations;
    use HasUlids;

    /** @var list<string> */
    public array $translatable = ['title', 'body'];

    protected $fillable = [
        'building_id', 'section_id', 'kind', 'category', 'title', 'body', 'pinned', 'push_requested', 'published_at',
        'expires_at', 'pushed_at', 'created_by', 'updated_by',
    ];

    protected $attributes = [
        'kind' => 'notice',
        'category' => 'general',
        'pinned' => false,
        'push_requested' => false,
    ];

    protected function casts(): array
    {
        return [
            'kind' => AnnouncementKind::class,
            'category' => AnnouncementCategory::class,
            'section_id' => 'integer',
            'pinned' => 'boolean',
            'push_requested' => 'boolean',
            'published_at' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
            'pushed_at' => 'immutable_datetime',
            'reads_archived' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * Published, not expired notices (the welcome page is shown on its own).
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeVisible(Builder $query, ?CarbonImmutable $now = null): Builder
    {
        $now ??= CarbonImmutable::now();

        return $query->where('kind', AnnouncementKind::Notice->value)
            ->whereNotNull('published_at')
            ->where('published_at', '<=', $now)
            ->where(fn (Builder $q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', $now));
    }

    /**
     * Visible to a person whose stairwells are $sectionIds (house-wide notices + their stairwells' notices).
     *
     * @param  Builder<self>  $query
     * @param  list<int>|null  $sectionIds  null = every stairwell (building_admin)
     * @return Builder<self>
     */
    public function scopeForSections(Builder $query, ?array $sectionIds): Builder
    {
        if ($sectionIds === null) {
            return $query;
        }

        return $query->where(fn (Builder $q) => $q->whereNull('section_id')->orWhereIn('section_id', $sectionIds));
    }

    public function isPublished(?CarbonImmutable $now = null): bool
    {
        $now ??= CarbonImmutable::now();

        return $this->published_at !== null && $this->published_at->lessThanOrEqualTo($now)
            && ($this->expires_at === null || $this->expires_at->greaterThan($now));
    }

    public function isWelcome(): bool
    {
        return $this->kind === AnnouncementKind::Welcome;
    }

    /** @return HasMany<AnnouncementRead, $this> */
    public function reads(): HasMany
    {
        return $this->hasMany(AnnouncementRead::class);
    }

    /** @return BelongsTo<Section, $this> */
    public function section(): BelongsTo
    {
        return $this->belongsTo(Section::class);
    }

    /**
     * How many people opened it (count only; after the reads were pruned, the archived count).
     */
    public function readCount(): int
    {
        return $this->reads_archived ?? (int) ($this->reads_count ?? $this->reads()->count());
    }
}
