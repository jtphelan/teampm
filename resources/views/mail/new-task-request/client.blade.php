{{--
    A client created a task in a project the recipient owns. Receives only the Client description.
    User-supplied text sits in HTML blocks, so Markdown syntax in names or titles is never interpreted.
--}}
<x-mail::message>
{{ $marker }}

<p><strong>{{ $creatorName }}</strong> created <strong>{{ $taskTitle }}</strong> in {{ $projectName }}.</p>

@if ($isHiddenFromOtherSide)
{{ __('It is hidden from subcontractors until you un-hide it.') }}

@endif
@if ($descriptionHtml->isNotEmpty())
<p><strong>{{ $showSideLabels ? __('Client description') : __('Description') }}</strong></p>

<x-mail::panel>
{!! $descriptionHtml !!}
</x-mail::panel>

@endif
<x-mail::button :url="$taskUrl">
{{ __('View task') }}
</x-mail::button>

<x-mail::subcopy>
{{ __('Reply to this email to post a comment in the Client conversation on this task. Keep your reply above the line at the top.') }}
</x-mail::subcopy>
</x-mail::message>
