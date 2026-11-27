{{--
    Who may see a file or notebook, as a small badge: Client (blue), Subcontractor (amber), Both (zinc) or
    Admins only (red). Only render it for admins; clients and subcontractors never see audiences.

    Usage: <x-audience-badge :audience="$attachment->audience" />
--}}
@props([
    'audience',
])

@php
    $color = match ($audience) {
        App\Enums\AttachmentAudience::Client => 'blue',
        App\Enums\AttachmentAudience::Subcontractor => 'amber',
        App\Enums\AttachmentAudience::Both => 'zinc',
        App\Enums\AttachmentAudience::AdminsOnly => 'red',
    };
@endphp

<flux:badge size="sm" :color="$color" data-audience="{{ $audience->value }}" {{ $attributes }}>{{ $audience === App\Enums\AttachmentAudience::Both ? __('Both') : __($audience->label()) }}</flux:badge>
