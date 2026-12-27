<x-layouts::app :title="__('Markdown sample')">
    <flux:heading size="xl" level="1">{{ __('Markdown sample') }}</flux:heading>

    <flux:text class="mt-2">{{ __('Everything Markdown can show, on local copies only.') }}</flux:text>

    <x-markdown :content="file_get_contents(resource_path('markdown/sample.md'))" class="mt-8 max-w-3xl" />
</x-layouts::app>
