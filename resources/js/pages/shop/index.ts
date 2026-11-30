import { InertiaHead } from '@/inertia/head';
import { InertiaLink } from '@/inertia/link';
import { pageProps } from '@/inertia/page';
import { AppLayout } from '@/layouts/app-layout';
import { formatInr } from '@/lib/units';
import { Icon } from '@/ui/icon';
import { UI } from '@/ui/primitives';
import { ChangeDetectionStrategy, Component, computed, signal } from '@angular/core';
import { Truck } from 'lucide';

interface Painting {
    id: number;
    title: string;
    artist: string | null;
    image: string | null;
    from_price: number;
    options: number;
    categories: string[];
}

/** "Ready to ship": paintings with finished pieces in stock. */
@Component({
    imports: [InertiaHead, InertiaLink, AppLayout, Icon, UI],
    changeDetection: ChangeDetectionStrategy.OnPush,
    template: `
        <app-layout [breadcrumbs]="[{ title: 'Ready to ship', href: r('portal.shop.index') }]">
            <inertia-head title="Ready to ship" />
            <div class="mx-auto w-full max-w-6xl space-y-6 p-4 md:p-6">
                <div>
                    <h1 class="text-2xl font-semibold tracking-tight">Ready to ship</h1>
                    <p class="text-muted-foreground text-sm">Finished, framed pieces in stock. Choose one, place your order, and we dispatch it.</p>
                </div>

                @if (props().categories.length > 1) {
                    <select
                        ui-select
                        class="max-w-xs"
                        aria-label="Filter by category"
                        (change)="category.set($any($event.target).value)"
                        data-test="category-filter"
                    >
                        <option value="">All categories</option>
                        @for (c of props().categories; track c) {
                            <option [value]="c" [selected]="category() === c">{{ c.includes(' › ') ? '  ↳ ' + c.split(' › ')[1] : c }}</option>
                        }
                    </select>
                }

                @if (props().paintings.length === 0) {
                    <div class="flex flex-col items-center gap-3 rounded-xl border border-dashed p-12 text-center">
                        <svg [icon]="Truck" class="text-muted-foreground size-10" />
                        <div class="font-medium">Nothing ready to ship right now</div>
                        <p class="text-muted-foreground max-w-sm text-sm">Start an enquiry and we will make one for you.</p>
                    </div>
                } @else {
                    <ul class="grid grid-cols-2 gap-4 sm:grid-cols-3 lg:grid-cols-4" data-test="shop-grid">
                        @for (p of shown(); track p.id) {
                            <li>
                                <a
                                    [link]="r('portal.shop.show', p.id)"
                                    class="group block overflow-hidden rounded-xl border transition hover:shadow-md"
                                >
                                    <div class="bg-muted aspect-square overflow-hidden">
                                        @if (p.image) {
                                            <img
                                                [src]="p.image"
                                                [alt]="p.title"
                                                class="size-full object-contain transition group-hover:scale-[1.02]"
                                            />
                                        }
                                    </div>
                                    <div class="space-y-0.5 p-3">
                                        <div class="truncate font-medium">{{ p.title }}</div>
                                        @if (p.artist) {
                                            <div class="text-muted-foreground truncate text-xs">{{ p.artist }}</div>
                                        }
                                        <div class="pt-1 text-sm">
                                            from <span class="font-semibold tabular-nums">{{ inr(p.from_price) }}</span>
                                            <span class="text-muted-foreground text-xs">
                                                · {{ p.options }} {{ p.options === 1 ? 'option' : 'options' }}</span
                                            >
                                        </div>
                                    </div>
                                </a>
                            </li>
                        }
                    </ul>
                }
            </div>
        </app-layout>
    `,
})
export default class ShopIndex {
    protected props = pageProps<{ paintings: Painting[]; categories: string[] }>();
    protected category = signal('');
    protected shown = computed(() => this.props().paintings.filter((p) => !this.category() || p.categories.includes(this.category())));
    protected readonly Truck = Truck;
    protected r = route;
    protected inr = (paise: number) => formatInr(paise);
}
