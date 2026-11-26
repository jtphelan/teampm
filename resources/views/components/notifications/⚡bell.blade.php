<?php

use Livewire\Component;

/*
 * The in-app notification bell, backed by comment_recipients. Stream D/E fill in unread counts and the dropdown.
 */
new class extends Component
{
    //
};
?>

<div>
    <flux:dropdown position="bottom" align="end">
        <flux:button variant="ghost" size="sm" square icon="bell" :aria-label="__('Notifications')" data-test="notifications-bell" />

        <flux:popover class="w-72">
            <flux:text>{{ __('You have no notifications.') }}</flux:text>
        </flux:popover>
    </flux:dropdown>
</div>
