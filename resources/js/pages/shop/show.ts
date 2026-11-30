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
import { LoaderCircle, ShoppingBag, Truck } from 'lucide';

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
                    <a [link]="r('portal.shop.index')" class="text-muted-foreground text-sm hover:underline">← Ready to ship</a>
                    <h1 class="mt-1 text-2xl font-semibold tracking-tight">{{ props().painting.title }}</h1>
                    @if (props().painting.artist) {
                        <p class="text-muted-foreground text-sm">{{ props().painting.artist }}</p>
                    }
                </div>

                @if (sizes().length > 1) {
                    <div class="flex flex-wrap items-center gap-2" data-test="sizes">
                        <span class="text-muted-foreground text-sm">Size</span>
                        <button ui-button size="sm" type="button" [variant]="size() === null ? 'default' : 'outline'" (click)="size.set(null)">
                            All
                        </button>
                        @for (s of sizes(); track s) {
                            <button ui-button size="sm" type="button" [variant]="size() === s ? 'default' : 'outline'" (click)="size.set(s)">
                                {{ s }}
                            </button>
                        }
                    </div>
                }

                <ul class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3" data-test="pieces">
                    @for (p of shown(); track p.id) {
                        <li class="flex flex-col overflow-hidden rounded-xl border">
                            <div class="bg-muted aspect-[4/3]">
                                @if (p.photos[0]) {
                                    <img [src]="p.photos[0]" [alt]="props().painting.title" class="size-full object-contain" />
                                }
                            </div>
                            <div class="flex flex-1 flex-col gap-2 p-4">
                                <div class="flex items-baseline justify-between gap-2">
                                    <span class="font-semibold">{{ p.size }}</span>
                                    <span class="text-lg font-semibold tabular-nums">{{ rupees(p.price) }}</span>
                                </div>
                                <dl class="text-muted-foreground grid grid-cols-[auto_1fr] gap-x-3 gap-y-0.5 text-sm">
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
                                <div class="mt-auto flex items-center justify-between gap-2 pt-2">
                                    <span class="text-xs" [class.text-amber-700]="p.available <= 2">
                                        <svg [icon]="Truck" class="inline size-3.5" /> {{ p.available }}
                                        {{ p.available === 1 ? 'left' : 'in stock' }} · price before GST
                                    </span>
                                    <button ui-button size="sm" type="button" (click)="start(p)" [attr.data-test]="'buy-' + p.id">
                                        <svg [icon]="ShoppingBag" class="size-4" /> Buy now
                                    </button>
                                </div>
                            </div>
                        </li>
                    }
                </ul>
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
    protected readonly Truck = Truck;
    protected readonly LoaderCircle = LoaderCircle;
    protected readonly h = DIALOG_HEADER;
    protected readonly t = DIALOG_TITLE;
    protected readonly d = DIALOG_DESCRIPTION;
    protected r = route;
    protected inr = (paise: number) => formatInr(paise, true);
    /** Whole-rupee prices without ".00". */
    protected rupees = (paise: number) => formatInr(paise, paise % 100 !== 0);

    protected size = signal<string | null>(null);
    protected sizes = computed(() => [...new Set(this.props().pieces.map((p) => p.size))]);
    protected shown = computed(() => this.props().pieces.filter((p) => !this.size() || p.size === this.size()));
    protected breadcrumbs = computed(() => [
        { title: 'Ready to ship', href: route('portal.shop.index') },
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
