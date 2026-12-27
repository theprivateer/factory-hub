@props(['old' => null, 'new' => null])

@php
    ['blocks' => $blocks, 'removed' => $removed, 'added' => $added, 'complete' => $complete] = app(\App\Actions\Markdown\CompareTexts::class)->handle($old, $new);

    $summary = match (true) {
        $removed > 0 && $added > 0 => trans_choice(':count line removed, :added added.|:count lines removed, :added added.', $removed, ['added' => $added]),
        $removed > 0 => trans_choice(':count line removed.|:count lines removed.', $removed),
        $added > 0 => trans_choice(':count line added.|:count lines added.', $added),
        default => __('No differences.'),
    };

    // An unchanged run longer than this shows only the lines at its ends.
    $foldOver = 8;
    $keptAtEnds = 3;

    // Built here because a line's spaces are shown, so its parts can't have any between them, and because there can be
    // tens of thousands of lines.
    $html = function (array $lines, string $type = 'unchanged'): string {
        $tag = $type === 'removed' ? 'del' : 'ins';
        $html = '';

        foreach ($lines as $line) {
            $html .= '<div>';

            foreach (is_string($line) ? [['text' => $line, 'changed' => false]] : $line['parts'] as $part) {
                $html .= $part['changed'] ? "<{$tag}>".e($part['text'])."</{$tag}>" : e($part['text']);
            }

            if ($type === 'added' && ! is_string($line) && $line['spacesOnly']) {
                $html .= ' <span class="aside">'.e(__('(only spaces changed)')).'</span>';
            }

            $html .= "</div>\n";
        }

        return $html;
    };
@endphp

{{-- What changed from one text to another, in one column. --}}
<div {{ $attributes->class('space-y-2') }}>
    <flux:text>{{ $summary }}</flux:text>

    @if (! $complete)
        <flux:text>{{ __('Too much changed to compare line by line.') }}</flux:text>
    @endif

    @if ($removed > 0 || $added > 0)
        <div class="comparison">
            @foreach ($blocks as ['type' => $type, 'lines' => $lines])
                @if ($type !== 'unchanged')
                    <div class="{{ $type }}">
                        <span class="sr-only select-none">{{ $type === 'removed' ? __('Removed:') : __('Added:') }}</span>
                        {!! $html($lines, $type) !!}
                    </div>
                @elseif (count($lines) > $foldOver)
                    <div>{!! $html(array_slice($lines, 0, $keptAtEnds)) !!}</div>
                    <details>
                        <summary>{{ __(':count unchanged lines', ['count' => count($lines) - 2 * $keptAtEnds]) }}</summary>
                        <div>{!! $html(array_slice($lines, $keptAtEnds, -$keptAtEnds)) !!}</div>
                    </details>
                    <div>{!! $html(array_slice($lines, -$keptAtEnds)) !!}</div>
                @else
                    <div>{!! $html($lines) !!}</div>
                @endif
            @endforeach
        </div>
    @endif
</div>
