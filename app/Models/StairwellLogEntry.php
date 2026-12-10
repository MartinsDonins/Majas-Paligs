<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\StairwellLogKind;
use App\Gdpr\CoreGate;
use App\Tenancy\BelongsToBuilding;
use App\Tenancy\CurrentBuilding;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Translatable\HasTranslations;

/**
 * Stairwell log entry (INFO-011 "Kāpņu telpas žurnāls"): code on the wall, damage, strangers, found / lost items, per
 * stairwell. Residents see their OWN stairwell's open entries (kind, floor, time, staff `public_note`, a staff-approved
 * photo of found/lost items); the reporter's `details` and an unapproved photo stay with the reporter, building_admin
 * and the elder of that stairwell. `code_on_wall` stores no text and no photo (DB CHECK). Model guard: gate L-core.
 *
 * @property string $id
 * @property int $building_id
 * @property int $section_id
 * @property StairwellLogKind $kind
 * @property int|null $floor
 * @property CarbonImmutable $occurred_at
 * @property string|null $details
 * @property string|null $photo_path
 * @property int|null $photo_bytes
 * @property CarbonImmutable|null $photo_deleted_at
 * @property bool $photo_public
 * @property CarbonImmutable|null $resolved_at
 * @property int|null $resolved_by_user_id
 * @property string $source
 * @property int|null $created_by_user_id
 * @property CarbonImmutable $created_at
 * @property-read Section $section
 */
class StairwellLogEntry extends Model
{
    use BelongsToBuilding;
    use HasTranslations;
    use HasUlids;

    /** @var list<string> */
    public array $translatable = ['public_note'];

    protected $fillable = [
        'id', 'building_id', 'section_id', 'kind', 'floor', 'occurred_at', 'details', 'public_note', 'photo_path', 'photo_bytes',
        'photo_deleted_at', 'photo_public', 'resolved_at', 'resolved_by_user_id', 'source', 'created_by_user_id',
    ];

    protected $hidden = ['details', 'photo_path'];

    protected $attributes = ['source' => 'resident', 'photo_public' => false];

    protected static function booted(): void
    {
        static::creating(static function (self $entry): void {
            CoreGate::assertOpen(CurrentBuilding::get());
        });
    }

    protected function casts(): array
    {
        return [
            'kind' => StairwellLogKind::class,
            'floor' => 'integer',
            'section_id' => 'integer',
            'photo_bytes' => 'integer',
            'photo_public' => 'boolean',
            'occurred_at' => 'immutable_datetime',
            'photo_deleted_at' => 'immutable_datetime',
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
        return $query->whereNull('resolved_at');
    }

    /** @return BelongsTo<Section, $this> */
    public function section(): BelongsTo
    {
        return $this->belongsTo(Section::class);
    }

    public function isOpen(): bool
    {
        return $this->resolved_at === null;
    }

    public function hasPhoto(): bool
    {
        return $this->photo_path !== null && $this->photo_deleted_at === null;
    }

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
