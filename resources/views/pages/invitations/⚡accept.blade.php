<?php

use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/*
 * Guest page. Stream A looks the invitation up by the hash of the token and lets the invitee set their password.
 */
new #[Layout('layouts::auth'), Title('Accept invitation')] class extends Component
{
    #[Locked]
    public string $token;

    public function mount(string $token): void
    {
        $this->token = $token;
    }
};
?>

<div class="flex flex-col gap-6">
    <x-auth-header :title="__('Accept invitation')" :description="__('Invitations can not be accepted yet.')" />
</div>
