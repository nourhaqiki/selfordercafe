@php
    $currentUrl = old('image_url', $menu?->image_url ?? ($defaultUrl ?? ''));
    $isVideo = isset($menu) && $menu?->isVideo();
@endphp

<div class="space-y-3 p-4 rounded-xl bg-stone-50/80 border border-stone-200">
    <div>
        <label for="media_file" class="block text-xs font-bold text-stone-700 uppercase mb-1">Upload Foto atau Video Menu</label>
        <input
            type="file"
            name="media_file"
            id="media_file"
            accept="image/jpeg,image/png,image/webp,image/gif,video/mp4,video/webm,video/quicktime"
            class="w-full text-xs text-stone-700 file:mr-3 file:py-2 file:px-3.5 file:rounded-lg file:border-0 file:text-xs file:font-bold file:bg-emerald-700 file:text-white hover:file:bg-emerald-800 cursor-pointer" />
        <p class="text-[11px] text-stone-400 mt-1">Format: JPG, PNG, WebP, GIF, MP4, WebM, MOV (Maks. 20 MB).</p>
        @error('media_file')
            <p class="text-xs text-red-600 font-semibold mt-1">{{ $message }}</p>
        @enderror
    </div>

    <div id="menu-media-preview" class="{{ $currentUrl ? '' : 'hidden' }}">
        <span class="block text-[10px] font-bold text-stone-500 uppercase mb-1">Preview Media</span>
        <img id="menu-preview-img"
             src="{{ !$isVideo ? $currentUrl : '' }}"
             alt="Preview foto menu"
             class="w-36 h-28 rounded-xl object-cover border border-stone-200 bg-white {{ (!$isVideo && $currentUrl) ? '' : 'hidden' }}" />
        <video id="menu-preview-video"
               src="{{ $isVideo ? $currentUrl : '' }}"
               controls
               muted
               playsinline
               class="w-48 h-28 rounded-xl object-cover border border-stone-200 bg-black {{ ($isVideo && $currentUrl) ? '' : 'hidden' }}"></video>
    </div>

    <div>
        <label for="image_url" class="block text-xs font-bold text-stone-700 uppercase mb-1">Atau URL Foto / Video (Opsional)</label>
        <input
            type="text"
            name="image_url"
            id="image_url"
            value="{{ $currentUrl }}"
            placeholder="https://... atau biarkan kosong jika upload file"
            class="w-full px-3.5 py-2 bg-white border border-stone-200 rounded-lg text-xs text-stone-900 focus:outline-none focus:ring-2 focus:ring-emerald-700" />
    </div>
</div>

<script>
    (() => {
        const input = document.getElementById('media_file');
        const wrap = document.getElementById('menu-media-preview');
        const img = document.getElementById('menu-preview-img');
        const vid = document.getElementById('menu-preview-video');
        if (!input || !wrap || !img || !vid) return;

        input.addEventListener('change', () => {
            const file = input.files && input.files[0];
            if (!file) return;
            const url = URL.createObjectURL(file);
            wrap.classList.remove('hidden');
            if (file.type.startsWith('video/')) {
                img.classList.add('hidden');
                vid.src = url;
                vid.classList.remove('hidden');
            } else {
                vid.classList.add('hidden');
                img.src = url;
                img.classList.remove('hidden');
            }
        });
    })();
</script>
