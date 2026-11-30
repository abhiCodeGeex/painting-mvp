import { InertiaHead } from '@/inertia/head';
import { InertiaLink } from '@/inertia/link';
import { pageProps } from '@/inertia/page';
import { InertiaRouter } from '@/inertia/router';
import { AppLayout } from '@/layouts/app-layout';
import { formatInr } from '@/lib/units';
import type { Address } from '@/types/portal';
import { DIALOG_DESCRIPTION, DIALOG_HEADER, DIALOG_TITLE, UiDialog } from '@/ui/dialog';
import { Icon } from '@/ui/icon';
import { UI } from '@/ui/primitives';
import { InputError } from '@/ui/text';
import { ChangeDetectionStrategy, Component, computed, effect, inject, signal, untracked } from '@angular/core';
import { LoaderCircle, ShoppingBag } from 'lucide';

interface Piece {
    id: number;
    code: string;
    size: string;
    medium: string | null;
    surface: string | null;
    frame: string | null;
    mat: string | null;
    glazing: string | null;
    description: string | null;
    price: number;
    available: number;
    photos: string[];
}

interface Preview {
    unit_price: number;
    quantity: number;
    items: number;
    extras: { name: string; amount: number }[];
    extras_total: number;
    taxable: number;
    intra_state: boolean;
    rate: number;
    cgst: number;
    sgst: number;
    igst: number;
    total: number;
    minimum_token: number;
    available: number;
}

interface Props {
    painting: { id: number; title: string; artist: string | null; description: string | null; image: string | null };
    pieces: Piece[];
    addresses: Address[];
}

function xsrfToken(): string {
    const match = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]*)/);
    return match ? decodeURIComponent(match[1]) : '';
}

