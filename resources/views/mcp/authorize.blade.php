{{--
    Passport's OAuth consent screen (Passport::authorizationView in AppServiceProvider), shown when Claude connects to
    the MCP server. Passport passes $client, $user, $scopes, $request and $authToken. Only active admins may connect:
    anyone else sees why and can only cancel; a forced approval would still be refused by EnsureMcpAccess.
--}}
@php($canConnect = $user instanceof App\Models\User && $user->isActive() && $user->isAdmin())
@php($redirectUri = $request->query('redirect_uri', $client->redirect_uris[0] ?? null))

<x-layouts::auth :title="__('Connect :name', ['name' => $client->name])">
    <div class="flex flex-col gap-6" data-test="mcp-authorize">
        <x-auth-header
            :title="__('Connect :name', ['name' => $client->name])"
            :description="__(':name wants to use TeamPM as you.', ['name' => $client->name])"
        />

        @if ($canConnect)
            <flux:callout icon="information-circle" data-test="mcp-authorize-access">
                <flux:callout.heading>{{ __('It will be able to') }}</flux:callout.heading>
                <flux:callout.text>
                    <ul class="list-disc space-y-1 ps-4">
                        <li>{{ __('Look up projects, tasks, comments, notebooks and activity') }}</li>
                        <li>{{ __('Create and change tasks, tags and notebooks') }}</li>
                        <li>{{ __('Post comments to clients and subcontractors, which emails them') }}</li>
                        <li>{{ __('Track and log your time') }}</li>
                    </ul>
                </flux:callout.text>
            </flux:callout>
        @else
            <flux:callout icon="no-symbol" color="red" data-test="mcp-authorize-admins-only">
                <flux:callout.heading>{{ __('Only TeamPM admins can connect Claude.') }}</flux:callout.heading>
                <flux:callout.text>{{ __('Ask an admin if you need help with a task.') }}</flux:callout.text>
            </flux:callout>
        @endif

        <div class="space-y-1 text-center text-sm text-zinc-600 dark:text-zinc-400">
            <p>{{ __('Signed in as :email', ['email' => $user->email]) }}</p>
            @if ($canConnect && $redirectUri)
                <p class="break-all text-xs">{{ __('You’ll be sent back to :uri', ['uri' => $redirectUri]) }}</p>
            @endif
        </div>

        <div class="flex gap-3">
            <form method="POST" action="{{ route('passport.authorizations.deny') }}" class="flex-1">
                @csrf
                @method('DELETE')
                <input type="hidden" name="state" value="">
                <input type="hidden" name="client_id" value="{{ $client->getKey() }}">
                <input type="hidden" name="auth_token" value="{{ $authToken }}">
                <flux:button type="submit" class="w-full" data-test="mcp-deny">{{ __('Cancel') }}</flux:button>
            </form>

            @if ($canConnect)
                <form method="POST" action="{{ route('passport.authorizations.approve') }}" class="flex-1">
                    @csrf
                    <input type="hidden" name="state" value="">
                    <input type="hidden" name="client_id" value="{{ $client->getKey() }}">
                    <input type="hidden" name="auth_token" value="{{ $authToken }}">
                    <flux:button type="submit" variant="primary" class="w-full" data-test="mcp-approve">{{ __('Connect') }}</flux:button>
                </form>
            @endif
        </div>
    </div>
</x-layouts::auth>
