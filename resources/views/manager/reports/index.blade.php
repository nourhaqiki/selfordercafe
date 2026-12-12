@extends('layouts.manager')

@section('title', 'Laporan Keuangan & Pendapatan - Kopi & Mie Nusantara')

@section('manager-content')
<div class="space-y-6">
    
    <!-- Top Action & Range Filter Bar -->
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
        <div>
            <h2 class="text-xl font-extrabold text-stone-900 tracking-tight">Laporan Keuangan & Pendapatan</h2>
            <p class="text-xs text-stone-500 mt-0.5">Analisis omzet penjualan terbayar dan rincian transaksi tervalidasi.</p>
        </div>

        <!-- Range Filter & Download Bar -->
        <div class="flex flex-col sm:flex-row sm:items-center gap-2">
            <div class="flex flex-wrap items-center gap-1.5 bg-white p-1.5 rounded-xl border border-stone-200 shadow-2xs">
                <a href="{{ route('manager.reports.index', ['range' => 'today']) }}" 
                   class="px-3.5 py-1.5 rounded-lg text-xs font-bold transition-colors {{ $range === 'today' ? 'bg-emerald-800 text-white shadow-xs' : 'text-stone-600 hover:bg-stone-100' }}">
                    Hari Ini
                </a>
                <a href="{{ route('manager.reports.index', ['range' => 'yesterday']) }}" 
                   class="px-3.5 py-1.5 rounded-lg text-xs font-bold transition-colors {{ $range === 'yesterday' ? 'bg-emerald-800 text-white shadow-xs' : 'text-stone-600 hover:bg-stone-100' }}">
                    Kemarin
                </a>
                <a href="{{ route('manager.reports.index', ['range' => 'week']) }}" 
                   class="px-3.5 py-1.5 rounded-lg text-xs font-bold transition-colors {{ $range === 'week' ? 'bg-emerald-800 text-white shadow-xs' : 'text-stone-600 hover:bg-stone-100' }}">
                    7 Hari Terakhir
                </a>
                <a href="{{ route('manager.reports.index', ['range' => 'month']) }}" 
                   class="px-3.5 py-1.5 rounded-lg text-xs font-bold transition-colors {{ $range === 'month' ? 'bg-emerald-800 text-white shadow-xs' : 'text-stone-600 hover:bg-stone-100' }}">
                    30 Hari Terakhir
                </a>
            </div>

            <div class="flex flex-wrap items-center gap-1.5">
                <button type="button" onclick="openDownloadModal('today', 'Laporan Harian (Hari Ini)')"
                        class="px-3 py-2 rounded-xl bg-stone-900 hover:bg-stone-800 text-white text-xs font-bold inline-flex items-center gap-1.5 shadow-xs cursor-pointer">
                    <span>Unduh Harian</span>
                </button>
                <button type="button" onclick="openDownloadModal('week', 'Laporan Mingguan (7 Hari)')"
                        class="px-3 py-2 rounded-xl bg-stone-900 hover:bg-stone-800 text-white text-xs font-bold inline-flex items-center gap-1.5 shadow-xs cursor-pointer">
                    <span>Unduh Mingguan</span>
                </button>
                <button type="button" onclick="openDownloadModal('month', 'Laporan Bulanan (30 Hari)')"
                        class="px-3 py-2 rounded-xl bg-emerald-700 hover:bg-emerald-800 text-white text-xs font-bold inline-flex items-center gap-1.5 shadow-xs cursor-pointer">
                    <span>Unduh Bulanan</span>
                </button>
            </div>
        </div>
    </div>

    @if($pastUnresolvedCount > 0)
        <div class="p-4 rounded-2xl bg-amber-50 border border-amber-300 text-amber-950 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
            <div class="text-xs font-bold">
                <span class="uppercase tracking-wider font-extrabold">Perhatian Rekap Harian:</span>
                <span class="ml-1">Terdapat {{ $pastUnresolvedCount }} pesanan dari hari sebelumnya yang belum terselesaikan.</span>
            </div>
            <a href="{{ route('manager.reports.index', ['range' => 'week']) }}" class="text-xs font-extrabold text-amber-900 underline shrink-0">
                Lihat 7 Hari Terakhir →
            </a>
        </div>
    @endif

    <!-- Summary Metrics -->
    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
        <!-- Total Revenue (Completed Only) -->
        <div class="p-5 bg-white rounded-2xl border border-stone-200 shadow-2xs">
            <span class="text-xs font-bold text-stone-500 uppercase tracking-wider block">Total Omzet Bersih</span>
            <span class="text-2xl font-black text-stone-900 tracking-tight mt-1 block">
                Rp {{ number_format($totalRevenue, 0, ',', '.') }}
            </span>
            <span class="text-xs text-emerald-700 font-semibold mt-1 block">{{ $totalTransactions }} transaksi sudah selesai</span>
        </div>

        <!-- Temporary / Unresolved Revenue -->
        <div class="p-5 bg-white rounded-2xl border {{ $pendingRevenue > 0 ? 'border-amber-300 bg-amber-50/40' : 'border-stone-200' }} shadow-2xs">
            <span class="text-xs font-bold text-amber-900 uppercase tracking-wider block">Omzet Pendapatan Sementara</span>
            <span class="text-2xl font-black text-amber-950 tracking-tight mt-1 block">
                Rp {{ number_format($pendingRevenue, 0, ',', '.') }}
            </span>
            <span class="text-xs text-amber-800 font-semibold mt-1 block">{{ $unresolvedCount }} belum selesai (belum masuk pendapatan)</span>
        </div>

        <!-- Average Ticket Size -->
        <div class="p-5 bg-white rounded-2xl border border-stone-200 shadow-2xs">
            <span class="text-xs font-bold text-stone-500 uppercase tracking-wider block">Rata-Rata Per Pesanan (AOV)</span>
            <span class="text-2xl font-black text-stone-900 tracking-tight mt-1 block">
                Rp {{ $totalTransactions > 0 ? number_format($totalRevenue / $totalTransactions, 0, ',', '.') : '0' }}
            </span>
            <span class="text-xs text-stone-400 mt-1 block">Rata-rata transaksi selesai</span>
        </div>

        <!-- Order Completion Status -->
        <div class="p-5 bg-white rounded-2xl border border-stone-200 shadow-2xs">
            <span class="text-xs font-bold text-stone-500 uppercase tracking-wider block">Penyelesaian Pesanan</span>
            <div class="mt-1.5 flex items-baseline gap-3">
                <span class="text-lg font-black text-emerald-800">{{ $completedCount }} Selesai</span>
                <span class="text-sm font-black {{ $unresolvedCount > 0 ? 'text-red-700' : 'text-stone-400' }}">
                    {{ $unresolvedCount }} Belum Selesai
                </span>
            </div>
            <span class="text-xs text-stone-500 mt-1 block">Rekap status pesanan periode ini</span>
        </div>
    </div>

    <!-- Payment & Product Sales Charts -->
    @include('partials.sales-charts', [
        'paymentBreakdown' => $paymentBreakdown,
        'productSales' => $productSales,
    ])

    <!-- Payment Methods Breakdown Cards -->
    <div class="bg-white rounded-2xl border border-stone-200 p-5 shadow-2xs space-y-4">
        <h3 class="text-sm font-bold text-stone-900 uppercase tracking-wider">Pecahan Berdasarkan Kanal Pembayaran</h3>

        <div class="grid grid-cols-1 sm:grid-cols-2 md:grid-cols-4 gap-3">
            @forelse($paymentBreakdown as $pb)
                @php
                    $percentage = $totalRevenue > 0 ? round(($pb->amount / $totalRevenue) * 100, 1) : 0;
                @endphp
                <div class="p-4 rounded-xl border border-stone-100 bg-stone-50/70 space-y-1">
                    <span class="text-[11px] font-bold text-stone-500 uppercase block">
                        {{ strtoupper($pb->payment_method) }}
                    </span>
                    <span class="text-lg font-black text-stone-900 block">
                        Rp {{ number_format($pb->amount, 0, ',', '.') }}
                    </span>
                    <div class="flex items-center justify-between text-xs text-stone-500 pt-1 border-t border-stone-200/50">
                        <span>{{ $pb->count }} Transaksi</span>
                        <span class="font-bold text-emerald-800">{{ $percentage }}%</span>
                    </div>
                </div>
            @empty
                <p class="text-xs text-stone-400 col-span-full py-4 text-center">Belum ada data pembayaran pada periode ini.</p>
            @endforelse
        </div>
    </div>

    <!-- Transactions Audit Table -->
    <div class="bg-white rounded-2xl border border-stone-200 shadow-2xs overflow-hidden">
        <div class="p-4 border-b border-stone-100 flex items-center justify-between">
            <h3 class="text-sm font-bold text-stone-900 uppercase tracking-wider">Log Riwayat Transaksi</h3>
            <span class="text-xs text-stone-500">{{ $orders->total() }} Data Ditemukan</span>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-left text-xs">
                <thead>
                    <tr class="bg-stone-50 text-stone-500 border-b border-stone-200 uppercase tracking-wider font-bold">
                        <th class="py-3 px-4">Waktu & Tanggal</th>
                        <th class="py-3 px-4">Kode Tiket</th>
                        <th class="py-3 px-4">Nomor Meja</th>
                        <th class="py-3 px-4">Pelanggan</th>
                        <th class="py-3 px-4">Kanal Bayar</th>
                        <th class="py-3 px-4">Status Penyelesaian</th>
                        <th class="py-3 px-4 text-right">Nominal Omzet</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-stone-100">
                    @forelse($orders as $ord)
                        @php
                            $isDone = $ord->status === \App\Models\Order::STATUS_COMPLETED;
                            $isCancelled = $ord->status === \App\Models\Order::STATUS_CANCELLED;
                        @endphp
                        <tr class="hover:bg-stone-50/50">
                            <td class="py-3 px-4 text-stone-500">
                                {{ $ord->created_at->format('d/m/Y H:i') }}
                            </td>
                            <td class="py-3 px-4 font-bold text-stone-900">{{ $ord->order_code }}</td>
                            <td class="py-3 px-4 font-extrabold text-emerald-800">Meja {{ $ord->table_number }}</td>
                            <td class="py-3 px-4 text-stone-700">{{ $ord->customer_name }}</td>
                            <td class="py-3 px-4">
                                <span class="px-2 py-0.5 rounded bg-stone-100 text-stone-800 font-semibold uppercase text-[10px]">
                                    {{ $ord->payment_method }}
                                </span>
                            </td>
                            <td class="py-3 px-4">
                                @if($isDone)
                                    <span class="px-2 py-0.5 rounded bg-emerald-100 text-emerald-900 font-bold text-[10px]">
                                        Sudah Terselesaikan
                                    </span>
                                @elseif($isCancelled)
                                    <span class="px-2 py-0.5 rounded bg-stone-200 text-stone-700 font-bold text-[10px]">
                                        Dibatalkan
                                    </span>
                                @else
                                    <span class="px-2 py-0.5 rounded bg-amber-100 text-amber-900 font-bold text-[10px]">
                                        Belum Terselesaikan ({{ $ord->status_label }}) &bull; Omzet Sementara
                                    </span>
                                @endif
                            </td>
                            <td class="py-3 px-4 font-black text-stone-900 text-right text-sm">
                                {{ $ord->formatted_total }}
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="p-8 text-center text-stone-400">
                                Tidak ada data pesanan pada rentang waktu ini.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="p-4 border-t border-stone-100">
            {{ $orders->links() }}
        </div>
    </div>

