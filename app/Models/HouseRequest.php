<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\HouseRequestCategory;
use App\Enums\HouseRequestPlace;
use App\Enums\HouseRequestStatus;
use App\Gdpr\CoreGate;
use App\Tenancy\BelongsToBuilding;
use App\Tenancy\CurrentBuilding;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Translatable\HasTranslations;

/**
 * A request to the manager (MGR-002 "Pieteikumi pārvaldniekam"). House data; ULID id. Residents see the structured
 * fields, the apartment COUNT of "Arī mani skar" and the staff-written `public_note`; the reporter's `details` and
 * photo are visible to the reporter, building_admin and the elder of the stairwell only (HouseRequestPolicy).
 * Model guard: gate L-core must be open for every new request (personal data: reporter, note, photo).
 *
 * @property string $id
 * @property int $building_id
 * @property int|null $section_id
 * @property HouseRequestCategory $category
 * @property HouseRequestPlace|null $place
 * @property int|null $floor
 * @property string|null $details
 * @property string|null $photo_path
 * @property int|null $photo_bytes
 * @property CarbonImmutable|null $photo_deleted_at
 * @property HouseRequestStatus $status
 * @property bool $is_open
 * @property string|null $manager_ref
 * @property CarbonImmutable|null $reported_at
 * @property CarbonImmutable|null $resolved_at
 * @property string $source
 * @property int|null $created_by_user_id
 * @property int|null $created_by_apartment_id
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property int|null $supports_count
 * @property-read Section|null $section
 */
class HouseRequest extends Model
{
    use BelongsToBuilding;
    use HasTranslations;
    use HasUlids;

    /** @var list<string> */
    public array $translatable = ['public_note'];

    protected $fillable = [
        'id', 'building_id', 'section_id', 'category', 'place', 'floor', 'details', 'public_note', 'photo_path', 'photo_bytes',
        'photo_deleted_at', 'status', 'manager_ref', 'reported_at', 'resolved_at', 'source', 'created_by_user_id',
        'created_by_apartment_id',
    ];

    protected $hidden = ['details', 'photo_path'];

    protected $attributes = ['status' => 'new', 'source' => 'resident'];

    protected static function booted(): void
    {
        static::creating(static function (self $request): void {
            CoreGate::assertOpen(CurrentBuilding::get());
        });
    }

    protected function casts(): array
    {
        return [
            'category' => HouseRequestCategory::class,
            'place' => HouseRequestPlace::class,
            'status' => HouseRequestStatus::class,
            'is_open' => 'boolean',
            'floor' => 'integer',
            'section_id' => 'integer',
            'photo_bytes' => 'integer',
            'photo_deleted_at' => 'immutable_datetime',
            'reported_at' => 'immutable_date',
            'resolved_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeOpen(Builder $query): Builder
    {
        return $query->where('is_open', true);
    }

    /** @return HasMany<HouseRequestSupport, $this> */
    public function supports(): HasMany
    {
        return $this->hasMany(HouseRequestSupport::class);
    }

    /** @return BelongsTo<Section, $this> */
    public function section(): BelongsTo
    {
        return $this->belongsTo(Section::class);
    }

    public function hasPhoto(): bool
    {
        return $this->photo_path !== null && $this->photo_deleted_at === null;
    }

    /**
     * The staff note in the given locale (falls back to the other language, never to a raw key).
     */
    public function publicNote(?string $locale = null): ?string
    {
        $locale ??= app()->getLocale();
        $note = $this->getTranslation('public_note', $locale, false);
        if ($note === '' || $note === null) {
            $note = $this->getTranslation('public_note', $locale === 'lv' ? 'ru' : 'lv', false);
        }

        return $note === '' ? null : $note;
    }
}
