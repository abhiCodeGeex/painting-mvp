<?php

namespace Database\Seeders;

use App\Models\BackingBoard;
use App\Models\Substrate;

/**
 * Backing boards (starting values staff can edit) and which surface uses which board when framed:
 * fine-art paper → foam board (light), unstretched canvas → MDF (rigid). The customer's own artwork
 * framed as it is gets the default board (MDF). Stretched canvas, wood panel and glass need none.
 * Runs safely more than once.
 */
class BackingBoardSeeder
{
    public function run(): void
    {
        $mdf = BackingBoard::firstOrCreate(['name' => 'MDF 3 mm'], [
            'thickness_mm' => 3, 'cost_per_m2' => 35_000, 'max_sheet_width_mm' => 1220, 'max_sheet_height_mm' => 2440,
            'is_default' => true, 'sort_order' => 0,
            'description' => 'Rigid board for canvas and heavier pieces.',
        ]);
        $foam = BackingBoard::firstOrCreate(['name' => 'Foam board 5 mm'], [
            'thickness_mm' => 5, 'cost_per_m2' => 50_000, 'max_sheet_width_mm' => 1016, 'max_sheet_height_mm' => 1524,
            'is_default' => false, 'sort_order' => 1,
            'description' => 'Light board for paper prints.',
        ]);

        $defaults = ['Fine-art paper 310 gsm' => $foam->id, 'Canvas roll (unstretched)' => $mdf->id];
        foreach ($defaults as $name => $boardId) {
            Substrate::where('name', $name)->whereNull('backing_board_id')->update(['backing_board_id' => $boardId]);
        }
    }
}
