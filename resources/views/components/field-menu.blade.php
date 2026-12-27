@props(['name', 'value'])

{{-- A button showing a field's value, with a menu of x-menu-choice to change it. Attributes such as keep-open go to the
     menu. It's a menu, not a select or radio group: tabbing can't choose anything, a refused choice can't leave the wrong
     one ticked, and the focus goes back to the button. --}}
<flux:dropdown position="bottom" align="start" class="block">
    <flux:button
        size="sm"
        icon:trailing="chevron-down"
        aria-label="{{ $name }}: {{ $value }}"
        class="h-auto! min-h-8 w-full justify-between! py-1 text-start whitespace-normal! wrap-anywhere"
    >{{ $value }}</flux:button>

    <flux:menu {{ $attributes->class('max-h-80 max-w-80 overflow-y-auto') }}>
        {{ $slot }}
    </flux:menu>
</flux:dropdown>
