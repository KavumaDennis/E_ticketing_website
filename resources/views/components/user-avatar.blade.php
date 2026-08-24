@props([
    'user',
    'size' => 'size-10',
    'ringSize' => null,
    'imageSize' => null,
    'experiencesCount' => null,
    'unseenExperiencesCount' => null,
    'openViewer' => true,
])

@php
    if (!$user) {
        $totalCount = 0;
        $hasExperience = false;
    } else {
        $totalCount = (int) ($experiencesCount ?? ($user->active_experiences_count ?? ($user->has_active_experience ?? false ? 1 : 0)));
        $hasExperience = $totalCount > 0;
    }
    $unseenCount = (int) ($unseenExperiencesCount ?? $totalCount);
    if ($ringSize === null) {
        $parsedSize = preg_match('/(?:^|\s)(?:size|w)-(\d+(?:\.5)?)/', $size, $matches)
            ? ((float) $matches[1]) * 4
            : 40;
        $ringSize = (int) round($parsedSize + ($parsedSize >= 40 ? 0 : 6));
    }
    $ringSize = (int) $ringSize;
    $center = $ringSize / 2;
    $strokeWidth = $ringSize > 48 ? 3.5 : 2.5;
    $radius = $center - ($strokeWidth / 2) - 1;
    $innerSize = $imageSize ?? $size;
@endphp

@if($user)
    @if($hasExperience)
        <button type="button" @if($openViewer) onclick="openExperienceViewer({{ $user->id }})" @endif {{ $attributes->merge(['class' => 'relative flex items-center justify-center rounded-full shrink-0']) }} style="width: {{ $ringSize }}px; height: {{ $ringSize }}px;">
            <svg class="absolute inset-0 pointer-events-none" width="{{ $ringSize }}" height="{{ $ringSize }}" viewBox="0 0 {{ $ringSize }} {{ $ringSize }}">
                @if($totalCount === 1)
                    <circle cx="{{ $center }}" cy="{{ $center }}" r="{{ $radius }}" fill="none" stroke="{{ $unseenCount > 0 ? '#22c55e' : '#52525b' }}" stroke-width="{{ $strokeWidth }}" />
                @else
                    @php
                        $segmentAngle = 360 / $totalCount;
                        $gapDegrees = $totalCount > 12 ? 6 : 12;
                    @endphp
                    @for($i = 0; $i < $totalCount; $i++)
                        @php
                            $startAngleDeg = $i * $segmentAngle + $gapDegrees / 2 - 90;
                            $endAngleDeg = ($i + 1) * $segmentAngle - $gapDegrees / 2 - 90;
                            $x1 = $center + $radius * cos(deg2rad($startAngleDeg));
                            $y1 = $center + $radius * sin(deg2rad($startAngleDeg));
                            $x2 = $center + $radius * cos(deg2rad($endAngleDeg));
                            $y2 = $center + $radius * sin(deg2rad($endAngleDeg));
                            $isUnseen = $i >= ($totalCount - $unseenCount);
                        @endphp
                        <path d="M {{ $x1 }} {{ $y1 }} A {{ $radius }} {{ $radius }} 0 0 1 {{ $x2 }} {{ $y2 }}" fill="none" stroke="{{ $isUnseen ? '#22c55e' : '#52525b' }}" stroke-width="{{ $strokeWidth }}" stroke-linecap="round" />
                    @endfor
                @endif
            </svg>
            <span class="relative bg-black rounded-full flex items-center justify-center overflow-hidden">
                <img src="{{ $user->profile_photo_url }}" class="{{ $innerSize }} rounded-full border-2 border-black object-cover" alt="{{ $user->first_name }}">
            </span>
        </button>
    @else
        <img src="{{ $user->profile_photo_url }}" {{ $attributes->merge(['class' => $size . ' rounded-full object-cover shrink-0']) }} alt="{{ $user->first_name }}">
    @endif
@endif
