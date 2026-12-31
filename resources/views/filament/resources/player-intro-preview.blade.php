@if ($url)
    <div x-data="{ failed: false }">
        <video x-show="! failed" x-on:error="failed = true" src="{{ $url }}" class="w-full rounded-lg bg-black" style="aspect-ratio: 16 / 9" controls autoplay playsinline></video>
        <p x-show="failed" x-cloak class="text-sm text-danger-600">
            This video could not be loaded. <a href="{{ $url }}" target="_blank" rel="noopener" class="underline">Open its address</a>
        </p>
    </div>
@else
    <p class="text-sm text-danger-600">This video has no address yet. For a ready-made intro, check that FRONTEND_URL is set on the server.</p>
@endif
