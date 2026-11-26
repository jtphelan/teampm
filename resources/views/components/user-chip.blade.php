{{--
    An avatar and name for a person. When the viewer may not see that person (User::canSee), it renders a generic
    chip instead: "Client" for client users and "Team" for everyone else. The real name, email and initials are
    never output, not even in a tooltip or attribute.

    Usage: <x-user-chip :user="$comment->author" :viewer="auth()->user()" />
--}}
@props([
    'user',
    'viewer' => null,
    'size' => 'xs',
])

@php
    $isVisible = $viewer instanceof App\Models\User && $viewer->canSee($user);
    $maskedLabel = $user->isClient() ? __('Client') : __('Team');
@endphp

<span {{ $attributes->class('inline-flex min-w-0 items-center gap-2') }} data-user-chip>
    @if ($isVisible)
        <flux:avatar :size="$size" circle :name="$user->name" :initials="$user->initials()" />
        <span class="truncate text-sm font-medium text-zinc-800 dark:text-white">{{ $user->name }}</span>
    @else
        <flux:avatar :size="$size" circle icon="user" />
        <span class="truncate text-sm font-medium text-zinc-500 dark:text-zinc-400" data-masked>{{ $maskedLabel }}</span>
    @endif
</span>
