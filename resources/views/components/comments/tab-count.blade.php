{{--
    The number of comments a comments.thread tab lists, as a small pill; coloured once there is something to read.

    Usage: <x-comments.tab-count :count="3" />
--}}
@props([
    'count',
])

<flux:badge size="sm" inset="top bottom" :color="$count > 0 ? 'green' : 'zinc'" class="tabular-nums" data-test="comment-tab-count">
    {{ $count }} <span class="sr-only">{{ trans_choice('comment|comments', $count) }}</span>
</flux:badge>
