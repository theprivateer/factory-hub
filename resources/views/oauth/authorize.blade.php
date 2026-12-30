{{--
    Passport's approval page, for an MCP client asking to connect as the signed-in person. Connect and Cancel both go back
    to the client. Its name is its own choice, so it's kept apart from the text around it.
--}}
@php
    $goesBackTo = trim((string) $request->query('redirect_uri')) ?: $client->redirect_uris[0];
    $host = parse_url($goesBackTo, PHP_URL_HOST);
    $port = parse_url($goesBackTo, PHP_URL_PORT);
    $onThisComputer = in_array($host, ['localhost', '127.0.0.1', '[::1]'], true);
    $address = $host ? $host.($port ? ":{$port}" : '') : $goesBackTo;
@endphp

<x-layouts.guest :title="__('Connect an app')">
    <flux:heading size="lg" level="1" class="wrap-anywhere">Connect <bdi>{{ $client->name }}</bdi> to Hub?</flux:heading>

    <div class="space-y-3 wrap-anywhere">
        <flux:text><bdi>{{ $client->name }}</bdi> is asking to use Hub as you, {{ $user->name }} ({{ $user->email }}).</flux:text>
        <flux:text>{{ __('It will be able to see everything you can, and to create and change issues, initiatives and comments, and to upload files. Hub records what it does under your name.') }}</flux:text>
        @can('admin')
            <flux:text>{{ __("You're an admin, so it can also add people to Hub, who can then sign in.") }}</flux:text>
        @endcan
        <flux:text>{{ $onThisComputer ? __("You'll go back to an app on this computer (:address).", ['address' => $address]) : __("You'll go back to :address.", ['address' => $address]) }}</flux:text>
        <flux:text>{{ __("The app chose its own name. Connect it only if you've just asked it to.") }}</flux:text>
    </div>

    {{-- Passport takes the auth_token once, so a second press would show an error in place of going back to the app. --}}
    <div class="flex gap-3" data-send-once>
        <form method="POST" action="{{ route('passport.authorizations.deny') }}" class="flex-1">
            @csrf
            @method('DELETE')
            <input type="hidden" name="auth_token" value="{{ $authToken }}">
            <flux:button type="submit" class="w-full">{{ __('Cancel') }}</flux:button>
        </form>

        <form method="POST" action="{{ route('passport.authorizations.approve') }}" class="flex-1">
            @csrf
            <input type="hidden" name="auth_token" value="{{ $authToken }}">
            <flux:button type="submit" variant="primary" class="w-full">{{ __('Connect') }}</flux:button>
        </form>
    </div>
</x-layouts.guest>
