<?php

use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('My Work')] class extends Component
{
    //
};
?>

<div class="space-y-6">
    <flux:heading size="xl" level="1">{{ __('My Work') }}</flux:heading>

    <flux:text>{{ __('Tasks assigned to you across your projects will appear here.') }}</flux:text>
</div>
