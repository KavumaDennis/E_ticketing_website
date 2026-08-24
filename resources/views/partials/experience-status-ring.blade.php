@props([
    'src',
    'alt' => 'Profile photo',
    'hasExperiences' => false,
    'size' => 'size-12',
    'imageClass' => '',
])

<span {{ $attributes->merge(['class' => 'relative inline-flex shrink-0 items-center justify-center rounded-full']) }}>
    @if ($hasExperiences)
        <span class="absolute inset-0 rounded-full bg-[conic-gradient(from_180deg,#f59e0b,#22c55e,#14b8a6,#f59e0b)] p-[2px]"></span>
        <span class="relative rounded-full bg-black p-[3px]">
            <img src="{{ $src }}" class="{{ $size }} rounded-full object-cover {{ $imageClass }}" alt="{{ $alt }}">
        </span>
    @else
        <img src="{{ $src }}" class="{{ $size }} rounded-full object-cover border border-orange-400/70 {{ $imageClass }}" alt="{{ $alt }}">
    @endif
</span>
