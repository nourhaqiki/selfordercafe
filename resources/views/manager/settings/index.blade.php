@extends('layouts.manager')

@section('title', 'Pengaturan Cafe - Kopi & Mie Nusantara')

@section('manager-content')
<div class="max-w-3xl mx-auto space-y-6">

    <div>
        <h2 class="text-xl font-extrabold text-stone-900 tracking-tight">Pengaturan Cafe &amp; Operasional</h2>
        <p class="text-xs text-stone-500 mt-0.5">Kelola identitas cafe, akses WiFi pelanggan, durasi pengosongan meja, dan status pemesanan.</p>
    </div>

    <form action="{{ route('manager.settings.update') }}" method="POST" class="space-y-5">
        @csrf

        <div class="p-5 sm:p-6 bg-white rounded-2xl border border-stone-200 shadow-2xs space-y-4">
            <h3 class="text-sm font-bold text-stone-900 uppercase tracking-wider border-b border-stone-100 pb-2.5">Identitas &amp; WiFi Cafe</h3>

            <div>
                <label for="cafe_name" class="block text-xs font-bold text-stone-700 uppercase mb-1">Nama Cafe *</label>
                <input type="text" name="cafe_name" id="cafe_name" value="{{ old('cafe_name', $settings['cafe_name']) }}" required
                       class="w-full px-3.5 py-2.5 bg-stone-50 border border-stone-200 rounded-lg text-sm text-stone-900 font-semibold focus:outline-none focus:ring-2 focus:ring-emerald-700" />
                @error('cafe_name')<p class="text-xs text-red-600 mt-1">{{ $message }}</p>@enderror
            </div>

            <div>
                <label for="store_address" class="block text-xs font-bold text-stone-700 uppercase mb-1">Alamat Cafe</label>
                <input type="text" name="store_address" id="store_address" value="{{ old('store_address', $settings['store_address']) }}"
                       class="w-full px-3.5 py-2.5 bg-stone-50 border border-stone-200 rounded-lg text-sm text-stone-900 focus:outline-none focus:ring-2 focus:ring-emerald-700" />
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                    <label for="wifi_ssid" class="block text-xs font-bold text-stone-700 uppercase mb-1">Nama WiFi (SSID)</label>
                    <input type="text" name="wifi_ssid" id="wifi_ssid" value="{{ old('wifi_ssid', $settings['wifi_ssid']) }}"
                           class="w-full px-3.5 py-2.5 bg-stone-50 border border-stone-200 rounded-lg text-sm text-stone-900 focus:outline-none focus:ring-2 focus:ring-emerald-700" />
                </div>
                <div>
                    <label for="wifi_pass" class="block text-xs font-bold text-stone-700 uppercase mb-1">Password WiFi</label>
                    <input type="text" name="wifi_pass" id="wifi_pass" value="{{ old('wifi_pass', $settings['wifi_pass']) }}"
                           class="w-full px-3.5 py-2.5 bg-stone-50 border border-stone-200 rounded-lg text-sm text-stone-900 focus:outline-none focus:ring-2 focus:ring-emerald-700" />
                </div>
            </div>
        </div>

        <div class="p-5 sm:p-6 bg-white rounded-2xl border border-stone-200 shadow-2xs space-y-4">
            <h3 class="text-sm font-bold text-stone-900 uppercase tracking-wider border-b border-stone-100 pb-2.5">Operasional Meja &amp; Pemesanan</h3>

            <div>
                <label for="table_clear_minutes" class="block text-xs font-bold text-stone-700 uppercase mb-1">Waktu Pengosongan Meja Otomatis (Menit) *</label>
                <input type="number" name="table_clear_minutes" id="table_clear_minutes" min="1" max="300"
                       value="{{ old('table_clear_minutes', $settings['table_clear_minutes']) }}" required
                       class="w-36 px-3.5 py-2.5 bg-stone-50 border border-stone-200 rounded-lg text-sm font-bold text-stone-900 focus:outline-none focus:ring-2 focus:ring-emerald-700" />
                <p class="text-[11px] text-stone-500 mt-1">Meja otomatis kosong setelah makanan selesai disajikan melewati durasi menit ini.</p>
            </div>

            <label class="flex items-center gap-2.5 cursor-pointer pt-1">
                <input type="checkbox" name="is_order_paused" value="1"
                       {{ old('is_order_paused', $settings['is_order_paused']) ? 'checked' : '' }}
                       class="w-4 h-4 text-emerald-700 rounded border-stone-300">
                <span class="text-xs font-bold text-stone-800">Jeda Pemesanan Pelanggan Sementara (Pause Order)</span>
            </label>
        </div>

        <div class="flex justify-end">
            <button type="submit" class="min-h-[44px] px-6 py-2.5 rounded-xl bg-emerald-700 hover:bg-emerald-800 text-white text-xs font-extrabold tracking-wide shadow-xs cursor-pointer">
                Simpan Pengaturan
            </button>
        </div>
    </form>

</div>
@endsection
