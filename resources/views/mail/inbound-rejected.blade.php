{{--
    An emailed reply was not posted. Names no task, project or content: the reply may not have come from the recipient.
--}}
<x-mail::message>
{{ __('We received an email reply for your TeamPM account, but it was not posted as a comment.') }}

{{ $explanation }}

{{ __('If you did not send it, you can ignore this message.') }}

<x-mail::button :url="$appUrl">
{{ __('Open TeamPM') }}
</x-mail::button>
</x-mail::message>
