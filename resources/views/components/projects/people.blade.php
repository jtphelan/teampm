{{--
    A compact, overlapping stack of avatars. Callers pass only people the viewer may see; each is still rendered
    through <x-user-chip>, so anyone the viewer can't see stays masked, and only visible names reach the tooltip.

    Usage: <x-projects.people :people="$task->assignees" :viewer="$viewer" :limit="3" />
--}}
@props([
    'people',
    'viewer',
    'limit' => 5,
])

@php
    $shown = $people->take($limit);
    $hiddenCount = max(0, $people->count() - $shown->count());
@endphp

@if ($people->isNotEmpty())
    <flux:avatar.group {{ $attributes->class('items-center') }} data-people>
        @foreach ($shown as $person)
            @if ($viewer->canSee($person))
                <flux:tooltip :content="$person->name" wire:key="person-{{ $person->id }}">
                    <x-user-chip :user="$person" :viewer="$viewer" class="[&>span]:sr-only" />
                </flux:tooltip>
            @else
                <x-user-chip :user="$person" :viewer="$viewer" class="[&>span]:sr-only" wire:key="person-{{ $person->id }}" />
            @endif
        @endforeach

        @if ($hiddenCount > 0)
            <flux:avatar size="xs" circle>+{{ $hiddenCount }}</flux:avatar>
        @endif
    </flux:avatar.group>
@endif
