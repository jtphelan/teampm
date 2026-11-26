{{--
    Renders HTML that has ALREADY been sanitized by App\Actions\SanitizeHtml (stored comment bodies and task
    descriptions). Never pass raw user input here.

    Usage: <x-rich-text :html="$comment->body" />
--}}
@props([
    'html' => null,
])

<div {{ $attributes->class('rich-text') }}>{!! $html !!}</div>
