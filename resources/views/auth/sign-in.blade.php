<x-layouts.guest :title="__('Sign in')">
    <flux:heading size="lg">{{ __('Sign in to Hub') }}</flux:heading>

    @if (session('status'))
        <flux:callout variant="success" icon="envelope">
            <flux:callout.text>{{ session('status') }}</flux:callout.text>
        </flux:callout>
    @endif

    @if (session('error'))
        <flux:callout variant="danger" icon="exclamation-triangle">
            <flux:callout.text>{{ session('error') }}</flux:callout.text>
        </flux:callout>
    @endif

    <form method="POST" action="{{ route('login.send') }}" class="space-y-6">
        @csrf

        <flux:input
            type="email"
            name="email"
            :label="__('Email address')"
            :value="old('email')"
            autocomplete="email"
            required
            autofocus
        />

        <flux:button type="submit" variant="primary" class="w-full">
            {{ __('Email me a sign-in link') }}
        </flux:button>
    </form>
</x-layouts.guest>
