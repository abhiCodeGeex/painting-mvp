<?php

namespace App\Models;

use App\Enums\StockUnit;
use App\Models\Concerns\HasStock;
use App\Models\Concerns\IsMaster;
use Illuminate\Database\Eloquent\Model;

/**
 * A paint or ink colour used by the machines (e.g. "Oil – Titanium white", "Giclée ink – Cyan"),
 * stocked in millilitres. Each machine medium lists how many ml of each it uses per m².
 */
class Paint extends Model
{
    use HasStock, IsMaster;

    protected $guarded = ['id'];

    public function stockUnit(): StockUnit
    {
        return StockUnit::Millilitre;
    }
}
