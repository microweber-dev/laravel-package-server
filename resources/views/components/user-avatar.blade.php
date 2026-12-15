@props(['user', 'size' => 32])

{{-- The user's photo, or their initials centered in a circle when there is no photo or it does not load. --}}
@php
    $name = trim((string) ($user->name ?? ''));
    $initials = collect(preg_split('/\s+/u', $name))
        ->filter()
        ->map(fn ($word) => mb_strtoupper(mb_substr($word, 0, 1)))
        ->take(2)
        ->implode('') ?: '?';
    $hasPhoto = !empty($user->profile_photo_path);
    $circle = "width: {$size}px; height: {$size}px; font-size: " . max(10, (int) round($size * 0.4)) . "px; line-height: 1;";
@endphp

<span {{ $attributes->merge(['class' => 'd-inline-block align-middle']) }} title="{{ $name }}">
    @if ($hasPhoto)
        <img class="rounded-circle" style="width: {{ $size }}px; height: {{ $size }}px; object-fit: cover;"
             src="{{ $user->profile_photo_url }}" alt="{{ $name }}"
             onerror="this.style.display='none'; this.nextElementSibling.style.display='inline-flex';">
    @endif
    <span class="rounded-circle bg-secondary text-white fw-semibold align-items-center justify-content-center"
          style="{{ $circle }} display: {{ $hasPhoto ? 'none' : 'inline-flex' }};">{{ $initials }}</span>
</span>
