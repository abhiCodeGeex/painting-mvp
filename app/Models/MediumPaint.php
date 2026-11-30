<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * How many ml of one paint/ink a machine medium uses per m² of artwork.
 */
class MediumPaint extends Model
{
    protected $table = 'medium_paint';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['ml_per_m2' => 'float'];
    }

    /** @return BelongsTo<Medium, $this> */
    public function medium(): BelongsTo
    {
        return $this->belongsTo(Medium::class);
    }

    /** @return BelongsTo<Paint, $this> */
    public function paint(): BelongsTo
    {
        return $this->belongsTo(Paint::class);
    }
}
