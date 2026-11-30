<?php

namespace Database\Seeders;

use App\Enums\MediumKind;
use App\Enums\MediumMethod;
use App\Models\Medium;
use App\Models\MediumPaint;
use App\Models\Paint;

/**
 * Starting values for machine production: paint/ink and machine cost per m² for each machine medium,
 * and how many ml of each paint/ink colour one m² uses. Rough market estimates — staff replace them
 * with their own (paint or print 1 m², measure what was used). Runs safely more than once.
 */
class PaintSeeder
{
    /**
     * Medium name => [paint cost per m² (₹), machine cost per m² (₹), [paint name => ml per m²]].
     * Oil 400 ml, acrylic 300 ml, giclée 15 ml, photographic 12 ml per m² in total.
     */
    public const MACHINE = [
        'Oil on canvas' => [900, 600, [
            'Oil – Titanium white' => 120, 'Oil – Cadmium yellow' => 60, 'Oil – Cadmium red' => 60,
            'Oil – Ultramarine blue' => 60, 'Oil – Burnt umber' => 50, 'Oil – Ivory black' => 50,
        ]],
        'Acrylic on canvas' => [450, 500, [
            'Acrylic – Titanium white' => 90, 'Acrylic – Yellow' => 45, 'Acrylic – Red' => 45,
            'Acrylic – Blue' => 45, 'Acrylic – Burnt umber' => 40, 'Acrylic – Black' => 35,
        ]],
        'Giclée print' => [400, 150, [
            'Giclée ink – Cyan' => 2, 'Giclée ink – Magenta' => 2, 'Giclée ink – Yellow' => 2,
            'Giclée ink – Light cyan' => 1.5, 'Giclée ink – Light magenta' => 1.5,
            'Giclée ink – Photo black' => 2.5, 'Giclée ink – Matte black' => 1.5, 'Giclée ink – Grey' => 2,
        ]],
        'Photographic print' => [300, 120, [
            'Photo ink – Cyan' => 2, 'Photo ink – Magenta' => 2, 'Photo ink – Yellow' => 2,
            'Photo ink – Black' => 2, 'Photo ink – Light cyan' => 2, 'Photo ink – Light magenta' => 2,
        ]],
    ];

    /** Low-stock alert per paint/ink, in ml: oils & acrylics 3 L per colour, inks about one cartridge. */
    private const ALERT_ML = ['Oil' => 3000, 'Acrylic' => 3000, 'Giclée ink' => 700, 'Photo ink' => 700];

    public function run(): void
    {
        $sort = 0;
        foreach (self::MACHINE as $mediumName => [$paintCost, $machineCost, $paints]) {
            $medium = Medium::where('name', $mediumName)->first();
            if (! $medium) {
                continue;
            }
            $medium->update(['method' => MediumMethod::Machine, 'paint_cost_per_m2' => $paintCost * 100, 'machine_cost_per_m2' => $machineCost * 100]);

            foreach ($paints as $paintName => $ml) {
                $paint = Paint::firstOrCreate(['name' => $paintName], ['sort_order' => $sort++]);
                $prefix = explode(' – ', $paintName)[0];
                $paint->stockItem?->update(['low_stock_threshold' => self::ALERT_ML[$prefix] ?? 500]);
                MediumPaint::firstOrCreate(['medium_id' => $medium->id, 'paint_id' => $paint->id], ['ml_per_m2' => $ml]);
            }
        }

        // Watercolour and the like stay with artists.
        Medium::whereNotIn('name', array_keys(self::MACHINE))->update(['method' => MediumMethod::HandPainted]);

        // Oil painted by hand, on request: priced by the artist's fee, no paint taken from stock.
        if ($oil = Medium::where('name', 'Oil on canvas')->first()) {
            $hand = Medium::firstOrCreate(['name' => 'Oil on canvas – hand-painted by artist'], [
                'kind' => MediumKind::HandPainted, 'method' => MediumMethod::HandPainted, 'sort_order' => $oil->sort_order,
            ]);
            if ($hand->wasRecentlyCreated) {
                $hand->substrates()->sync($oil->substrates()->pluck('substrates.id'));
            }
        }
    }
}
