@props(['title' => null])

<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        @include('partials.head')
    </head>
    <body class="min-h-screen bg-zinc-50 antialiased dark:bg-zinc-900">
        <main class="flex min-h-screen items-center justify-center p-6">
            <flux:card class="w-full max-w-sm space-y-6">
                {{ $slot }}
            </flux:card>
        </main>

        @fluxScripts
    </body>
</html>
