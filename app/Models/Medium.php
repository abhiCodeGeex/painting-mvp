<?php

namespace App\Models;

use App\Enums\MediumKind;
use App\Enums\MediumMethod;
use App\Models\Concerns\IsMaster;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Oil, acrylic, watercolour, giclée print… (table "mediums" — Laravel would pluralise to
 * "media", which is the media library's table).
 */
class Medium extends Model
{
    use IsMaster;

    protected $table = 'mediums';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'kind' => MediumKind::class,
            'method' => MediumMethod::class,
            'paint_cost_per_m2' => 'integer',
            'machine_cost_per_m2' => 'integer',
            'min_resolution_ppi' => 'integer',
        ];
    }

    public function isMachine(): bool
    {
        return $this->method === MediumMethod::Machine;
    }

    /**
     * The paints / inks this medium uses, with ml per m² (machine mediums).
     *
     * @return HasMany<MediumPaint, $this>
     */
    public function paintUsages(): HasMany
    {
        return $this->hasMany(MediumPaint::class);
    }

    /**
     * @return BelongsToMany<Substrate, $this>
     */
    public function substrates(): BelongsToMany
    {
        return $this->belongsToMany(Substrate::class, 'medium_substrate');
    }
}
