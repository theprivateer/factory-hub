@props(['content' => null, 'asWritten' => false, 'issues' => null])

<div {{ $attributes->class('markdown') }}>
    {{ app(\App\Actions\Markdown\RenderMarkdown::class)->handle($content, $asWritten, $issues) }}
</div>
