<flux:menu>
    <flux:menu.item disabled>{{ auth()->user()->email }}</flux:menu.item>

    <flux:menu.separator />

    <form method="POST" action="{{ route('logout') }}">
        @csrf

        <flux:menu.item as="button" type="submit" icon="arrow-right-start-on-rectangle" class="w-full">{{ __('Sign out') }}</flux:menu.item>
    </form>
</flux:menu>
