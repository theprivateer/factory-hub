@props(['content' => null, 'asWritten' => false, 'issues' => null, 'linkAllowance' => null])

<div {{ $attributes->class('markdown') }}>
    {{ app(\App\Actions\Markdown\RenderMarkdown::class)->handle($content, $asWritten, $issues, $linkAllowance) }}
</div>
