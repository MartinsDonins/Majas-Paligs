<?php

declare(strict_types=1);

namespace App\Models;

use App\Tenancy\BelongsToBuilding;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Translatable\HasTranslations;

/**
 * One answer of a poll (LV + RU label, position 1..8).
 *
 * @property int $id
 * @property int $building_id
 * @property string $poll_id
 * @property int $position
 * @property int|null $votes_count
 */
class PollOption extends Model
{
    use BelongsToBuilding;
    use HasTranslations;

    public $timestamps = false;

    /** @var list<string> */
    public array $translatable = ['label'];

    protected $fillable = ['building_id', 'poll_id', 'position', 'label'];

    protected function casts(): array
    {
        return ['position' => 'integer'];
    }

    /** @return BelongsTo<Poll, $this> */
    public function poll(): BelongsTo
    {
        return $this->belongsTo(Poll::class);
    }
}
