<?php

use App\Actions\Auth\ConnectedApps;
use App\Models\User;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Admins connect Claude to TeamPM's MCP server (routes/ai.php) through OAuth; this page explains how and lists the
 * connected clients, each with a Disconnect that revokes its tokens. Everyone else gets a 404.
 */
new #[Title('Connected apps')] class extends Component {
    public function mount(): void
    {
        $this->admin();
    }

    /**
     * The clients the admin has connected, most recently authorized first.
     *
     * @return list<array{client_id: string, name: string, authorized_at: \Carbon\CarbonInterface|null}>
     */
    #[Computed]
    public function connections(): array
    {
        return app(ConnectedApps::class)->for($this->admin());
    }

    public function disconnect(string $clientId, ConnectedApps $connectedApps): void
    {
        $connectedApps->disconnect($this->admin(), $clientId);

        Flux::toast(variant: 'success', text: __('Disconnected.'));
    }

    private function admin(): User
    {
        $user = Auth::user();

        abort_unless($user instanceof User && $user->isActive() && $user->isAdmin(), 404);

        return $user;
    }
}; ?>

<section class="w-full">
    @include('partials.settings-heading')

    <flux:heading level="2" class="sr-only">{{ __('Connected apps') }}</flux:heading>

    <x-pages::settings.layout :heading="__('Connected apps')" :subheading="__('Connect Claude to TeamPM to look up and update tasks, comment, track time and manage notebooks')">
        <div class="space-y-10">
            <section class="space-y-4" data-test="mcp-connect-instructions">
                <flux:input :label="__('MCP server URL')" :value="route('mcp')" readonly copyable data-test="mcp-url" />

                <div class="space-y-2 text-sm">
                    <flux:heading size="sm" level="3">{{ __('Claude Code') }}</flux:heading>
                    <flux:text>{{ __('Add the server, then run /mcp in Claude Code and choose Authenticate:') }}</flux:text>
                    <pre class="overflow-x-auto rounded-lg bg-zinc-100 p-3 text-xs dark:bg-zinc-900"><code>claude mcp add --transport http teampm {{ route('mcp') }}</code></pre>
                </div>

                <div class="space-y-2 text-sm">
                    <flux:heading size="sm" level="3">{{ __('Claude.ai and Claude Desktop') }}</flux:heading>
                    <flux:text>{{ __('In Claude, open Settings → Connectors → Add custom connector, paste the URL above, then choose Connect.') }}</flux:text>
                </div>

                <flux:text class="text-xs">{{ __('Claude asks you to sign in to TeamPM and approve. It acts as you, with your access.') }}</flux:text>
            </section>

            <section class="space-y-4">
                <flux:heading size="sm" level="3">{{ __('Connected') }}</flux:heading>

                <div class="overflow-hidden rounded-lg border border-zinc-200 text-sm dark:border-zinc-700" data-test="connected-apps">
                    @forelse ($this->connections as $connection)
                        <div wire:key="connection-{{ $connection['client_id'] }}" class="flex items-center justify-between gap-4 p-4 {{ ! $loop->last ? 'border-b border-zinc-200 dark:border-zinc-700' : '' }}" data-test="connected-app">
                            <div class="flex min-w-0 items-center gap-4">
                                <div class="flex size-10 shrink-0 items-center justify-center rounded-xl bg-zinc-100 dark:bg-zinc-800">
                                    <flux:icon.sparkles class="size-5 text-zinc-500 dark:text-zinc-400" />
                                </div>
                                <div class="min-w-0 space-y-1">
                                    <p class="truncate font-medium tracking-tight">{{ $connection['name'] }}</p>
                                    @if ($connection['authorized_at'])
                                        <p class="text-xs text-zinc-500 dark:text-zinc-400">{{ __('Last authorized :time', ['time' => $connection['authorized_at']->diffForHumans()]) }}</p>
                                    @endif
                                </div>
                            </div>

                            <flux:button
                                size="sm"
                                variant="danger"
                                wire:click="disconnect('{{ $connection['client_id'] }}')"
                                wire:confirm="{{ __('Disconnect :name? It will have to ask you again before it can use TeamPM.', ['name' => $connection['name']]) }}"
                                data-test="disconnect-app"
                            >{{ __('Disconnect') }}</flux:button>
                        </div>
                    @empty
                        <div class="p-8 text-center">
                            <p class="font-medium">{{ __('Nothing connected yet') }}</p>
                            <flux:text class="mt-1">{{ __('Apps you connect appear here.') }}</flux:text>
                        </div>
                    @endforelse
                </div>
            </section>
        </div>
    </x-pages::settings.layout>
</section>
