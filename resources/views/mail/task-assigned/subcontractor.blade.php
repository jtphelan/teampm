{{--
    The recipient was assigned to a task. Receives only the Subcontractor description and the task's shared fields.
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
<p><strong>{{ $showSideLabels ? __('Subcontractor description') : __('Description') }}</strong></p>

<x-mail::panel>
{!! $descriptionHtml !!}
</x-mail::panel>

@endif
<x-mail::button :url="$taskUrl">
{{ __('View task') }}
</x-mail::button>

<x-mail::subcopy>
{{ __('Reply to this email to post a comment in the Subcontractor conversation on this task. Keep your reply above the line at the top.') }}
</x-mail::subcopy>
</x-mail::message>
