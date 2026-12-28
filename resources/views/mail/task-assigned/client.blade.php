{{--
    The recipient was assigned to a task. Receives only the Client description and the task's shared fields.
    User-supplied text sits in HTML blocks, so Markdown syntax in names or titles is never interpreted.
--}}
<x-mail::message>
{{ $marker }}

<p><strong>{{ $actorName }}</strong> assigned you to <strong>{{ $taskTitle }}</strong> in {{ $projectName }}.</p>

<ul>
<li>{{ __('Status') }}: {{ $status }}</li>
<li>{{ __('Priority') }}: {{ $priority }}</li>
<li>{{ __('Due') }}: {{ $dueOn ?? __('No due date') }}</li>
</ul>

@if ($descriptionHtml->isNotEmpty())
<p><strong>{{ $showSideLabels ? __('Client description') : __('Description') }}</strong></p>

<x-mail::panel>
{!! $descriptionHtml !!}
</x-mail::panel>

@endif
@if ($canSignIn)
<x-mail::button :url="$taskUrl">
{{ __('View task') }}
</x-mail::button>
@else
<x-mail::button :url="$setPasswordUrl">
{{ __('Set a password to view it online') }}
</x-mail::button>
@endif

<x-mail::subcopy>
{{ __('Reply to this email to post a comment in the Client conversation on this task. Keep your reply above the line at the top.') }}
</x-mail::subcopy>
</x-mail::message>
