@props(['name', 'value', 'id' => null, 'autofocus' => false])

{{-- A button showing a field's value, with a menu of x-menu-choice to change it. `id` and `autofocus` go to the button, and
     other attributes, such as keep-open, to the menu. It's a menu, not a select or radio group: tabbing can't choose
     anything, a refused choice can't leave the wrong one ticked, and the focus goes back to the button. Escape in an open
     menu closes only the menu: Flux leaves the key's usual effect alone, which would close a box around it too. --}}
<flux:dropdown position="bottom" align="start" x-on:keydown.escape="if ($el.hasAttribute('data-open')) $event.preventDefault()" class="block">
    <flux:button
        :$id
        :$autofocus
        size="sm"
        icon:trailing="chevron-down"
        aria-label="{{ $name }}: {{ $value }}"
        class="h-auto! min-h-8 w-full justify-between! py-1 text-start whitespace-normal! wrap-anywhere"
    >{{ $value }}</flux:button>

    <flux:menu {{ $attributes->class('max-h-80 max-w-80 overflow-y-auto') }}>
        {{ $slot }}
    </flux:menu>
</flux:dropdown>