/** One painting's ready-made pieces: choose a size and a piece, then buy it straight away. */
@Component({
    imports: [InertiaHead, InertiaLink, AppLayout, UI, Icon, UiDialog, InputError],
    changeDetection: ChangeDetectionStrategy.OnPush,
    template: `
        <app-layout [breadcrumbs]="breadcrumbs()">
            <inertia-head [title]="props().painting.title" />
            <div class="mx-auto w-full max-w-6xl space-y-6 p-4 md:p-6">
                <div>
                    <a [link]="r('portal.shop.index')" class="text-muted-foreground text-sm hover:underline">← Products</a>
                    <h1 class="mt-1 text-2xl font-semibold tracking-tight">{{ props().painting.title }}</h1>
                    @if (props().painting.artist) {
                        <p class="text-muted-foreground text-sm">{{ props().painting.artist }}</p>
                    }
                </div>

                <div class="grid gap-6 lg:grid-cols-[minmax(0,1fr)_26rem]">
                    <!-- One preview: the chosen piece's photos -->
                    <div class="space-y-3 self-start lg:sticky lg:top-4">
                        <div class="bg-muted aspect-[4/3] overflow-hidden rounded-xl border" data-test="preview">
                            @if (photo(); as src) {
                                <img [src]="src" [alt]="props().painting.title" class="size-full object-contain" />
                            }
                        </div>
                        @if (selected().photos.length > 1) {
                            <div class="flex gap-2 overflow-x-auto">
                                @for (src of selected().photos; track src; let i = $index) {
                                    <button
                                        type="button"
                                        class="bg-muted size-16 shrink-0 overflow-hidden rounded-md border-2"
                                        [class.border-primary]="i === photoIndex()"
                                        [class.border-transparent]="i !== photoIndex()"
                                        (click)="photoIndex.set(i)"
                                    >
                                        <img [src]="src" alt="" class="size-full object-cover" />
                                    </button>
                                }
                            </div>
                        }
                    </div>

                    <div class="space-y-5">
                        <section>
                            <h2 class="mb-2 text-sm font-medium">Size <span class="text-muted-foreground font-normal">(frame included)</span></h2>
                            <div class="grid grid-cols-2 gap-2 sm:grid-cols-3 lg:grid-cols-2" data-test="sizes">
                                @for (s of sizeOptions(); track s.size) {
                                    <button
                                        type="button"
                                        class="hover:border-foreground/40 rounded-lg border px-3 py-2 text-left transition-colors"
                                        [class.border-primary]="s.size === size()"
                                        [class.ring-1]="s.size === size()"
                                        [class.ring-primary]="s.size === size()"
                                        (click)="chooseSize(s.size)"
                                    >
                                        <span class="block text-sm font-medium">{{ s.size }}</span>
                                        <span class="text-muted-foreground block text-xs tabular-nums">
                                            {{ s.count > 1 ? 'from ' : '' }}{{ rupees(s.from) }}
                                        </span>
                                    </button>
                                }
                            </div>
                        </section>

                        <section>
                            <h2 class="mb-2 text-sm font-medium">Finish</h2>
                            <div class="divide-y rounded-lg border" role="radiogroup" data-test="pieces">
                                @for (p of shown(); track p.id) {
                                    <label
                                        class="hover:bg-muted/50 flex cursor-pointer items-center gap-3 px-3 py-2.5"
                                        [class.bg-muted]="p.id === selected().id"
                                    >
                                        <input
                                            type="radio"
                                            name="piece"
                                            class="accent-primary"
                                            [checked]="p.id === selected().id"
                                            (change)="choose(p)"
                                        />
                                        <span class="min-w-0 flex-1">
                                            <span class="block text-sm font-medium">{{ p.frame ? p.frame + ' frame' : 'No frame' }}</span>
                                            <span class="text-muted-foreground block truncate text-xs">{{ finishLine(p) }}</span>
                                        </span>
                                        <span class="text-sm font-semibold tabular-nums">{{ rupees(p.price) }}</span>
                                    </label>
                                }
                            </div>
                        </section>

                        @if (selected(); as p) {
                            <section class="space-y-3 rounded-xl border p-4" data-test="chosen">
                                <dl class="text-muted-foreground grid grid-cols-[auto_1fr] gap-x-4 gap-y-1 text-sm">
                                    <dt>Size</dt>
                                    <dd class="text-foreground">{{ p.size }}</dd>
                                    @if (p.medium) {
                                        <dt>Medium</dt>
                                        <dd class="text-foreground">{{ p.medium }}</dd>
                                    }
                                    @if (p.surface) {
                                        <dt>Surface</dt>
                                        <dd class="text-foreground">{{ p.surface }}</dd>
                                    }
                                    <dt>Frame</dt>
                                    <dd class="text-foreground">{{ p.frame ?? 'No frame' }}</dd>
                                    @if (p.mat) {
                                        <dt>Mat</dt>
                                        <dd class="text-foreground">{{ p.mat }}</dd>
                                    }
                                    @if (p.glazing) {
                                        <dt>Glass</dt>
                                        <dd class="text-foreground">{{ p.glazing }}</dd>
                                    }
                                </dl>
                                @if (p.description) {
                                    <p class="text-muted-foreground text-sm">{{ p.description }}</p>
                                }
                                <div class="flex items-end justify-between gap-3 border-t pt-3">
                                    <div>
                                        <div class="text-2xl font-semibold tabular-nums">{{ rupees(p.price) }}</div>
                                        <div class="text-muted-foreground text-xs">
                                            before GST ·
                                            <span [class.text-amber-700]="p.available <= 2"
                                                >{{ p.available }} {{ p.available === 1 ? 'left' : 'in stock' }}</span
                                            >
                                        </div>
                                    </div>
                                    <button ui-button type="button" (click)="start(p)" [attr.data-test]="'buy-' + p.id">
                                        <svg [icon]="ShoppingBag" class="size-4" /> Buy now
                                    </button>
                                </div>
                            </section>
                        }
                    </div>
                </div>
            </div>

            <ui-dialog [open]="!!buying()" (openChange)="!$event && buying.set(null)" contentClass="sm:max-w-md">
                @if (buying(); as p) {
                    <div [class]="h">
                        <h2 [class]="t">Buy {{ props().painting.title }}</h2>
                        <p [class]="d">{{ p.size }} · {{ p.frame ?? 'no frame' }} · {{ inr(p.price) }} each, before GST</p>
                    </div>
                    <div class="grid gap-3">
                        <div class="grid grid-cols-[1fr_6rem] gap-3">
                            <div>
                                <label ui-label for="buy-address">Deliver to</label>
                                @if (props().addresses.length) {
                                    <select
                                        ui-select
                                        id="buy-address"
                                        [value]="addressId() ?? ''"
                                        (change)="addressId.set(+$any($event.target).value || null)"
                                    >
                                        @for (a of props().addresses; track a.id) {
                                            <option [value]="a.id" [selected]="a.id === addressId()">
                                                {{ a.label ? a.label + ' — ' : '' }}{{ a.one_line }}
                                            </option>
                                        }
                                    </select>
                                } @else {
                                    <p class="text-sm"><a [link]="r('addresses.index')" class="underline">Add a delivery address</a> first.</p>
                                }
                                <input-error [message]="errors()['address_id']" />
                            </div>
                            <div>
                                <label ui-label for="buy-qty">Quantity</label>
                                <input
                                    ui-input
                                    id="buy-qty"
                                    type="number"
                                    min="1"
                                    [max]="p.available"
                                    [value]="quantity()"
                                    (input)="quantity.set(clampQty(+$any($event.target).value, p))"
                                />
                            </div>
                        </div>
                        <input-error [message]="errors()['quantity']" />

                        <div class="divide-y rounded-lg border text-sm" data-test="buy-summary">
                            @if (preview(); as v) {
                                <div class="flex justify-between gap-2 p-2.5">
                                    <span>{{ v.quantity }} × {{ inr(v.unit_price) }}</span
                                    ><span class="tabular-nums">{{ inr(v.items) }}</span>
                                </div>
                                @for (e of v.extras; track e.name) {
                                    <div class="text-muted-foreground flex justify-between gap-2 px-2.5 py-1.5">
                                        <span>{{ e.name }}</span><span class="tabular-nums">{{ inr(e.amount) }}</span>
                                    </div>
                                }
                                @if (v.intra_state) {
                                    <div class="text-muted-foreground flex justify-between gap-2 px-2.5 py-1.5">
                                        <span>CGST {{ v.rate / 2 }}% + SGST {{ v.rate / 2 }}%</span
                                        ><span class="tabular-nums">{{ inr(v.cgst + v.sgst) }}</span>
                                    </div>
                                } @else {
                                    <div class="text-muted-foreground flex justify-between gap-2 px-2.5 py-1.5">
                                        <span>IGST {{ v.rate }}%</span><span class="tabular-nums">{{ inr(v.igst) }}</span>
                                    </div>
                                }
                                <div class="flex justify-between gap-2 p-2.5 font-semibold">
                                    <span>Total incl. GST</span><span class="tabular-nums">{{ inr(v.total) }}</span>
                                </div>
                            } @else {
                                <div class="text-muted-foreground flex items-center gap-2 p-3">
                                    <svg [icon]="LoaderCircle" class="size-4 animate-spin" /> Working out the total…
                                </div>
                            }
                        </div>

                        @if (preview(); as v) {
                            <div>
                                <label ui-label for="buy-token">Pay now as the token</label>
                                <div class="relative mt-1">
                                    <span class="text-muted-foreground pointer-events-none absolute inset-y-0 left-3 flex items-center text-sm"
                                        >₹</span
                                    >
                                    <input
                                        ui-input
                                        id="buy-token"
                                        type="number"
                                        class="pl-7 tabular-nums"
                                        [min]="v.minimum_token / 100"
                                        [max]="v.total / 100"
                                        [value]="token()"
                                        (input)="token.set($any($event.target).value)"
                                    />
                                </div>
                                <p class="text-muted-foreground mt-1 text-xs">
                                    Minimum {{ inr(v.minimum_token) }}. The balance of {{ inr(balance()) }} is due when it is delivered.
                                </p>
                                <input-error [message]="tokenError() ?? errors()['token_amount']" />
                            </div>
                        }
                        <input-error [message]="errors()['piece']" />

                        <div class="flex justify-end gap-2">
                            <button ui-button variant="outline" type="button" (click)="buying.set(null)">Not yet</button>
                            <button
                                ui-button
                                type="button"
                                class="bg-emerald-600 text-white hover:bg-emerald-700"
                                [disabled]="busy() || !preview() || !addressId() || !!tokenError()"
                                (click)="buy(p)"
                                data-test="place-order"
                            >
                                @if (busy()) {
                                    <svg [icon]="LoaderCircle" class="size-4 animate-spin" />
                                }
                                Place order · pay {{ inr(tokenPaise()) }} now
                            </button>
                        </div>
                    </div>
                }
            </ui-dialog>
        </app-layout>
    `,
})
export default class ShopShow {
    protected props = pageProps<Props>();
    private router = inject(InertiaRouter);
    protected readonly ShoppingBag = ShoppingBag;
    protected readonly LoaderCircle = LoaderCircle;
    protected readonly h = DIALOG_HEADER;
    protected readonly t = DIALOG_TITLE;
    protected readonly d = DIALOG_DESCRIPTION;
    protected r = route;
    protected inr = (paise: number) => formatInr(paise, true);
    /** Whole-rupee prices without ".00". */
    protected rupees = (paise: number) => formatInr(paise, paise % 100 !== 0);

