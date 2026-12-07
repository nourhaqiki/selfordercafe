@php
    $orderAlerts = $orderAlerts ?? \App\Models\Order::overdueAlerts();
    $alertTargetBase = auth()->user()?->isManager()
        ? route('manager.cashier.monitor')
        : route('cashier.index');
@endphp

<style>
    @keyframes orderBellRing {
        0%, 100% { transform: rotate(0deg); }
        15% { transform: rotate(15deg); }
        30% { transform: rotate(-13deg); }
        45% { transform: rotate(10deg); }
        60% { transform: rotate(-8deg); }
        75% { transform: rotate(4deg); }
    }
    .order-bell-ring {
        transform-origin: top center;
        animation: orderBellRing 1.4s ease-in-out infinite;
    }
    @keyframes orderPopupSlideDown {
        from { opacity: 0; transform: translate(-50%, -16px); }
        to { opacity: 1; transform: translate(-50%, 0); }
    }
    .order-popup-slide {
        animation: orderPopupSlideDown 0.25s ease-out forwards;
    }
</style>

{{-- Top Pop-up Notification --}}
<div id="order-alerts-popup"
     class="fixed top-16 sm:top-20 left-1/2 -translate-x-1/2 z-50 w-[calc(100%-1.5rem)] max-w-xl order-popup-slide {{ empty($orderAlerts) ? 'hidden' : '' }}"
     role="alert"
     aria-live="polite">
    <div class="bg-stone-900 text-white rounded-2xl shadow-2xl border border-stone-700 overflow-hidden">
        <div class="px-4 py-2.5 bg-red-600 flex items-center justify-between gap-2">
            <div class="flex items-center gap-2 text-xs font-extrabold uppercase tracking-wider">
                <svg class="w-4 h-4 order-bell-ring shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M14.857 17.082a23.848 23.848 0 005.454-1.31A8.967 8.967 0 0118 9.75v-.7V9A6 6 0 006 9v.75a8.967 8.967 0 01-2.312 6.022c1.733.64 3.56 1.085 5.455 1.31m5.714 0a24.255 24.255 0 01-5.714 0m5.714 0a3 3 0 11-5.714 0"/>
                </svg>
                <span>Peringatan Pesanan (<span id="order-alerts-popup-count">{{ count($orderAlerts) }}</span>)</span>
            </div>
            <button type="button" id="order-alerts-popup-close" aria-label="Tutup pop-up notifikasi"
                    class="text-white/80 hover:text-white p-1 rounded-lg cursor-pointer">
                <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>
            </button>
        </div>
        <div id="order-alerts-popup-list" class="max-h-60 overflow-y-auto divide-y divide-stone-800">
            @foreach($orderAlerts as $alert)
                @php $isKitchen = $alert['type'] === 'undelivered_kitchen'; @endphp
                <a href="{{ $alertTargetBase }}?status={{ $alert['status'] }}&selected={{ $alert['id'] }}"
                   class="flex items-center justify-between gap-3 px-4 py-3 hover:bg-stone-800 transition-colors">
                    <div class="min-w-0">
                        <span class="block text-[10px] font-extrabold uppercase tracking-wider {{ $isKitchen ? 'text-red-400' : 'text-amber-400' }}">
                            {{ $alert['title'] }}
                        </span>
                        <span class="block text-xs font-semibold text-stone-100 mt-0.5">{{ $alert['message'] }}</span>
                    </div>
                    <span class="text-xs font-extrabold text-emerald-400 underline shrink-0">Lihat</span>
                </a>
            @endforeach
        </div>
    </div>
</div>

