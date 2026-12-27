@props(['title' => null])

@php
    $projects = app(\App\Actions\Projects\ListProjectsWithTriageCounts::class)->handle();
    $currentProject = request()->route('project');
    $isCurrentProject = fn (\App\Models\Project $project): bool => $currentProject instanceof \App\Models\Project && $currentProject->is($project);
@endphp

<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        @include('partials.head')
    </head>
    <body class="min-h-dvh bg-white antialiased dark:bg-zinc-800">
        <flux:sidebar sticky collapsible="mobile" class="border-e border-zinc-200 bg-zinc-50 dark:border-zinc-700 dark:bg-zinc-900">
            <flux:sidebar.header>
                <flux:sidebar.brand :href="route('home')" :name="config('app.name', 'Hub')" wire:navigate>
                    <x-slot name="logo">
                        <flux:icon.rectangle-stack class="size-5 text-zinc-800 dark:text-zinc-100" />
                    </x-slot>
                </flux:sidebar.brand>

                <flux:sidebar.collapse class="lg:hidden" />
            </flux:sidebar.header>

            <flux:sidebar.nav aria-label="{{ __('Main') }}">
                <flux:sidebar.item icon="inbox" :href="route('triage')" :current="request()->routeIs('triage')" :badge="$projects->sum('triage_count')" wire:navigate>{{ __('Triage') }}</flux:sidebar.item>
                <flux:sidebar.item icon="flag" :href="route('initiatives')" :current="request()->routeIs('initiatives')" wire:navigate>{{ __('Initiatives') }}</flux:sidebar.item>
                <flux:sidebar.item icon="magnifying-glass" :href="route('search')" :current="request()->routeIs('search')" wire:navigate>{{ __('Search') }}</flux:sidebar.item>

                @can('admin')
                    <flux:sidebar.item icon="cog-6-tooth" :href="route('admin')" :current="request()->routeIs('admin')" wire:navigate>{{ __('Admin') }}</flux:sidebar.item>
                @endcan
            </flux:sidebar.nav>

            {{-- No gap below it, so the list scrolls away right under the line. --}}
            <flux:separator class="-mb-4" />

            {{-- Each page starts with this list at the top, so scroll down to the current item when it's below the fold. --}}
            <flux:sidebar.nav
                class="min-h-0 flex-1 gap-3 overflow-y-auto pt-3"
                aria-label="{{ __('Projects') }}"
                x-init="$el.scrollTop = Math.max(0, ($el.querySelector('[data-current]')?.getBoundingClientRect().bottom ?? 0) - $el.getBoundingClientRect().bottom)"
            >
                @foreach ($projects as $project)
                    {{-- Flux's own heading colour is too faint to read in light mode. The heading is the group's first child. --}}
                    <flux:sidebar.group :heading="$project->name" class="*:first:text-zinc-700 dark:*:first:text-zinc-400">
                        <flux:sidebar.item icon="queue-list" :href="route('projects.show', $project)" :current="request()->routeIs('projects.show') && $isCurrentProject($project)" wire:navigate>{{ __('Issues') }}</flux:sidebar.item>
                        <flux:sidebar.item icon="inbox" :href="route('projects.triage', $project)" :current="request()->routeIs('projects.triage') && $isCurrentProject($project)" :badge="$project->triage_count ?: null" wire:navigate>{{ __('Triage') }}</flux:sidebar.item>
                    </flux:sidebar.group>
                @endforeach
            </flux:sidebar.nav>

            <flux:dropdown position="top" align="start" class="max-lg:hidden">
                <flux:sidebar.profile :name="auth()->user()->name" />

                @include('partials.user-menu')
            </flux:dropdown>
        </flux:sidebar>

        <flux:header class="lg:hidden">
            <flux:sidebar.toggle class="lg:hidden" icon="bars-2" inset="left" />

            <flux:spacer />

            <flux:dropdown position="top" align="end">
                <flux:profile :initials="auth()->user()->initials()" />

                @include('partials.user-menu')
            </flux:dropdown>
        </flux:header>

        <flux:main>
            {{ $slot }}
        </flux:main>

        @fluxScripts
    </body>
</html>