    /** Each size once, with its lowest price and how many finishes it comes in. */
    protected sizeOptions = computed(() => {
        const out: { size: string; from: number; count: number }[] = [];
        for (const p of this.props().pieces) {
            const s = out.find((o) => o.size === p.size);
            if (s) {
                s.from = Math.min(s.from, p.price);
                s.count++;
            } else out.push({ size: p.size, from: p.price, count: 1 });
        }
        return out;
    });
    protected size = signal<string>(this.props().pieces[0]?.size ?? '');
    protected shown = computed(() => this.props().pieces.filter((p) => p.size === this.size()));
    private chosenId = signal<number | null>(null);
    /** The chosen finish in the chosen size (the cheapest until the customer picks one). */
    protected selected = computed(() => this.shown().find((p) => p.id === this.chosenId()) ?? this.shown()[0]);
    protected photoIndex = signal(0);
    protected photo = computed(() => this.selected()?.photos[this.photoIndex()] ?? this.selected()?.photos[0] ?? this.props().painting.image);

    chooseSize(size: string): void {
        this.size.set(size);
        this.chosenId.set(null);
        this.photoIndex.set(0);
    }

    choose(p: Piece): void {
        this.chosenId.set(p.id);
        this.photoIndex.set(0);
    }

    /** "Oil on canvas · Stretched canvas 38 mm · Ivory mat · Float glass 2 mm" */
    finishLine(p: Piece): string {
        return [p.medium, p.surface, p.mat ? p.mat + ' mat' : null, p.glazing].filter(Boolean).join(' · ');
    }
    protected breadcrumbs = computed(() => [
        { title: 'Products', href: route('portal.shop.index') },
        { title: this.props().painting.title, href: route('portal.shop.show', this.props().painting.id) },
    ]);

