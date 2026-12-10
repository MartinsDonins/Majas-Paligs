<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\HouseEventKind;
use App\Tenancy\BelongsToBuilding;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Translatable\HasTranslations;

/**
 * House calendar entry (INFO-006, "Notikumu kalendārs"): planned outages (water / heat / lift / electricity),
 * meetings, BIS vote deadlines, maintenance visits (e.g. meter checks by stairwell). Optional reminder time
 * (`remind_at`) → one Web Push under the kind's category, sent by `comms:maintain`. No personal data.
 *
 * @property string $id
 * @property int $building_id
 * @property int|null $section_id
 * @property HouseEventKind $kind
 * @property CarbonImmutable $starts_at
 * @property CarbonImmutable|null $ends_at
 * @property string|null $link_url
 * @property CarbonImmutable|null $remind_at
 * @property CarbonImmutable|null $reminded_at
 * @property CarbonImmutable|null $cancelled_at
 * @property int|null $created_by
 * @property-read Section|null $section
 */
class HouseEvent extends Model
{
    use BelongsToBuilding;
    use HasTranslations;
    use HasUlids;

    /** @var list<string> */
    public array $translatable = ['title', 'body'];

    protected $fillable = [
        'building_id', 'section_id', 'kind', 'title', 'body', 'starts_at', 'ends_at', 'link_url', 'remind_at',
        'reminded_at', 'cancelled_at', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'kind' => HouseEventKind::class,
            'section_id' => 'integer',
            'starts_at' => 'immutable_datetime',
            'ends_at' => 'immutable_datetime',
            'remind_at' => 'immutable_datetime',
            'reminded_at' => 'immutable_datetime',
            'cancelled_at' => 'immutable_datetime',
        ];
    }

    /**
     * Not cancelled and not over yet (an entry without an end is "over" when its day ended).
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeUpcoming(Builder $query, ?CarbonImmutable $now = null): Builder
    {
        $now ??= CarbonImmutable::now();

        return $query->whereNull('cancelled_at')
            ->where(fn (Builder $q) => $q->where('ends_at', '>=', $now)
                ->orWhere(fn (Builder $q) => $q->whereNull('ends_at')->where('starts_at', '>=', $now->setTimezone('Europe/Riga')->startOfDay()->utc())));
    }

    /**
     * @param  Builder<self>  $query
     * @param  list<int>|null  $sectionIds  null = every stairwell
     * @return Builder<self>
     */
    public function scopeForSections(Builder $query, ?array $sectionIds): Builder
    {
        if ($sectionIds === null) {
            return $query;
        }

        return $query->where(fn (Builder $q) => $q->whereNull('section_id')->orWhereIn('section_id', $sectionIds));
    }

    /** @return BelongsTo<Section, $this> */
    public function section(): BelongsTo
    {
        return $this->belongsTo(Section::class);
    }
}
