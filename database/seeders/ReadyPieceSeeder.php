<?php

namespace Database\Seeders;

use App\Domain\Pricing\LineConfig;
use App\Domain\Pricing\PricingEngine;
use App\Domain\Quotes\QuoteBuilder;
use App\Models\Artwork;
use App\Models\Frame;
use App\Models\Glazing;
use App\Models\Mat;
use App\Models\Medium;
use App\Models\ReadyPiece;
use App\Models\Substrate;
use Illuminate\Database\Seeder;

/**
 * Demo ready-made pieces (local development): well-known paintings from the current categories, each in
 * a few finished sizes and finishes made from our own materials. The cost to make each one is worked
 * out by the pricing engine from those materials and size; the selling price is that cost × 1.8,
 * rounded to ₹50. Photos are the painting's image (staff replace them with photos of the real piece).
 * Runs safely more than once.
 */
class ReadyPieceSeeder extends Seeder
{
    /** Painting code => whether it is devotional (gold frame for the large piece). */
    private const PAINTINGS = [
        'MUS-AIC-4783' => false,    // Poppy Field (Giverny) — Canvas Paintings › Scenery
        'MUS-AIC-16568' => false,   // Water Lilies — Canvas Paintings › Floral
        'MUS-AIC-28560' => false,   // The Bedroom — Canvas Paintings › Modern
        'MUS-AIC-24645' => false,   // The Great Wave off Kanagawa — Canvas Paintings › Movies, TV & Anime
        'MUS-MET-456958' => true,   // Pichwai Hanging — Canvas Paintings › Pichwai
        'MUS-MET-75274' => true,    // Buddha Shakyamuni — Vastu & Divinity › Buddha
        'MUS-AIC-93926' => true,    // Krishna and Radha in a Pavilion — Vastu & Divinity › Radha Krishna Ji
        'MUS-MET-435702' => false,  // The Horse Fair — Vastu & Divinity › Running Horses
    ];

    public function run(): void
    {
        $id = fn (string $model, string $col, string $value) => $model::where($col, $value)->value('id');
        $m = [
            'giclee' => $id(Medium::class, 'name', 'Giclée print'),
            'oil' => $id(Medium::class, 'name', 'Oil on canvas'),
            'acrylic' => $id(Medium::class, 'name', 'Acrylic on canvas'),
            'paper' => $id(Substrate::class, 'name', 'Fine-art paper 310 gsm'),
            'canvas38' => $id(Substrate::class, 'name', 'Stretched canvas 38 mm'),
            'canvas20' => $id(Substrate::class, 'name', 'Stretched canvas 20 mm'),
            'oak' => $id(Frame::class, 'code', 'FR-OAK-25'),
            'floater' => $id(Frame::class, 'code', 'FR-FLT-BLK'),
            'walnut' => $id(Frame::class, 'code', 'FR-WAL-30'),
            'gold' => $id(Frame::class, 'code', 'FR-GLD-40'),
            'white' => $id(Frame::class, 'code', 'FR-WHT-20'),
            'ivory' => $id(Mat::class, 'code', 'MAT-IVR'),
            'float' => $id(Glazing::class, 'name', 'Float glass 2 mm'),
        ];
        if (in_array(null, $m, true)) {
            return; // materials not seeded
        }

        $engine = app(PricingEngine::class);
        $n = 0;
        foreach (self::PAINTINGS as $code => $devotional) {
            $artwork = Artwork::where('code', $code)->where('is_active', true)->first();
            if (! $artwork?->getFirstMedia('main') || ! $artwork->native_width_mm) {
                continue;
            }
            $ratio = $artwork->native_height_mm / $artwork->native_width_mm;

            // Picture size by its long side (cm), then the finish for that size.
            $variants = [
                [400, ['medium_id' => $m['giclee'], 'substrate_id' => $m['paper'], 'frame_id' => $m['oak'], 'mat_id' => $m['ivory'], 'glazing_id' => $m['float']], 'OAK'],
                [600, ['medium_id' => $m['oil'], 'substrate_id' => $m['canvas38'], 'frame_id' => $m['floater']], 'FLT'],
                [900, ['medium_id' => $m['acrylic'], 'substrate_id' => $m['canvas20'], 'frame_id' => $devotional ? $m['gold'] : $m['walnut']], $devotional ? 'GLD' : 'WAL'],
            ];
            if ($n % 2 === 0) {
                $variants[] = [750, ['medium_id' => $m['giclee'], 'substrate_id' => $m['canvas38'], 'frame_id' => $devotional ? $m['gold'] : $m['white']], $devotional ? 'GLD' : 'WHT'];
            }

            foreach ($variants as $i => [$long, $finish, $frameTag]) {
                [$w, $h] = $ratio >= 1 ? [(int) round($long / $ratio / 10) * 10, $long] : [$long, (int) round($long * $ratio / 10) * 10];
                $r = $engine->price(LineConfig::fromArray([
                    'source_type' => 'catalog', 'artwork_id' => $artwork->id, 'size_reference' => 'image',
                    'width_mm' => $w, 'height_mm' => $h, 'quantity' => 1, ...$finish,
                ]));
                $cost = QuoteBuilder::costOf($r);
                $outerW = $r['dimensions']['outer_w'];
                $outerH = $r['dimensions']['outer_h'];

                $piece = ReadyPiece::firstOrCreate(
                    ['code' => 'RM-'.str_replace('MUS-', '', $code).'-'.round($outerW / 10).'x'.round($outerH / 10).'-'.$frameTag],
                    [
                        'artwork_id' => $artwork->id, 'width_mm' => $outerW, 'height_mm' => $outerH, ...$finish,
                        'cost' => $cost,
                        'price' => (int) (round($cost * 1.8 / 5_000) * 5_000),
                        'sort_order' => $i,
                    ],
                );
                if (! $piece->hasMedia('photos')) {
                    $piece->addMedia($artwork->getFirstMedia('main')->getPath())->preservingOriginal()->toMediaCollection('photos');
                }
                if ($piece->wasRecentlyCreated) {
                    $piece->stockItem?->countAs(1 + (($n + $i) % 4), 'Opening stock');
                }
            }
            $n++;
        }
    }
}