</div>

{{-- Download Format Pop-up Modal (.CSV or .XLSX) --}}
<div id="download-format-modal"
     class="hidden fixed inset-0 z-50 bg-stone-950/60 backdrop-blur-xs flex items-center justify-center p-4"
     role="dialog"
     aria-modal="true"
     aria-labelledby="download-modal-title">
    <div class="bg-white rounded-2xl border border-stone-200 shadow-2xl w-full max-w-sm overflow-hidden">
        <div class="px-5 py-4 bg-stone-900 text-white flex items-center justify-between">
            <div>
                <h3 id="download-modal-title" class="text-sm font-extrabold">Pilih Format File Laporan</h3>
                <p id="download-modal-period" class="text-[11px] text-emerald-400 font-semibold mt-0.5"></p>
            </div>
            <button type="button" onclick="closeDownloadModal()" aria-label="Tutup pop-up"
                    class="text-stone-400 hover:text-white p-1 rounded-lg cursor-pointer">
                <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>
            </button>
        </div>

        <div class="p-5 space-y-2.5">
            <a id="download-csv-link"
               href="{{ route('manager.reports.download', ['range' => $range, 'format' => 'csv'], false) }}"
               download
               onclick="setTimeout(closeDownloadModal, 250)"
               class="w-full p-3.5 rounded-xl border border-stone-200 hover:border-stone-900 bg-stone-50 hover:bg-stone-100 flex items-center justify-between transition-colors">
                <div>
                    <span class="block text-sm font-extrabold text-stone-900">Download Format .CSV</span>
                    <span class="block text-[11px] text-stone-500">Ringan, universal untuk semua aplikasi</span>
                </div>
                <span class="px-2.5 py-1 rounded-lg bg-stone-900 text-white text-[10px] font-black">.CSV</span>
            </a>

            <a id="download-xlsx-link"
               href="{{ route('manager.reports.download', ['range' => $range, 'format' => 'xlsx'], false) }}"
               download
               onclick="setTimeout(closeDownloadModal, 250)"
               class="w-full p-3.5 rounded-xl border border-emerald-200 hover:border-emerald-700 bg-emerald-50/70 hover:bg-emerald-100 flex items-center justify-between transition-colors">
                <div>
                    <span class="block text-sm font-extrabold text-emerald-950">Download Format .XLSX</span>
                    <span class="block text-[11px] text-emerald-700">Workbook Microsoft Excel rapi per kolom</span>
                </div>
                <span class="px-2.5 py-1 rounded-lg bg-emerald-700 text-white text-[10px] font-black">.XLSX</span>
            </a>

            <button type="button" onclick="closeDownloadModal()"
                    class="w-full mt-2 py-2.5 rounded-xl bg-stone-100 hover:bg-stone-200 text-stone-700 text-xs font-bold cursor-pointer">
                Batal
            </button>
        </div>
    </div>
</div>

@push('scripts')
<script>
    const downloadBaseUrl = window.location.pathname.replace(/\/+$/, '') + '/download';
    const downloadModal = document.getElementById('download-format-modal');

    window.openDownloadModal = function (range, label) {
        const periodEl = document.getElementById('download-modal-period');
        const csvLink = document.getElementById('download-csv-link');
        const xlsxLink = document.getElementById('download-xlsx-link');
        if (periodEl) periodEl.textContent = label;
        if (csvLink) csvLink.href = `${downloadBaseUrl}?range=${encodeURIComponent(range)}&format=csv`;
        if (xlsxLink) xlsxLink.href = `${downloadBaseUrl}?range=${encodeURIComponent(range)}&format=xlsx`;
        downloadModal?.classList.remove('hidden');
    };

    window.closeDownloadModal = function () {
        downloadModal?.classList.add('hidden');
    };

    downloadModal?.addEventListener('click', (e) => {
        if (e.target === downloadModal) window.closeDownloadModal();
    });

    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') window.closeDownloadModal();
    });
</script>
@endpush
@endsection

