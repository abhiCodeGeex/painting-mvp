<?php

namespace App\Http\Controllers\Portal;

use App\Domain\Orders\ReadyPieceSale;
use App\Http\Controllers\Controller;
use App\Http\Presenters\EnquiryPresenter;
use App\Models\Address;
use App\Models\Artwork;
use App\Models\Category;
use App\Models\Customer;
use App\Models\ReadyPiece;
use App\Support\MediaUrl;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * "Ready to ship": finished pieces in stock, bought straight away (no quotation to wait for).
 */
class ShopController extends Controller
{
    public function index(): Response
    {
        $pieces = self::onSale()->with(['artwork.media', 'artwork.artist', 'artwork.categories.parent', 'media', 'stockItem'])->get()
            ->filter(fn (ReadyPiece $p) => $p->available() > 0);

        $paintings = $pieces->groupBy('artwork_id')->map(function ($group) {
            $artwork = $group->first()->artwork;

            return [
                'id' => $artwork->id,
                // "Canvas Paintings" and "Canvas Paintings › Floral": filtering by either finds it.
                'categories' => $artwork->categories
                    ->flatMap(fn (Category $c) => array_filter([$c->parent?->name, $c->fullName()]))->unique()->values()->all(),
                'title' => $artwork->title,
                'artist' => $artwork->artist?->name,
                'image' => $group->first()->imageUrl('thumb') ?? (($m = $artwork->getFirstMedia('main')) ? MediaUrl::for($m, 'thumb') : null),
                'from_price' => (int) $group->min('price'),
                'options' => $group->count(),
            ];
        })->sortBy('title')->values();

        return Inertia::render('shop/index', [
            'paintings' => $paintings,
            // Only categories that have something ready to ship, in catalogue order.
            'categories' => Category::active()->whereNull('parent_id')->ordered()
                ->with(['children' => fn ($q) => $q->active()->ordered()])->get()
                ->flatMap(fn (Category $c) => [$c->name, ...$c->children->map(fn (Category $child) => "{$c->name} › {$child->name}")])
                ->filter(fn (string $name) => $paintings->contains(fn ($p) => in_array($name, $p['categories'], true)))
                ->values(),
        ]);
    }

    public function show(Request $request, Artwork $artwork): Response
    {
        $pieces = self::onSale()->where('artwork_id', $artwork->id)
            ->with(['medium', 'substrate', 'frame', 'mat', 'glazing', 'media', 'stockItem', 'artwork.media'])
            ->orderBy('width_mm')->orderBy('price')->get()
            ->filter(fn (ReadyPiece $p) => $p->available() > 0);
        abort_if($pieces->isEmpty(), 404);

        return Inertia::render('shop/show', [
            'painting' => [
                'id' => $artwork->id,
                'title' => $artwork->title,
                'artist' => $artwork->artist?->name,
                'description' => $artwork->description,
                'image' => ($m = $artwork->getFirstMedia('main')) ? MediaUrl::for($m, 'preview') : null,
            ],
            'pieces' => $pieces->map(fn (ReadyPiece $p) => [
                'id' => $p->id,
                'code' => $p->code,
                'size' => $p->sizeLabel(),
                'medium' => $p->medium?->name,
                'surface' => $p->substrate?->name,
                'frame' => $p->frame?->name,
                'mat' => $p->mat?->name,
                'glazing' => $p->glazing?->name,
                'description' => $p->description,
                'price' => $p->price,
                'available' => $p->available(),
                'photos' => $p->photoUrls(),
            ])->values(),
            'addresses' => $this->customer($request)->addresses()->where('kind', 'delivery')->with('state')->get()
                ->map(fn (Address $a) => EnquiryPresenter::address($a))->values(),
        ]);
    }

    /** What buying would cost (packing & delivery and GST for the chosen address), before placing the order. */
    public function preview(Request $request, ReadyPiece $piece, ReadyPieceSale $sale): JsonResponse
    {
        $data = $request->validate(['quantity' => ['required', 'integer', 'min:1', 'max:100'], 'address_id' => ['nullable', 'integer']]);
        $customer = $this->customer($request);
        abort_unless($piece->is_active, 404);

        return response()->json($sale->preview($piece->load('artwork', 'stockItem'), $customer, (int) $data['quantity'], $this->address($customer, $data['address_id'] ?? null)));
    }

    public function buy(Request $request, ReadyPiece $piece, ReadyPieceSale $sale): RedirectResponse
    {
        $customer = $this->customer($request);
        $data = $request->validate([
            'quantity' => ['required', 'integer', 'min:1', 'max:100'],
            'address_id' => ['required', 'integer'],
            'token_amount' => ['required', 'numeric', 'min:0'],
        ], [
            'address_id.required' => 'Choose where to deliver.',
            'token_amount.required' => 'Enter how much you will pay now as the token amount.',
        ]);
        $address = $this->address($customer, $data['address_id']) ?? abort(422, 'Choose one of your delivery addresses.');

        $order = $sale->buy($piece->load('artwork', 'stockItem'), $customer, $request->user(), (int) $data['quantity'], $address,
            Money::toPaise((string) $data['token_amount']));

        return to_route('portal.enquiries.show', $order->enquiry_id)
            ->with('success', "Order {$order->number} placed. Please pay the token amount to confirm it.");
    }

    /** @return Builder<ReadyPiece> */
    private static function onSale(): Builder
    {
        return ReadyPiece::query()->where('is_active', true)->whereHas('artwork', fn (Builder $q) => $q->where('is_active', true));
    }

    private function customer(Request $request): Customer
    {
        return $request->user()->customer ?? abort(403);
    }

    private function address(Customer $customer, mixed $id): ?Address
    {
        return $id ? $customer->addresses()->with('state')->whereKey((int) $id)->first() : null;
    }
}
