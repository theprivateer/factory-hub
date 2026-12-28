@props(['text', 'label', 'failed' => __("Couldn't copy. The name is selected, so press Cmd+C or Ctrl+C.")])

{{-- Text with a button that copies it (`copyButton` in app.js). Flux's own copy button shows a tick even where the browser
     has no clipboard, as on http://factory-hub.test. The status is on the page from the start, so that screen readers
     announce what's put in it. `failed` is what it says when it can't copy, having selected the text. --}}
<div x-data="copyButton(@js(['copied' => __('Copied.'), 'failed' => $failed]))" {{ $attributes }}>
    <div class="flex items-start gap-2">
        <code x-ref="text" class="min-w-0 flex-1 py-1.5 text-xs wrap-anywhere text-zinc-800 dark:text-zinc-200">{{ $text }}</code>

        <flux:button size="sm" variant="ghost" square x-on:click="copy($el)" aria-label="{{ $label }}">
            <flux:icon.clipboard variant="mini" x-show="! copied" />
            <flux:icon.check variant="mini" x-show="copied" x-cloak />
        </flux:button>
    </div>

    <p role="status" x-text="message" x-bind:class="failed || 'sr-only'" class="text-sm text-zinc-600 dark:text-zinc-300"></p>
</div>
