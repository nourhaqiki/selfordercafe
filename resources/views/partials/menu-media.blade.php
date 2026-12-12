@php
    $class = $class ?? 'w-full h-full object-cover';
    $controls = $controls ?? false;
    $loading = $loading ?? 'lazy';
@endphp

@if($menu->isVideo())
    <video
        src="{{ $menu->image_url }}"
        @if($controls) controls @else autoplay muted loop @endif
        playsinline
        preload="metadata"
        aria-label="{{ $menu->name }}"
        class="{{ $class }}"></video>
@elseif($menu->image_url)
    <img
        src="{{ $menu->image_url }}"
        alt="{{ $menu->name }}"
        loading="{{ $loading }}"
        decoding="async"
        class="{{ $class }}" />
@else
    <div class="w-full h-full flex items-center justify-center bg-stone-100 text-stone-400 text-[10px] font-bold">
        No Media
    </div>
@endif
