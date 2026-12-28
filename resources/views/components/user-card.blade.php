{{--
    A person's mini profile: their photo, name, company (clients) or role (everyone else), and how to reach them. A
    subcontractor's company (the firm they work through) is added only for admin viewers.
    Contact details are left out for deactivated people.

    Only render this for a person the viewer may see (User::canSee). <x-user-chip :card="true"> does that check and
    shows this card in a hover popover; it never renders for a masked person.

    Usage: <x-user-card :user="$comment->author" :viewer="auth()->user()" />
--}}
@props([
    'user',
    'viewer' => null,
])

@php
    $isActive = $user->isActive();
    $affiliation = match (true) {
        $user->isClient() => $user->company?->name,
        $user->isSubcontractor() && $user->company !== null && $viewer?->isAdmin() => $user->type->label().' · '.$user->company->name,
        default => $user->type->label(),
    };
    $phones = array_filter([
        ['label' => __('Work'), 'icon' => 'phone', 'number' => $user->work_phone],
        ['label' => __('Mobile'), 'icon' => 'device-phone-mobile', 'number' => $user->mobile_phone],
    ], fn (array $phone): bool => filled($phone['number']));
@endphp

<div {{ $attributes->class('w-64 space-y-3') }} data-test="user-card">
    <div class="flex items-center gap-3">
        <flux:avatar size="lg" circle :name="$user->name" :initials="$user->initials()" :src="$user->avatarUrl()" />

        <div class="min-w-0">
            <flux:heading class="truncate">{{ $user->name }}</flux:heading>

            @if (filled($affiliation))
                <flux:text size="sm" class="truncate">{{ $affiliation }}</flux:text>
            @endif

            @unless ($isActive)
                <flux:badge size="sm" color="zinc" class="mt-1">{{ __('Deactivated') }}</flux:badge>
            @endunless
        </div>
    </div>

    @if ($isActive)
        <flux:separator variant="subtle" />

        <dl class="space-y-2 text-sm">
            <div class="flex items-center gap-2">
                <dt><flux:icon.envelope variant="micro" class="text-zinc-400" /><span class="sr-only">{{ __('Email') }}</span></dt>
                <dd class="min-w-0 truncate"><flux:link href="mailto:{{ $user->email }}" variant="subtle">{{ $user->email }}</flux:link></dd>
            </div>

            @foreach ($phones as $phone)
                <div class="flex items-center gap-2" data-test="user-card-phone">
                    <dt><flux:icon :name="$phone['icon']" variant="micro" class="text-zinc-400" /><span class="sr-only">{{ $phone['label'] }}</span></dt>
                    <dd class="flex min-w-0 flex-1 items-center justify-between gap-2">
                        <flux:link :href="App\Actions\Users\PhoneNumber::uri($phone['number'])" variant="subtle" class="truncate tabular-nums">
                            {{ App\Actions\Users\PhoneNumber::display($phone['number']) }}
                        </flux:link>
                        <span class="text-xs text-zinc-400" aria-hidden="true">{{ $phone['label'] }}</span>
                    </dd>
                </div>
            @endforeach
        </dl>
    @endif
</div>
