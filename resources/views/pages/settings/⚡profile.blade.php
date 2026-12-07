<?php

use App\Actions\Users\PhoneNumber;
use App\Actions\Users\RemoveAvatar;
use App\Actions\Users\UpdateAvatar;
use App\Concerns\PasswordValidationRules;
use App\Concerns\ProfileValidationRules;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Flux\Flux;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

new #[Title('Profile settings')] class extends Component {
    use PasswordValidationRules, ProfileValidationRules, WithFileUploads;

    public string $name = '';
    public string $email = '';
    public string $work_phone = '';
    public string $mobile_phone = '';
    public string $current_password = '';

    /**
     * A newly chosen profile photo. It is saved as soon as it finishes uploading.
     *
     * @var TemporaryUploadedFile|null
     */
    public $photo = null;

    /**
     * Mount the component.
     */
    public function mount(): void
    {
        $this->name = Auth::user()->name;
        $this->email = Auth::user()->email;
        $this->work_phone = Auth::user()->work_phone ?? '';
        $this->mobile_phone = Auth::user()->mobile_phone ?? '';
    }

    /**
     * Update the profile information for the currently authenticated user. Changing the email address also requires
     * the current password.
     */
    public function updateProfileInformation(): void
    {
        $user = Auth::user();

        if (config('fortify.lowercase_usernames')) {
            $this->email = Str::lower($this->email);
        }

        $rules = $this->profileRules($user->id) + [
            'work_phone' => PhoneNumber::rules(),
            'mobile_phone' => PhoneNumber::rules(),
        ];

        if ($this->isChangingEmail()) {
            $rules['current_password'] = $this->currentPasswordRules();
        }

        try {
            $validated = $this->validate($rules, [
                'work_phone.regex' => __('Enter the whole number, including the area code.'),
                'mobile_phone.regex' => __('Enter the whole number, including the area code.'),
            ]);
        } catch (ValidationException $e) {
            $this->reset('current_password');

            throw $e;
        }

        $user->fill(Arr::only($validated, ['name', 'email']));
        $user->fill([
            'work_phone' => filled($validated['work_phone']) ? $validated['work_phone'] : null,
            'mobile_phone' => filled($validated['mobile_phone']) ? $validated['mobile_phone'] : null,
        ]);

        if ($user->isDirty('email')) {
            $user->email_verified_at = null;
        }

        $user->save();

        $this->reset('current_password');

        Flux::toast(variant: 'success', text: __('Profile updated.'));
    }

    /**
     * Save the photo the user just chose as their profile photo.
     */
    public function updatedPhoto(): void
    {
        try {
            $this->validate(['photo' => ['required', 'file', 'mimes:jpg,jpeg,png,gif,webp', 'max:10240']], [
                'photo.mimes' => __('Choose a JPEG, PNG, GIF or WebP image.'),
                'photo.max' => __('Choose an image of 10 MB or less.'),
            ]);

            app(UpdateAvatar::class)->handle(Auth::user(), $this->photo);
        } finally {
            $this->reset('photo');
        }

        Flux::toast(variant: 'success', text: __('Profile photo updated.'));
    }

    /**
     * Remove the user's profile photo.
     */
    public function removePhoto(): void
    {
        app(RemoveAvatar::class)->handle(Auth::user());

        Flux::toast(text: __('Profile photo removed.'));
    }

    /**
     * Send an email verification notification to the current user.
     */
    public function resendVerificationNotification(): void
    {
        $user = Auth::user();

        if ($user->hasVerifiedEmail()) {
            $this->redirectIntended(default: route('dashboard', absolute: false));

            return;
        }

        $user->sendEmailVerificationNotification();

        Session::flash('status', 'verification-link-sent');
    }

    /**
     * Whether saving would change the address the user signs in with.
     */
    #[Computed]
    public function isChangingEmail(): bool
    {
        return (config('fortify.lowercase_usernames') ? Str::lower($this->email) : $this->email) !== Auth::user()->email;
    }

    #[Computed]
    public function hasUnverifiedEmail(): bool
    {
        return Auth::user() instanceof MustVerifyEmail && ! Auth::user()->hasVerifiedEmail();
    }
}; ?>

<section class="w-full">
    @include('partials.settings-heading')

    <flux:heading level="2" class="sr-only">{{ __('Profile settings') }}</flux:heading>

    <x-pages::settings.layout :heading="__('Profile')" :subheading="__('Update your photo, name, email address and phone numbers')">
        <div class="my-6 flex items-center gap-4" data-test="profile-photo">
            <flux:file-upload wire:model="photo" accept="image/jpeg,image/png,image/gif,image/webp" class="shrink-0">
                <div class="group relative size-20 cursor-pointer rounded-full">
                    <flux:avatar
                        circle
                        :name="auth()->user()->name"
                        :initials="auth()->user()->initials()"
                        :src="auth()->user()->avatarUrl()"
                        class="size-20! text-2xl! group-hover:opacity-80 in-data-loading:opacity-50"
                    />

                    <div class="absolute end-0 bottom-0 rounded-full bg-white dark:bg-zinc-800">
                        <flux:icon name="arrow-up-circle" variant="solid" class="text-zinc-500 dark:text-zinc-400" />
                    </div>
                </div>
            </flux:file-upload>

            <div class="min-w-0 space-y-1">
                <flux:heading>{{ __('Profile photo') }}</flux:heading>
                <flux:text size="sm">{{ __('JPEG, PNG, GIF or WebP, up to 10 MB. Cropped to a square.') }}</flux:text>

                @if (auth()->user()->avatar_path !== null)
                    <flux:button size="xs" variant="ghost" icon="trash" class="-ms-2" wire:click="removePhoto" data-test="remove-photo-button">
                        {{ __('Remove photo') }}
                    </flux:button>
                @endif

                <flux:error name="photo" />
            </div>
        </div>

        <form wire:submit="updateProfileInformation" class="my-6 w-full space-y-6">
            <flux:input wire:model="name" :label="__('Name')" type="text" required autofocus autocomplete="name" />

            <div>
                <flux:input wire:model.live.blur="email" :label="__('Email')" type="email" required autocomplete="email" />

                @if ($this->hasUnverifiedEmail)
                    <div>
                        <flux:text class="mt-4">
                            {{ __('Your email address is unverified.') }}

                            <flux:link class="text-sm cursor-pointer" wire:click.prevent="resendVerificationNotification">
                                {{ __('Click here to re-send the verification email.') }}
                            </flux:link>
                        </flux:text>

                        @if (session('status') === 'verification-link-sent')
                            <flux:text class="mt-2 font-medium !dark:text-green-400 !text-green-600">
                                {{ __('A new verification link has been sent to your email address.') }}
                            </flux:text>
                        @endif
                    </div>
                @endif
            </div>

            <div class="grid gap-6 sm:grid-cols-2">
                <flux:phone wire:model="work_phone" :label="__('Work phone')" country="US" data-test="work-phone" />
                <flux:phone wire:model="mobile_phone" :label="__('Mobile phone')" country="US" data-test="mobile-phone" />
            </div>

            @if ($this->isChangingEmail)
                <flux:input
                    wire:model="current_password"
                    :label="__('Current password')"
                    :description="__('Enter your password to change your email address.')"
                    type="password"
                    required
                    autocomplete="current-password"
                    viewable
                />
            @endif

            <div class="flex items-center gap-4">
                <div class="flex items-center justify-end">
                    <flux:button variant="primary" type="submit" class="w-full" data-test="update-profile-button">
                        {{ __('Save') }}
                    </flux:button>
                </div>

            </div>
        </form>
    </x-pages::settings.layout>
</section>
