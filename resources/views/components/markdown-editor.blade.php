@props(['id', 'label', 'text', 'changed', 'previewing' => false, 'model' => 'text', 'actions' => null, 'also' => [], 'free' => [], 'closable' => true, 'messages' => []])

{{-- A box for writing Markdown, with a preview (`markdownEditor` in app.js). It keeps what's typed from being lost: closing
     the box or leaving the page asks first, and a save that can't be made leaves the text there and says why.

     The Livewire component it's in has the text in the property `model` names, and the methods write, preview and discard.
     It sets a public `closed` to true once it's done with the text, which stops the asking and the typing. Its save button
     goes in `actions`, with x-on:click="cancel()" for the cancel button. What's in the slot goes above the box.

     `changed` says whether the text the server has differs from what was opened, for when Back brings the box again. It's
     an attribute of its own because Alpine would start again, in the middle of an edit, if x-data changed.

     A page where more is written than one text can say so:
     - `also` names other properties that are typed in, to guard as the text is. Their fields go in the slot, each with
       x-bind:readonly="readOnly()".
     - `free` names actions, besides write and preview, that leave the text alone, so it can still be typed in while they run,
       and they needn't wait for a file to upload.
     - `closable` as false is for a box that is the page: there's no discard, and leaving the page is what asks.
     - `messages` replaces any of the messages below. --}}
<div
    x-data="markdownEditor(@js([
        'model' => $model,
        'also' => $also,
        'free' => ['write', 'preview', '$refresh', ...$free],
        'closable' => $closable,
        'signInUrl' => route('login'),
        'messages' => [
            'leave' => __("Leave without saving? What you've typed will be lost."),
            'signedOut' => __("This wasn't saved, because you've been signed out. Your text is still here. Sign in in another tab, then press Save again."),
            'expired' => __("This wasn't saved, because this page is too old. Copy your text, then reload the page."),
            'failed' => __("This wasn't saved. Your text is still here, so try again."),
            ...$messages,
        ],
    ]))"
    data-changed="{{ $changed ? 'true' : 'false' }}"
    @if ($closable) x-on:keydown.escape="escape($event)" @endif
    {{ $attributes->class('space-y-3') }}
>
    {{ $slot }}

    <div class="flex flex-wrap items-center justify-between gap-2">
        <flux:heading level="2">{{ $label }}</flux:heading>

        {{-- Buttons, not tabs, so that tabbing through them can't switch between them. --}}
        <div role="group" aria-label="{{ __('Write or preview') }}" class="flex gap-1">
            <flux:button wire:click="write" x-ref="write" size="sm" :variant="$previewing ? 'ghost' : 'filled'" aria-pressed="{{ $previewing ? 'false' : 'true' }}">{{ __('Write') }}</flux:button>
            <flux:button wire:click="preview" size="sm" :variant="$previewing ? 'filled' : 'ghost'" aria-pressed="{{ $previewing ? 'true' : 'false' }}">{{ __('Preview') }}</flux:button>
        </div>
    </div>

    {{-- On the page from the start, so that screen readers announce what's put in it. It's shown by having text, since the page
         scrolls to it: x-show waits for the browser's next frame, and the page would scroll to an empty space. --}}
    <div role="alert" x-ref="failure" class="scroll-my-4">
        <p x-text="failure" class="rounded-lg border border-red-300 bg-red-50 p-3 text-sm text-red-900 empty:hidden dark:border-red-800 dark:bg-red-950 dark:text-red-100"></p>
    </div>

    {{-- Hidden, not removed, so that the text and the place in it are kept. --}}
    <div @class(['hidden' => $previewing])>
        <flux:textarea wire:model="{{ $model }}" id="{{ $id }}" x-ref="box" x-bind:readonly="readOnly()" rows="20" aria-label="{{ $label }}" />
    </div>

    @if ($previewing)
        <div wire:key="{{ $id }}-preview" class="min-h-64 rounded-lg border border-zinc-200 p-4 dark:border-zinc-700">
            @if (trim((string) $text) === '')
                <flux:text>{{ __('Nothing to preview.') }}</flux:text>
            @else
                <div wire:ignore wire:key="{{ $id }}-preview-{{ md5($text) }}">
                    <x-markdown :content="$text" />
                </div>
            @endif
        </div>
    @endif

    <x-file-uploads :for="$id" :free="['write', 'preview', 'discard', '$refresh', ...$free]" :$previewing />

    @if ($actions !== null)
        <div class="flex flex-wrap gap-2">
            {{ $actions }}
        </div>
    @endif

    @if ($closable)
        <div
            x-show="asking"
            x-cloak
            role="group"
            aria-labelledby="{{ $id }}-discard"
            class="flex flex-wrap items-center gap-x-4 gap-y-2 rounded-lg border border-amber-300 bg-amber-50 p-3 dark:border-amber-700 dark:bg-amber-950"
        >
            <p id="{{ $id }}-discard" class="text-sm font-medium text-amber-950 dark:text-amber-100">{{ __('Discard your changes?') }}</p>

            <div class="flex flex-wrap gap-2">
                <flux:button x-ref="keep" x-on:click="keep()" size="sm">{{ __('Keep editing') }}</flux:button>
                <flux:button x-on:click="discard($event.detail)" size="sm" variant="danger">{{ __('Discard') }}</flux:button>
            </div>
        </div>
    @endif
</div>
