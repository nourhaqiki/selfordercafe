@php
    $payColors = [
        'qris' => '#10b981',
        'cash' => '#f59e0b',
        'transfer' => '#3b82f6',
        'debit' => '#8b5cf6',
    ];
    $barColors = ['#10b981', '#3b82f6', '#f59e0b', '#ec4899', '#8b5cf6', '#06b6d4', '#f97316', '#84cc16'];
    $payTotal = (float) $paymentBreakdown->sum('amount');
    $circumference = 389.56;
    $offset = 0.0;
    $maxProductSales = max(1.0, (float) ($productSales->max('total_sales') ?? 1));
@endphp

<div class="grid grid-cols-1 lg:grid-cols-12 gap-4 sm:gap-6">
    {{-- Payment Methods Donut Chart --}}
    <section class="lg:col-span-5 bg-white rounded-2xl border border-stone-200 p-5 shadow-2xs space-y-4" aria-label="Grafik Pembayaran">
        <div class="flex items-center justify-between gap-2">
            <div>
                <h3 class="text-sm font-bold text-stone-900 uppercase tracking-wider">Grafik Pembayaran</h3>
                <p class="text-xs text-stone-500 mt-0.5">Proporsi omzet per metode bayar</p>
            </div>
            <span class="px-2.5 py-1 rounded-full bg-emerald-50 text-emerald-800 text-[11px] font-bold border border-emerald-200">
                {{ $paymentBreakdown->sum('count') }} Transaksi
            </span>
        </div>

        @if($payTotal > 0)
            <div class="flex flex-col sm:flex-row items-center gap-5 pt-1">
                <div class="relative w-40 h-40 shrink-0">
                    <svg viewBox="0 0 160 160" class="w-full h-full" role="img" aria-label="Diagram donat metode pembayaran">
                        <circle cx="80" cy="80" r="62" fill="none" stroke="#f5f5f4" stroke-width="20"/>
                        @foreach($paymentBreakdown as $idx => $pb)
                            @php
                                $ratio = ((float) $pb->amount) / $payTotal;
                                $arc = round($ratio * $circumference, 2);
                                $color = $payColors[strtolower($pb->payment_method)] ?? $barColors[$idx % count($barColors)];
                            @endphp
                            <circle cx="80" cy="80" r="62"
                                    fill="none"
                                    stroke="{{ $color }}"
                                    stroke-width="20"
                                    stroke-dasharray="{{ $arc }} {{ $circumference }}"
                                    stroke-dashoffset="{{ -$offset }}"
                                    transform="rotate(-90 80 80)" />
                            @php $offset += $arc; @endphp
                        @endforeach
                    </svg>
                    <div class="absolute inset-0 flex flex-col items-center justify-center text-center pointer-events-none px-4">
                        <span class="text-[10px] font-bold uppercase text-stone-400">Total</span>
                        <span class="text-xs font-black text-stone-900 tabular-nums leading-tight">
                            Rp {{ number_format($payTotal, 0, ',', '.') }}
                        </span>
                    </div>
                </div>

                <div class="flex-1 w-full space-y-2.5">
                    @foreach($paymentBreakdown as $idx => $pb)
                        @php
                            $pct = round((((float) $pb->amount) / $payTotal) * 100, 1);
                            $color = $payColors[strtolower($pb->payment_method)] ?? $barColors[$idx % count($barColors)];
                        @endphp
                        <div class="flex items-center justify-between gap-2 text-xs">
                            <div class="flex items-center gap-2 min-w-0">
                                <span class="w-3 h-3 rounded-full shrink-0" style="background-color: {{ $color }}"></span>
                                <span class="font-bold text-stone-800 uppercase truncate">{{ $pb->payment_method }}</span>
                                <span class="text-[11px] text-stone-400">({{ $pb->count }}x)</span>
                            </div>
                            <div class="text-right shrink-0 tabular-nums">
                                <span class="font-extrabold text-stone-900">Rp {{ number_format($pb->amount, 0, ',', '.') }}</span>
                                <span class="ml-1 text-[11px] font-bold text-stone-500">{{ $pct }}%</span>
                            </div>
                        </div>
                    @endforeach
                </div>
            </div>
        @else
            <p class="text-xs text-stone-400 py-10 text-center">Belum ada data pembayaran untuk ditampilkan.</p>
        @endif
    </section>

    {{-- Product Sales Bar Chart --}}
    <section class="lg:col-span-7 bg-white rounded-2xl border border-stone-200 p-5 shadow-2xs space-y-4" aria-label="Grafik Penjualan Produk">
        <div class="flex items-center justify-between gap-2">
            <div>
                <h3 class="text-sm font-bold text-stone-900 uppercase tracking-wider">Grafik Penjualan Produk</h3>
                <p class="text-xs text-stone-500 mt-0.5">Performa penjualan dan omzet tiap menu</p>
            </div>
            <span class="px-2.5 py-1 rounded-full bg-blue-50 text-blue-800 text-[11px] font-bold border border-blue-200">
                Top {{ $productSales->count() }} Produk
            </span>
        </div>

        @if($productSales->isNotEmpty())
            <div class="space-y-3">
                @foreach($productSales as $idx => $prod)
                    @php
                        $barPct = max(6, round((((float) $prod->total_sales) / $maxProductSales) * 100, 1));
                        $color = $barColors[$idx % count($barColors)];
                    @endphp
                    <div class="space-y-1">
                        <div class="flex items-center justify-between gap-2 text-xs">
                            <span class="font-bold text-stone-800 truncate">{{ $prod->menu_name }}</span>
                            <span class="shrink-0 tabular-nums text-stone-600">
                                <strong class="text-stone-900">{{ $prod->total_qty }} porsi</strong>
                                &bull; Rp {{ number_format($prod->total_sales, 0, ',', '.') }}
                            </span>
                        </div>
                        <div class="w-full h-3 rounded-full bg-stone-100 overflow-hidden">
                            <div class="h-full rounded-full transition-all duration-300"
                                 style="width: {{ $barPct }}%; background-color: {{ $color }}"></div>
                        </div>
                    </div>
                @endforeach
            </div>
        @else
            <p class="text-xs text-stone-400 py-10 text-center">Belum ada data penjualan produk untuk ditampilkan.</p>
        @endif
    </section>
</div>
