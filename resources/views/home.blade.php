<x-layouts.guest :title="__('Home')">
    <flux:heading size="lg">{{ __('Signed in as :name', ['name' => auth()->user()?->name]) }}</flux:heading>

    <form method="POST" action="{{ route('logout') }}">
        @csrf

        <flux:button type="submit" class="w-full">{{ __('Sign out') }}</flux:button>
    </form>
</x-layouts.guest>
