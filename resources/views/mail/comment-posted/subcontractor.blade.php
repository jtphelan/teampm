{{--
    A new comment in the Subcontractor conversation of a task. Receives only this comment and the task's shared fields.
    User-supplied text sits in HTML blocks, so Markdown syntax in names or titles is never interpreted.
--}}
<x-mail::message>
{{ $marker }}

<p><strong>{{ $authorName }}</strong> commented on <strong>{{ $taskTitle }}</strong> in {{ $projectName }}@if ($showSideLabels) ({{ __('subcontractor conversation') }})@endif:</p>

<x-mail::panel>
{!! $bodyHtml !!}
</x-mail::panel>

@if ($attachmentNames !== [])
<p><strong>{{ __('Attached files') }}</strong></p>

<ul>
@foreach ($attachmentNames as $attachmentName)
<li>{{ $attachmentName }}</li>
@endforeach
@if ($moreAttachmentCount > 0)
<li>{{ trans_choice(':count more file|:count more files', $moreAttachmentCount) }}</li>
@endif
</ul>

@endif
<x-mail::button :url="$taskUrl">
{{ __('View task') }}
</x-mail::button>

<x-mail::subcopy>
{{ __('Reply to this email to post a comment in the Subcontractor conversation on this task. Keep your reply above the line at the top.') }}
</x-mail::subcopy>
</x-mail::message>
