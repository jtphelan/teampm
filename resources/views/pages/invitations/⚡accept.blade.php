<?php

use App\Actions\Admin\Invitations\AcceptInvitation;
use App\Actions\Admin\Invitations\RequestNewInvitation;
use App\Models\Invitation;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/*
 * Guest page. The invitation is looked up by the SHA-256 hash of the token in the link; the invitee sets their name
 * and password, and AcceptInvitation creates their verified account. A link that can't be used shows why instead, and
 * when the invitation itself no longer works, an admin is asked to resend it (RequestNewInvitation).
 */
new #[Layout('layouts::auth'), Title('Accept invitation')] class extends Component
{
    #[Locked]
    public string $token;

    /**
     * What to tell the invitee once an admin was asked to resend their invitation.
     */
    #[Locked]
    public ?string $newInvitationMessage = null;

    public string $name = '';

    public string $password = '';

    public string $password_confirmation = '';

    public function mount(string $token): void
    {
        $this->token = $token;
        $this->requestNewInvitation();
    }

    #[Computed]
    public function invitation(): ?Invitation
    {
        return app(AcceptInvitation::class)->find($this->token);
    }

    #[Computed]
    public function refusal(): ?string
    {
        return $this->newInvitationMessage ?? app(AcceptInvitation::class)->refusal($this->invitation);
    }

    public function accept(AcceptInvitation $acceptInvitation): void
    {
        $this->requestNewInvitation();

        try {
            $user = $acceptInvitation->handle($this->token, [
                'name' => $this->name,
                'password' => $this->password,
                'password_confirmation' => $this->password_confirmation,
            ]);
        } finally {
            $this->reset('password', 'password_confirmation');
        }

        Auth::login($user);
        Session::regenerate();

        $this->redirectRoute('projects.index');
    }

    /**
     * Ask an admin to resend the invitation if it no longer works, for example because it expired.
     */
    private function requestNewInvitation(): void
    {
        $email = $this->invitation?->email;

        $this->newInvitationMessage = $email === null ? null : app(RequestNewInvitation::class)->handle($email);
    }
};
?>

<div class="flex flex-col gap-6">
    @if ($this->refusal !== null)
        <x-auth-header :title="__('Accept invitation')" :description="__('This invitation can’t be used.')" />

        <flux:callout variant="warning" icon="exclamation-triangle" data-test="invitation-refusal">
            <flux:callout.text>{{ $this->refusal }}</flux:callout.text>
        </flux:callout>

        <div class="text-center text-sm text-zinc-600 dark:text-zinc-400">
            <flux:link :href="route('login')" wire:navigate>{{ __('Go to log in') }}</flux:link>
        </div>
    @else
        <x-auth-header :title="__('Accept invitation')" :description="__('Choose your name and a password to finish setting up your account.')" />

        <flux:error name="invitation" />

        <form wire:submit="accept" class="flex flex-col gap-6">
            <flux:input :value="$this->invitation->email" :label="__('Email')" type="email" readonly disabled />

            <flux:input
                wire:model="name"
                :label="__('Name')"
                type="text"
                required
                autofocus
                autocomplete="name"
                :placeholder="__('Full name')"
            />

            <flux:input
                wire:model="password"
                :label="__('Password')"
                type="password"
                required
                autocomplete="new-password"
                :placeholder="__('Password')"
                passwordrules="{{ \Illuminate\Validation\Rules\Password::defaults()->toPasswordRulesString() }}"
                viewable
            />

            <flux:input
                wire:model="password_confirmation"
                :label="__('Confirm password')"
                type="password"
                required
                autocomplete="new-password"
                :placeholder="__('Confirm password')"
                passwordrules="{{ \Illuminate\Validation\Rules\Password::defaults()->toPasswordRulesString() }}"
                viewable
            />

            <flux:button type="submit" variant="primary" class="w-full" data-test="accept-invitation-button">
                {{ __('Create account') }}
            </flux:button>
        </form>
    @endif
</div>
