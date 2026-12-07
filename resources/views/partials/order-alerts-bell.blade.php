@php
    $bellAlerts = $orderAlerts ?? \App\Models\Order::overdueAlerts();
    $bellCount = count($bellAlerts);
    $bellTargetBase = auth()->user()?->isManager()
        ? route('manager.cashier.monitor')
        : route('cashier.index');
@endphp

<div class="relative" id="order-alerts-bell-wrapper">
    <button
        type="button"
        id="order-alerts-bell-btn"
        aria-label="Lihat semua notifikasi pesanan"
        aria-expanded="false"
        class="relative min-h-[36px] sm:min-h-[40px] w-9 sm:w-10 rounded-xl border inline-flex items-center justify-center cursor-pointer transition-colors {{ $bellCount > 0 ? 'bg-amber-500/20 border-amber-400 text-amber-300 hover:bg-amber-500/30' : 'bg-stone-800 border-stone-700 text-stone-300 hover:bg-stone-700 hover:text-white' }}">
        <svg id="order-alerts-bell-icon" class="w-5 h-5 {{ $bellCount > 0 ? 'order-bell-ring' : '' }}" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true">
            <path stroke-linecap="round" stroke-linejoin="round" d="M14.857 17.082a23.848 23.848 0 005.454-1.31A8.967 8.967 0 0118 9.75v-.7V9A6 6 0 006 9v.75a8.967 8.967 0 01-2.312 6.022c1.733.64 3.56 1.085 5.455 1.31m5.714 0a24.255 24.255 0 01-5.714 0m5.714 0a3 3 0 11-5.714 0"/>
        </svg>
        <span id="order-alerts-badge"
              class="absolute -top-1.5 -right-1.5 min-w-[18px] h-[18px] px-1 rounded-full bg-red-600 text-white text-[10px] font-black leading-none flex items-center justify-center ring-2 ring-stone-900 {{ $bellCount > 0 ? '' : 'hidden' }}">
            {{ $bellCount }}
        </span>
    </button>

    {{-- Dropdown: All Notifications --}}
    <div id="order-alerts-dropdown"
         class="hidden absolute right-0 mt-2 w-80 sm:w-96 bg-white text-stone-900 rounded-2xl shadow-xl border border-stone-200 overflow-hidden z-50">
        <div class="px-4 py-3 bg-stone-900 text-white flex items-center justify-between">
            <span class="text-xs font-extrabold uppercase tracking-wider">Semua Notifikasi</span>
            <span id="order-alerts-dropdown-count" class="px-2 py-0.5 rounded-full bg-red-600 text-white text-[10px] font-black">{{ $bellCount }}</span>
        </div>
        <div id="order-alerts-dropdown-list" class="max-h-80 overflow-y-auto divide-y divide-stone-100">
            @forelse($bellAlerts as $alert)
                @php $isKitchen = $alert['type'] === 'undelivered_kitchen'; @endphp
                <a href="{{ $bellTargetBase }}?status={{ $alert['status'] }}&selected={{ $alert['id'] }}"
                   class="block px-4 py-3 hover:bg-stone-50 transition-colors {{ $isKitchen ? 'bg-red-50/60' : 'bg-amber-50/60' }}">
                    <span class="block text-[10px] font-extrabold uppercase tracking-wider {{ $isKitchen ? 'text-red-700' : 'text-amber-800' }}">
                        {{ $alert['title'] }}
                    </span>
                    <span class="block text-xs font-semibold text-stone-800 mt-0.5">{{ $alert['message'] }}</span>
                </a>
            @empty
                <div class="px-4 py-6 text-center text-xs text-stone-500 font-semibold">
                    Tidak ada notifikasi keterlambatan saat ini.
                </div>
            @endforelse
        </div>
    </div>
</div>
