@props(['chosen' => false])

{{-- A plain menu item with a tick when it's the current choice, always as the server has it. --}}
<flux:menu.item aria-current="{{ $chosen ? 'true' : 'false' }}" {{ $attributes }}>
    <span class="w-7 shrink-0">
        @if ($chosen)
            <flux:icon.check variant="mini" />
        @endif
    </span>

    <span class="min-w-0 wrap-anywhere">{{ $slot }}</span>
</flux:menu.item>
