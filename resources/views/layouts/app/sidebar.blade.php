<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        @include('partials.head')
    </head>
    <body class="min-h-screen bg-white dark:bg-zinc-800">
        <flux:sidebar sticky collapsible="mobile" class="border-e border-zinc-200 bg-zinc-50 dark:border-zinc-700 dark:bg-zinc-900">
            <flux:sidebar.header>
                <x-app-logo :sidebar="true" href="{{ route('dashboard') }}" wire:navigate />
                <flux:sidebar.collapse class="lg:hidden" />
            </flux:sidebar.header>

            <flux:sidebar.nav>
                <flux:sidebar.group :heading="__('Workspace')" class="grid">
                    <flux:sidebar.item icon="home" :href="route('dashboard')" :current="request()->routeIs('dashboard')" wire:navigate>
                        {{ __('Dashboard') }}
                    </flux:sidebar.item>

                    <flux:sidebar.item icon="folder" :href="route('projects.index')" :current="request()->routeIs('projects.*')" wire:navigate>
                        {{ __('Projects') }}
                    </flux:sidebar.item>

                    <flux:sidebar.item icon="clipboard-document-check" :href="route('my-work')" :current="request()->routeIs('my-work')" wire:navigate>
                        {{ __('My Work') }}
                    </flux:sidebar.item>

                    @can('viewAny', App\Models\TimeEntry::class)
                        <flux:sidebar.item icon="clock" :href="route('time.index')" :current="request()->routeIs('time.*')" wire:navigate>
                            {{ __('Time') }}
                        </flux:sidebar.item>
                    @endcan

                    @can('viewReports', App\Models\TimeEntry::class)
                        <flux:sidebar.item icon="chart-bar" :href="route('reports.time')" :current="request()->routeIs('reports.*')" wire:navigate>
                            {{ __('Reports') }}
                        </flux:sidebar.item>
                    @endcan
                </flux:sidebar.group>

                @php
                    $showsAdminGroup = auth()->user()->can('viewAny', App\Models\Company::class)
                        || auth()->user()->can('viewAny', App\Models\User::class)
                        || auth()->user()->can('create', App\Models\Tag::class);
                @endphp

                @if ($showsAdminGroup)
                    <flux:sidebar.group :heading="__('Admin')" class="grid">
                        @can('viewAny', App\Models\Company::class)
                            <flux:sidebar.item icon="building-office-2" :href="route('admin.companies.index')" :current="request()->routeIs('admin.companies.*')" wire:navigate>
                                {{ __('Companies') }}
                            </flux:sidebar.item>
                        @endcan

                        @can('viewAny', App\Models\User::class)
                            <flux:sidebar.item icon="users" :href="route('admin.people.index')" :current="request()->routeIs('admin.people.*')" wire:navigate>
                                {{ __('People') }}
                            </flux:sidebar.item>
                        @endcan

                        @can('create', App\Models\Tag::class)
                            <flux:sidebar.item icon="tag" :href="route('admin.tags.index')" :current="request()->routeIs('admin.tags.*')" wire:navigate>
                                {{ __('Tags') }}
                            </flux:sidebar.item>
                        @endcan
                    </flux:sidebar.group>
                @endif
            </flux:sidebar.nav>

            <flux:spacer />

            <x-desktop-user-menu :name="auth()->user()->name" />
        </flux:sidebar>

        {{ $slot }}

        @persist('toast')
            <flux:toast.group>
                <flux:toast />
            </flux:toast.group>
        @endpersist

        @fluxScripts
    </body>
</html>
