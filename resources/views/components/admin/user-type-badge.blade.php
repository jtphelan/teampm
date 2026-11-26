{{--
    Labels a user type: Admin (violet), Client (blue) or Subcontractor (amber), matching the side badge colors.

    Usage: <x-admin.user-type-badge :type="$user->type" />
--}}
@props([
    'type',
])

@php
    $type = $type instanceof App\Enums\UserType ? $type : App\Enums\UserType::from($type);

    $color = match ($type) {
        App\Enums\UserType::Admin => 'violet',
        App\Enums\UserType::Client => 'blue',
        App\Enums\UserType::Subcontractor => 'amber',
    };
@endphp

<flux:badge size="sm" :color="$color" data-user-type="{{ $type->value }}" {{ $attributes }}>{{ $type->label() }}</flux:badge>
