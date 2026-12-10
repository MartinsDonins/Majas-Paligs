<?php

declare(strict_types=1);

namespace App\Models;

use App\Tenancy\BelongsToBuilding;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * One month of water-loss figures from the manager's bill (WATER-001): house meter vs the sum of the apartment
 * meters, the loss charge for the whole house and the number of billed apartments. House aggregates only — no
 * apartment's consumption is ever stored. `loss_m3` is a generated column (house − apartments).
 *
 * @property int $id
 * @property int $building_id
 * @property CarbonImmutable $period
 * @property string $house_m3
 * @property string $apartments_m3
 * @property string $loss_m3
 * @property string $loss_eur
 * @property int $apartments_count
 * @property string|null $note
 * @property int|null $created_by_user_id
 */
class WaterLossMonth extends Model
{
    use BelongsToBuilding;

    protected $fillable = ['building_id', 'period', 'house_m3', 'apartments_m3', 'loss_eur', 'apartments_count', 'note', 'created_by_user_id'];

    protected $hidden = ['note'];

    protected function casts(): array
    {
        return [
            'period' => 'immutable_date',
            'house_m3' => 'decimal:3',
            'apartments_m3' => 'decimal:3',
            'loss_m3' => 'decimal:3',
            'loss_eur' => 'decimal:2',
            'apartments_count' => 'integer',
        ];
    }

    /**
     * Average loss charge per billed apartment (EUR). An average of the house bill, never one apartment's data.
     */
    public function perApartmentEur(): float
    {
        return $this->apartments_count > 0 ? round((float) $this->loss_eur / $this->apartments_count, 2) : 0.0;
    }

    /**
     * Loss as a share of the house meter (0–100 %); null when the house meter is 0.
     */
    public function lossPercent(): ?float
    {
        $house = (float) $this->house_m3;

        return $house > 0 ? round((float) $this->loss_m3 / $house * 100, 1) : null;
    }
}
