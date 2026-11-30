<?php

namespace App\Models;

use App\Enums\StockUnit;
use App\Models\Concerns\HasStock;
use App\Models\Concerns\IsMaster;
use App\Support\MediaUrl;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Image\Enums\Fit;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * A finished piece ready to sell: a catalogue painting in one fixed size, medium, surface and frame,
 * with a fixed price (before GST), what it cost us, photos of the real piece and stock in pieces.
 * Bought straight away by customers (App\Domain\Orders\ReadyPieceSale).
 */
class ReadyPiece extends Model implements HasMedia
{
    use HasStock, InteractsWithMedia, IsMaster;

    protected $guarded = ['id'];

    /** Its name is the painting's title, so lists of stock (many pieces at once) load the painting with it. */
    protected $with = ['artwork'];

    protected function casts(): array
    {
        return ['width_mm' => 'integer', 'height_mm' => 'integer', 'price' => 'integer', 'cost' => 'integer'];
    }

    public function stockUnit(): StockUnit
    {
        return StockUnit::Piece;
    }

    protected static function booted(): void
    {
        // A finished piece is "low" only when it has run out (not under the default 20).
        static::created(fn (ReadyPiece $piece) => $piece->stockItem()->update(['low_stock_threshold' => 1]));
    }

    /** @return BelongsTo<Artwork, $this> */
    public function artwork(): BelongsTo
    {
        return $this->belongsTo(Artwork::class)->withTrashed();
    }

    /** @return BelongsTo<Medium, $this> */
    public function medium(): BelongsTo
    {
        return $this->belongsTo(Medium::class)->withTrashed();
    }

    /** @return BelongsTo<Substrate, $this> */
    public function substrate(): BelongsTo
    {
        return $this->belongsTo(Substrate::class)->withTrashed();
    }

    /** @return BelongsTo<Frame, $this> */
    public function frame(): BelongsTo
    {
        return $this->belongsTo(Frame::class)->withTrashed();
    }

    /** @return BelongsTo<Mat, $this> */
    public function mat(): BelongsTo
    {
        return $this->belongsTo(Mat::class)->withTrashed();
    }

    /** @return BelongsTo<Glazing, $this> */
    public function glazing(): BelongsTo
    {
        return $this->belongsTo(Glazing::class)->withTrashed();
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('photos')->useDisk('public');
    }

    public function registerMediaConversions(?Media $media = null): void
    {
        $this->addMediaConversion('thumb')->fit(Fit::Contain, 400, 400)->nonQueued();
        $this->addMediaConversion('preview')->fit(Fit::Max, 1600, 1600)->nonQueued();
    }

    /** "Water Lilies · 62.4 × 60.4 cm" — how stock lists, alerts and history name it. */
    protected function name(): Attribute
    {
        return Attribute::get(fn () => trim(($this->artwork?->title ?? 'Ready-made piece').' · '.$this->sizeLabel()));
    }

    public function sizeLabel(): string
    {
        $cm = fn (int $mm): string => rtrim(rtrim(number_format($mm / 10, 1), '0'), '.');

        return $cm($this->width_mm).' × '.$cm($this->height_mm).' cm';
    }

    /** "60 × 90 cm · Oil on canvas · Stretched canvas 38 mm · Frame: Walnut 30 mm · Mat: Ivory · Float glass 2 mm" */
    public function summary(): string
    {
        return collect([
            $this->sizeLabel(),
            $this->medium?->name,
            $this->substrate?->name,
            $this->frame ? 'Frame: '.$this->frame->name : 'No frame',
            $this->mat ? 'Mat: '.$this->mat->name : null,
            $this->glazing?->name,
        ])->filter()->implode(' · ');
    }

    /** How many can be bought now. */
    public function available(): int
    {
        return (int) floor($this->stockItem?->quantity ?? 0);
    }

    /** Photos of the real piece, else the painting's own image. */
    public function imageUrl(string $conversion = 'preview'): ?string
    {
        $m = $this->getFirstMedia('photos') ?? $this->artwork?->getFirstMedia('main');

        return $m ? MediaUrl::for($m, $conversion) : null;
    }

    /**
     * @return list<string>
     */
    public function photoUrls(): array
    {
        $photos = $this->getMedia('photos')->map(fn (Media $m) => MediaUrl::for($m, 'preview'))->all();

        return $photos ?: array_values(array_filter([$this->imageUrl()]));
    }
}
