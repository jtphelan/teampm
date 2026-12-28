{{--
    Asks someone who submitted a task through a public form or API to confirm their address. Carries only what they
    typed. User-supplied text sits in HTML blocks, so Markdown syntax in titles is never interpreted.
--}}
<x-mail::message>
<p>{{ __('Please confirm your request') }} <strong>{{ $taskTitle }}</strong> {{ __('for :project.', ['project' => $projectName]) }}</p>

<p>{{ __('We only need to do this the first time you send a request from this address.') }}</p>

<x-mail::button :url="$confirmUrl">
{{ __('Confirm your request') }}
</x-mail::button>

<p>{{ __('This link works for :hours hours.', ['hours' => $validForHours]) }}</p>

<x-mail::subcopy>
{{ __('If you didn’t send this request, you can ignore this email and nothing will be created.') }}
</x-mail::subcopy>
</x-mail::message>
