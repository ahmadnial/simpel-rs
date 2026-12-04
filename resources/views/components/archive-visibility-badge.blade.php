@props(['scope'])

@php
    [$label, $color] = match ($scope) {
        'terbatas' => ['Terbatas / Rahasia', 'red'],
        'unit' => ['Unit Terkait', 'yellow'],
        'internal' => ['Publik Internal RS', 'green'],
        default => ['Visibilitas belum tercatat', 'gray'],
    };
@endphp

<span class="badge badge-{{ $color }}">{{ $label }}</span>
