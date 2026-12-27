@props(['content' => null])

<div {{ $attributes->class('markdown') }}>
    {{ app(\App\Actions\Markdown\RenderMarkdown::class)->handle($content) }}
</div>
