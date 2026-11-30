<?php

namespace App\Models;

use App\Enums\StockUnit;
use App\Models\Concerns\HasStock;
use App\Models\Concerns\IsMaster;
use Illuminate\Database\Eloquent\Model;

/**
 * The board behind a framed picture (MDF, foam board…), cut to the frame's inside size. Chosen by us,
 * not the customer: each surface that needs one has a default board (a paper print, an unstretched
 * canvas), and the customer's own artwork framed as it is gets the default board.
 */
class BackingBoard extends Model
{
    use HasStock, IsMaster;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'thickness_mm' => 'decimal:1',
            'cost_per_m2' => 'integer',
            'max_sheet_width_mm' => 'integer',
            'max_sheet_height_mm' => 'integer',
            'is_default' => 'boolean',
        ];
    }

    public function stockUnit(): StockUnit
    {
        return StockUnit::Sheet;
    }

    /**
     * The board a framed piece gets: none without a frame (or frame advice); the default board for the
     * customer's own artwork framed as it is; otherwise the surface's own board, if it needs one.
     */
    public static function for(?Substrate $substrate, bool $framed, bool $frameOnly): ?self
    {
        if (! $framed) {
            return null;
        }
        if ($frameOnly) {
            return self::query()->where('is_active', true)->where('is_default', true)->orderBy('sort_order')->first();
        }

        return $substrate?->backing_board_id ? self::find($substrate->backing_board_id) : null;
    }
}
