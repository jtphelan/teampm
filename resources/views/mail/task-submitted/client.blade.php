{{--
    Sent to the person who submitted a task through a project's public form or API. Receives only the Client
    description and the names of the files they sent. User-supplied text sits in HTML blocks, so Markdown syntax in
    titles is never interpreted.
--}}
<x-mail::message>
{{ $marker }}

<p>{{ __('We received your request') }} <strong>{{ $taskTitle }}</strong> {{ __('for :project.', ['project' => $projectName]) }}</p>

@if ($descriptionHtml->isNotEmpty())
<x-mail::panel>
{!! $descriptionHtml !!}
</x-mail::panel>

@endif
@if ($attachmentNames !== [])
<p><strong>{{ __('Attached files') }}</strong></p>

<ul>
@foreach ($attachmentNames as $attachmentName)
<li>{{ $attachmentName }}</li>
@endforeach
</ul>

@endif
<p>{{ __('We’ll email you here when there’s a reply. To add details or files, reply to this email.') }}</p>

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
{{ __('Didn’t send this request? Reply to this email and let us know. Replies are posted on the request; keep your reply above the line at the top.') }}
</x-mail::subcopy>
</x-mail::message>
