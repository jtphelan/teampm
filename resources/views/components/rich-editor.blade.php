{{--
    A flux:editor whose toolbar is limited to the formatting App\Actions\SanitizeHtml keeps: headings, bold, italic,
    underline, strike, lists, blockquotes, links and code. No alignment, colours or images, so nothing a user formats
    is silently stripped on save. The toolbar cannot be overridden; every other attribute (wire:model, label,
    placeholder, ...) is passed through.

    Usage: <x-rich-editor wire:model="body" :label="__('Description')" />
--}}
<flux:editor
    {{ $attributes->except('toolbar') }}
    toolbar="heading | bold italic underline strike | bullet ordered blockquote | link code"
/>
