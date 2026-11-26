{{--
    Labels a task side: Client (blue) or Subcontractor (amber).

    Usage: <x-side-badge :side="$comment->side" />
--}}
@props([
    'side',
])

@php
    $side = $side instanceof App\Enums\Side ? $side : App\Enums\Side::from($side);
@endphp

<flux:badge
    size="sm"
    :color="$side === App\Enums\Side::Client ? 'blue' : 'amber'"
    data-side="{{ $side->value }}"
    {{ $attributes }}
>{{ $side->label() }}</flux:badge>
