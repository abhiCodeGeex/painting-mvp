<?php

namespace App\Domain\Orders;

use App\Domain\Quotes\QuoteBuilder;
use App\Enums\StockUnit;
use App\Models\BackingBoard;
use App\Models\Frame;
use App\Models\Glazing;
use App\Models\Mat;
use App\Models\Order;
use App\Models\Paint;
use App\Models\QuoteLine;
use App\Models\ReadyPiece;
use App\Models\StockItem;
use App\Models\StockMovement;
use App\Models\Substrate;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Takes the materials an order uses out of stock when it is placed, and puts them back when it is
 * cancelled. What each piece uses comes from the pricing engine (the same lengths and sizes it prices):
 *
 * - metres (mouldings), m² (e.g. stretched canvas) and ml (machine paint / ink): the exact amount × quantity;
 * - sheets and rolls (mats, glass, paper, panels, canvas rolls): whole sheets — as many pieces as fit on
 *   one sheet of the item's saved size, rounded up; with no size saved, one sheet per piece.
 *
 * Taking never blocks the order: when stock runs short it goes to 0 and the shortfall is recorded.
 */
class OrderStock
{
    private const MODELS = [
        'frame' => Frame::class,
        'substrate' => Substrate::class,
        'mat' => Mat::class,
        'glazing' => Glazing::class,
        'paint' => Paint::class,
        'backing' => BackingBoard::class,
        'ready_piece' => ReadyPiece::class,
    ];

    /**
     * What the order needs, per stock item: [stock_item_id => ['item' => StockItem, 'quantity' => float]].
     *
     * @return array<int, array{item: StockItem, quantity: float}>
     */
    public function needs(Order $order): array
    {
        $needs = [];
        $lines = $order->quote->lines()->with('enquiryLine.enquiry')->get()->filter(fn (QuoteLine $l) => $l->counts());

        foreach ($lines as $line) {
            $qty = max(1, (int) $line->quantity);
            foreach ($this->materialsFor($line) as $m) {
                $model = self::MODELS[$m['type']] ?? null;
                $item = $model ? StockItem::where('stockable_type', $model)->where('stockable_id', $m['id'])->first() : null;
                if (! $item) {
                    continue; // not a stocked item (e.g. "No glazing")
                }

                $amount = match ($item->unit) {
                    StockUnit::Metre => ($m['metres'] ?? 0) * $qty,
                    StockUnit::SquareMetre => (($m['w'] ?? 0) * ($m['h'] ?? 0) / 1_000_000) * $qty,
                    StockUnit::Millilitre => ($m['ml'] ?? 0) * $qty,
                    // A ready-made piece: the finished piece itself, one per piece ordered.
                    StockUnit::Piece => ($m['pieces'] ?? 1) * $qty,
                    default => $this->sheets($item, (int) ($m['w'] ?? 0), (int) ($m['h'] ?? 0), $qty),
                };
                if ($amount <= 0) {
                    continue;
                }
                $needs[$item->id] ??= ['item' => $item, 'quantity' => 0.0];
                $needs[$item->id]['quantity'] += $amount;
            }
        }

        foreach ($needs as &$need) {
            $need['quantity'] = round($need['quantity'], 2);
        }

        return $needs;
    }

    /** Takes the order's materials out of stock (once). Returns what could not be covered. */
    public function take(Order $order, ?User $by = null): array
    {
        if ($order->stock_taken_at) {
            return [];
        }

        $shortages = [];
        DB::transaction(function () use ($order, $by, &$shortages): void {
            foreach ($this->needs($order) as ['item' => $item, 'quantity' => $quantity]) {
                $movement = $item->moveForOrder(-$quantity, $order, "Used for order {$order->number}", $by);
                if ($movement->shortfall > 0) {
                    $shortages[] = $item->name().': short by '.StockItem::formatQuantity($movement->shortfall, $item->unit);
                }
            }
            $order->forceFill(['stock_taken_at' => now()])->save();
        });

        return $shortages;
    }

    /** Puts back exactly what was taken for the order (e.g. it was cancelled). */
    public function giveBack(Order $order, string $reason, ?User $by = null): void
    {
        if (! $order->stock_taken_at) {
            return;
        }

        DB::transaction(function () use ($order, $reason, $by): void {
            $net = StockMovement::where('order_id', $order->id)->get(['stock_item_id', 'change'])
                ->groupBy('stock_item_id')
                ->map(fn ($rows) => round((float) $rows->sum('change'), 2));

            foreach ($net as $itemId => $change) {
                if ($change < 0 && ($item = StockItem::find($itemId))) {
                    $item->moveForOrder(-$change, $order, "Back from order {$order->number} ({$reason})", $by);
                }
            }
            $order->forceFill(['stock_taken_at' => null])->save();
        });
    }

    /**
     * The materials one piece of this line uses (from the pricing engine; none for hand-added lines).
     *
     * @return list<array<string, mixed>>
     */
    private function materialsFor(QuoteLine $line): array
    {
        if (is_array($line->breakdown['materials'] ?? null)) {
            return $line->breakdown['materials'];
        }
        if (! $line->enquiryLine) {
            return [];
        }

        // Quotes made before materials were recorded: work them out again from the enquiry line.
        return app(QuoteBuilder::class)->linePrice($line->enquiryLine, $line->enquiryLine->enquiry, $line->artist_id, backing: $line->backing)['breakdown']['materials'] ?? [];
    }

    /** Whole sheets for $qty pieces of w × h mm: pieces per sheet from the item's sheet size, else 1 each. */
    private function sheets(StockItem $item, int $w, int $h, int $qty): float
    {
        [$sheetW, $sheetH] = $this->sheetSize($item);
        $perSheet = ($sheetW && $sheetH && $w > 0 && $h > 0)
            ? max(intdiv($sheetW, $w) * intdiv($sheetH, $h), intdiv($sheetW, $h) * intdiv($sheetH, $w))
            : 0;

        return $perSheet > 0 ? (float) ceil($qty / $perSheet) : (float) $qty;
    }

    /** @return array{0: ?int, 1: ?int} */
    private function sheetSize(StockItem $item): array
    {
        $s = $item->stockable;

        return match (true) {
            $s instanceof Mat, $s instanceof BackingBoard => [$s->max_sheet_width_mm, $s->max_sheet_height_mm],
            $s instanceof Glazing, $s instanceof Substrate => [$s->max_width_mm ?? null, $s->max_height_mm ?? null],
            default => [null, null],
        };
    }
}
