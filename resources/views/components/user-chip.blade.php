{{--
    An avatar and name for a person. When the viewer may not see that person (User::canSee), it renders a generic
    chip instead: "Client" for client users and "Team" for everyone else. The real name, email, initials and photo are
    never output, not even in a tooltip or attribute.

    With :card="true", hovering or clicking a visible person's name opens their mini profile (<x-user-card>). Masked
    chips never get one.

    Usage: <x-user-chip :user="$comment->author" :viewer="auth()->user()" :card="true" />
--}}
@props([
    'user',
    'viewer' => null,
    'size' => 'xs',
    'card' => false,
])

@php
    $isVisible = $viewer instanceof App\Models\User && $viewer->canSee($user);
    $maskedLabel = $user->isClient() ? __('Client') : __('Team');
@endphp

@if ($isVisible && $card)
    <flux:dropdown hover position="bottom" align="start" {{ $attributes->class('inline-flex min-w-0') }}>
        <button
            type="button"
            class="group inline-flex min-w-0 cursor-pointer items-center gap-2 rounded-md text-start focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-accent"
            aria-label="{{ __('Profile of :name', ['name' => $user->name]) }}"
            data-user-chip
        >
            <flux:avatar :size="$size" circle :name="$user->name" :initials="$user->initials()" :src="$user->avatarUrl()" />
            <span class="truncate text-sm font-medium text-zinc-800 group-hover:underline dark:text-white">{{ $user->name }}</span>
        </button>

        <flux:popover class="rounded-xl shadow-xl">
            <x-user-card :user="$user" :viewer="$viewer" />
        </flux:popover>
    </flux:dropdown>
@else
    <span {{ $attributes->class('inline-flex min-w-0 items-center gap-2') }} data-user-chip>
        @if ($isVisible)
            <flux:avatar :size="$size" circle :name="$user->name" :initials="$user->initials()" :src="$user->avatarUrl()" />
            <span class="truncate text-sm font-medium text-zinc-800 dark:text-white">{{ $user->name }}</span>
        @else
            <flux:avatar :size="$size" circle icon="user" />
            <span class="truncate text-sm font-medium text-zinc-500 dark:text-zinc-400" data-masked>{{ $maskedLabel }}</span>
        @endif
    </span>
@endif