<script>
    (() => {
        const popup = document.getElementById('order-alerts-popup');
        const popupList = document.getElementById('order-alerts-popup-list');
        const popupCount = document.getElementById('order-alerts-popup-count');
        const popupClose = document.getElementById('order-alerts-popup-close');

        const bellBtn = document.getElementById('order-alerts-bell-btn');
        const bellIcon = document.getElementById('order-alerts-bell-icon');
        const badge = document.getElementById('order-alerts-badge');
        const dropdown = document.getElementById('order-alerts-dropdown');
        const dropdownCount = document.getElementById('order-alerts-dropdown-count');
        const dropdownList = document.getElementById('order-alerts-dropdown-list');
        const bellWrapper = document.getElementById('order-alerts-bell-wrapper');

        const alertsUrl = @json(route('cashier.orderAlerts'));
        const targetBase = @json($alertTargetBase);
        const dismissedKey = 'dismissed_order_alert_sig';

        let currentSig = @json(collect($orderAlerts)->map(fn($a) => $a['id'] . ':' . $a['type'])->implode(','));

        const buildItem = (alert, dark) => {
            const isKitchen = alert.type === 'undelivered_kitchen';
            const link = document.createElement('a');
            link.href = `${targetBase}?status=${encodeURIComponent(alert.status)}&selected=${encodeURIComponent(alert.id)}`;
            link.className = dark
                ? 'flex items-center justify-between gap-3 px-4 py-3 hover:bg-stone-800 transition-colors'
                : `block px-4 py-3 hover:bg-stone-50 transition-colors ${isKitchen ? 'bg-red-50/60' : 'bg-amber-50/60'}`;

            const body = document.createElement('div');
            body.className = 'min-w-0';

            const title = document.createElement('span');
            title.className = dark
                ? `block text-[10px] font-extrabold uppercase tracking-wider ${isKitchen ? 'text-red-400' : 'text-amber-400'}`
                : `block text-[10px] font-extrabold uppercase tracking-wider ${isKitchen ? 'text-red-700' : 'text-amber-800'}`;
            title.textContent = alert.title;

            const msg = document.createElement('span');
            msg.className = dark
                ? 'block text-xs font-semibold text-stone-100 mt-0.5'
                : 'block text-xs font-semibold text-stone-800 mt-0.5';
            msg.textContent = alert.message;

            body.append(title, msg);
            link.append(body);

            if (dark) {
                const action = document.createElement('span');
                action.className = 'text-xs font-extrabold text-emerald-400 underline shrink-0';
                action.textContent = 'Lihat';
                link.append(action);
            }

            return link;
        };

        const renderAll = (alerts) => {
            const count = alerts ? alerts.length : 0;
            const sig = count > 0 ? alerts.map((a) => `${a.id}:${a.type}`).join(',') : '';
            currentSig = sig;

            if (badge) {
                badge.textContent = String(count);
                badge.classList.toggle('hidden', count === 0);
            }
            if (bellIcon) {
                bellIcon.classList.toggle('order-bell-ring', count > 0);
            }
            if (bellBtn) {
                bellBtn.className = `relative min-h-[36px] sm:min-h-[40px] w-9 sm:w-10 rounded-xl border inline-flex items-center justify-center cursor-pointer transition-colors ${
                    count > 0
                        ? 'bg-amber-500/20 border-amber-400 text-amber-300 hover:bg-amber-500/30'
                        : 'bg-stone-800 border-stone-700 text-stone-300 hover:bg-stone-700 hover:text-white'
                }`;
            }

            if (dropdownCount) dropdownCount.textContent = String(count);
            if (dropdownList) {
                dropdownList.replaceChildren();
                if (count === 0) {
                    const empty = document.createElement('div');
                    empty.className = 'px-4 py-6 text-center text-xs text-stone-500 font-semibold';
                    empty.textContent = 'Tidak ada notifikasi keterlambatan saat ini.';
                    dropdownList.append(empty);
                } else {
                    alerts.forEach((a) => dropdownList.append(buildItem(a, false)));
                }
            }

            if (popup && popupList && popupCount) {
                popupCount.textContent = String(count);
                popupList.replaceChildren();
                if (count === 0) {
                    popup.classList.add('hidden');
                    sessionStorage.removeItem(dismissedKey);
                } else {
                    alerts.forEach((a) => popupList.append(buildItem(a, true)));
                    const dismissedSig = sessionStorage.getItem(dismissedKey);
                    popup.classList.toggle('hidden', dismissedSig === sig);
                }
            }
        };

        if (popup && currentSig && sessionStorage.getItem(dismissedKey) === currentSig) {
            popup.classList.add('hidden');
        }

        popupClose?.addEventListener('click', () => {
            if (currentSig) sessionStorage.setItem(dismissedKey, currentSig);
            popup?.classList.add('hidden');
        });

        bellBtn?.addEventListener('click', (e) => {
            e.stopPropagation();
            const isHidden = dropdown?.classList.toggle('hidden');
            bellBtn.setAttribute('aria-expanded', String(!isHidden));
        });

        document.addEventListener('click', (e) => {
            if (dropdown && !dropdown.classList.contains('hidden') && !bellWrapper?.contains(e.target)) {
                dropdown.classList.add('hidden');
                bellBtn?.setAttribute('aria-expanded', 'false');
            }
        });

        setInterval(() => {
            fetch(alertsUrl, { headers: { 'Accept': 'application/json' } })
                .then((res) => (res.ok ? res.json() : null))
                .then((data) => {
                    if (data && Array.isArray(data.alerts)) {
                        renderAll(data.alerts);
                    }
                })
                .catch(() => {});
        }, 15000);
    })();
</script>
