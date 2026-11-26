{{--
    A running timer's elapsed time (h:mm:ss), ticking in the browser once a second without asking the server. The
    server renders the starting value and its own clock, so a browser clock that is off doesn't skew the count.

    Give it a wire:key that changes with the timer (for example the timer id), so a new timer starts a fresh clock
    instead of morphing into the old one. The interval is cleared when the element goes away.

    Usage: <x-time.elapsed :started-at="$timer->started_at" wire:key="elapsed-{{ $timer->id }}" />
--}}
@props([
    'startedAt',
])

@php
    $startedAtMs = $startedAt->getTimestampMs();
    $serverNowMs = now()->getTimestampMs();
    $elapsedSeconds = max(0, intdiv($serverNowMs - $startedAtMs, 1000));
    $initial = intdiv($elapsedSeconds, 3600).':'.str_pad((string) intdiv($elapsedSeconds % 3600, 60), 2, '0', STR_PAD_LEFT).':'.str_pad((string) ($elapsedSeconds % 60), 2, '0', STR_PAD_LEFT);
@endphp

<span
    {{ $attributes->class('tabular-nums') }}
    x-data="{
        startedAt: {{ $startedAtMs }},
        clockOffset: {{ $serverNowMs }} - Date.now(),
        elapsed: @js($initial),
        interval: null,
        init() {
            this.tick()
            this.interval = setInterval(() => this.tick(), 1000)
        },
        destroy() {
            clearInterval(this.interval)
        },
        tick() {
            let seconds = Math.max(0, Math.floor((Date.now() + this.clockOffset - this.startedAt) / 1000))
            let minutes = Math.floor((seconds % 3600) / 60)

            this.elapsed = Math.floor(seconds / 3600) + ':' + String(minutes).padStart(2, '0') + ':' + String(seconds % 60).padStart(2, '0')
        },
    }"
    x-text="elapsed"
    data-started-at="{{ $startedAt->toIso8601String() }}"
>{{ $initial }}</span>