    protected buying = signal<Piece | null>(null);
    protected quantity = signal(1);
    protected addressId = signal<number | null>(null);
    protected preview = signal<Preview | null>(null);
    /** Rupees as typed. */
    protected token = signal('');
    protected busy = signal(false);
    protected errors = signal<Record<string, string>>({});
    protected tokenPaise = computed(() => Math.round((Number(this.token()) || 0) * 100));
    protected balance = computed(() => Math.max(0, (this.preview()?.total ?? 0) - this.tokenPaise()));
    protected tokenError = computed(() => {
        const v = this.preview();
        if (!v) return undefined;
        if (this.token().trim() === '' || this.tokenPaise() < v.minimum_token)
            return 'The token amount must be at least ' + this.inr(v.minimum_token) + '.';
        if (this.tokenPaise() > v.total) return 'The token cannot be more than the total.';
        return undefined;
    });

    constructor() {
        // The total follows the quantity and the address (GST depends on the state).
        effect(() => {
            const p = this.buying();
            const qty = this.quantity();
            const addressId = this.addressId();
            if (!p) return;
            untracked(() => this.loadPreview(p, qty, addressId));
        });
    }

    start(p: Piece): void {
        this.quantity.set(1);
        this.addressId.set(this.props().addresses.find((a) => a.is_default)?.id ?? this.props().addresses[0]?.id ?? null);
        this.preview.set(null);
        this.token.set('');
        this.errors.set({});
        this.buying.set(p);
    }

    clampQty(n: number, p: Piece): number {
        return Math.min(Math.max(1, Math.floor(n) || 1), p.available);
    }

    private previewSeq = 0;
    private async loadPreview(p: Piece, quantity: number, addressId: number | null): Promise<void> {
        const seq = ++this.previewSeq;
        const res = await fetch(route('portal.shop.preview', p.id), {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-XSRF-TOKEN': xsrfToken(),
                'X-Requested-With': 'XMLHttpRequest',
            },
            body: JSON.stringify({ quantity, address_id: addressId }),
        });
        if (seq !== this.previewSeq || !res.ok) return;
        const v: Preview = await res.json();
        const firstLoad = !this.preview();
        this.preview.set(v);
        // Start at the minimum token; keep what the customer typed once they have typed.
        if (firstLoad || this.tokenPaise() < v.minimum_token) this.token.set(String(v.minimum_token / 100));
    }

    buy(p: Piece): void {
        if (this.tokenError()) return;
        this.busy.set(true);
        this.errors.set({});
        this.router.post(
            route('portal.shop.buy', p.id),
            { quantity: this.quantity(), address_id: this.addressId(), token_amount: this.tokenPaise() / 100 },
            {
                onError: (errors: Record<string, string>) => this.errors.set(errors),
                onFinish: () => this.busy.set(false),
            },
        );
    }
}
