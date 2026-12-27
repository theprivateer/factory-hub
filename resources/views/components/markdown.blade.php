@props(['content' => null, 'asWritten' => false])

<div {{ $attributes->class('markdown') }}>
    {{ app(\App\Actions\Markdown\RenderMarkdown::class)->handle($content, $asWritten) }}
</div>
