<?php

use App\Actions\Issues\AddComment;
use App\Actions\Issues\FindMentionedIssues;
use App\Actions\Markdown\LinkAllowance;
use App\Actions\Markdown\RenderMarkdown;
use App\Models\Comment;
use App\Models\Issue;
use Illuminate\Pagination\LengthAwarePaginator;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * An issue's comments, oldest first, a page at a time from the newest page, and the box to add one. It's a component of
 * its own so that changing a field of the issue doesn't format every comment again.
 *
 * It keeps its own page number rather than use WithPagination, whose property the browser can put anything in.
 */
new class extends Component
{
    public const int PER_PAGE = 50;

    /**
     * How much text is formatted on a page, in bytes, the newest comments first. The rest is shown as written, so that a
     * page of long comments can't use up the request's memory.
     */
    public const int FORMATTED_BYTES = 500 * 1024;

    /**
     * The most issue links in all the comments on a page, given out in page order. Many comments of nothing but ids, each
     * within its own limit, would otherwise make a page too big for the request's memory.
     */
    public const int MAX_LINKS = 5_000;

    /**
     * How long after a comment is added a press on the emptied box is taken as the second of a double click.
     */
    public const int DOUBLE_CLICK_MS = 1000;

    #[Locked]
    public Issue $issue;

    /**
     * When a comment was last added here, in milliseconds.
     */
    #[Locked]
    public ?int $addedAt = null;

    /**
     * The page asked for; null is the newest.
     */
    #[Locked]
    public ?int $page = null;

    /**
     * The comment being written. The browser can put anything here, so it has no type and is cleaned before it's used.
     *
     * @var string
     */
    public $body = '';

    /**
     * Livewire fails on a key below a string, so one is given an array to land in, which is then cleaned away.
     */
    public function updatingBody(mixed $value, ?string $key = null): void
    {
        if ($key !== null) {
            $this->body = [];
        }
    }

    public function updatedBody(): void
    {
        $this->body = is_string($this->body) ? $this->body : '';
    }

    /**
     * Add the comment as the person signed in. The focus goes to the box either way, because the button pressed is
     * disabled while the request runs, which drops it.
     *
     * The second press of a double click can come once the first has emptied the box. It's ignored, because saying that
     * a comment can't be blank would look as if the first had failed.
     */
    public function add(): void
    {
        $this->js("document.getElementById('comment-body')?.focus()");

        if ($this->body === '' && $this->addedAt !== null && now()->getTimestampMs() - $this->addedAt < self::DOUBLE_CLICK_MS) {
            return;
        }

        app(AddComment::class)->handle(auth()->user(), $this->issue, $this->body);

        $this->addedAt = now()->getTimestampMs();
        $this->reset('body', 'page');
        $this->resetValidation();
        unset($this->comments);
    }

    public function gotoPage(mixed $page = null): void
    {
        if (! is_int($page) || $page < 1) {
            return;
        }

        $this->page = $page;
        unset($this->comments);

        // The button pressed is no longer there, so the focus goes to the top of the list.
        $this->js("document.getElementById('comments')?.focus()");
    }

    public function previousPage(): void
    {
        $this->gotoPage($this->comments->currentPage() - 1);
    }

    public function nextPage(): void
    {
        $this->gotoPage($this->comments->currentPage() + 1);
    }

    /**
     * The page of comments. One past the last is the last one instead.
     *
     * @return LengthAwarePaginator<int, Comment>
     */
    #[Computed]
    public function comments(): LengthAwarePaginator
    {
        $total = $this->issue->comments()->count();
        $last = max(1, (int) ceil($total / self::PER_PAGE));

        return $this->issue->comments()
            ->with('actor')
            ->paginate(self::PER_PAGE, page: min($this->page ?? $last, $last), total: $total);
    }

    /**
     * The ids of the comments on the page that are formatted: the newest that fit in FORMATTED_BYTES. One too long to be
     * formatted at all takes up none of it.
     *
     * @return list<int>
     */
    protected function formattedIds(): array
    {
        $ids = [];
        $bytes = 0;

        foreach ($this->comments->getCollection()->reverse() as $comment) {
            $length = strlen($comment->body);
            $bytes += $length > RenderMarkdown::MAX_BYTES ? 0 : $length;

            if ($bytes > self::FORMATTED_BYTES) {
                break;
            }

            $ids[] = $comment->id;
        }

        return $ids;
    }

    /**
     * The issues the formatted comments could mention, looked up once for them all.
     *
     * @param  list<int>  $formattedIds
     * @return array<string, Issue> by identifier
     */
    protected function mentionedIssues(array $formattedIds): array
    {
        $bodies = $this->comments->getCollection()
            ->whereIn('id', $formattedIds)
            ->pluck('body')
            ->filter(fn (string $body): bool => strlen($body) <= RenderMarkdown::MAX_BYTES);

        return app(FindMentionedIssues::class)->handle($bodies);
    }

    /**
     * A new one for each render, since every render formats every comment again.
     */
    protected function linkAllowance(): LinkAllowance
    {
        return new LinkAllowance(self::MAX_LINKS);
    }
};
?>

<section class="space-y-4" aria-labelledby="comments">
    @php($formattedIds = $this->formattedIds())
    @php($mentionedIssues = $this->mentionedIssues($formattedIds))
    @php($linkAllowance = $this->linkAllowance())

    <flux:heading id="comments" level="2" size="lg" tabindex="-1">{{ __('Comments') }}</flux:heading>

    @if ($this->comments->isEmpty())
        <flux:text>{{ __('No comments yet.') }}</flux:text>
    @else
        <ol class="space-y-4">
            @foreach ($this->comments as $comment)
                <li wire:key="comment-{{ $comment->id }}" class="space-y-3 rounded-lg border border-zinc-200 p-4 dark:border-zinc-700">
                    <div class="flex flex-wrap items-center gap-x-3 gap-y-1 text-sm">
                        <x-actor-name :actor="$comment->actor" />
                        <x-time-ago :time="$comment->created_at" class="text-zinc-500 dark:text-zinc-400" />
                    </div>

                    {{-- Left alone by updates, which would close a section someone has opened. A comment never changes. --}}
                    <div wire:ignore wire:key="comment-{{ $comment->id }}-body">
                        <x-markdown :content="$comment->body" :as-written="! in_array($comment->id, $formattedIds, true)" :issues="$mentionedIssues" :link-allowance="$linkAllowance" />
                    </div>
                </li>
            @endforeach
        </ol>

        @if ($this->comments->hasPages())
            <flux:pagination :paginator="$this->comments" />
        @endif
    @endif

    <form wire:submit="add" class="space-y-3">
        <flux:textarea wire:model="body" id="comment-body" :label="__('Add a comment')" rows="4" />

        <x-file-uploads for="comment-body" :free="['gotoPage', 'previousPage', 'nextPage']">
            <flux:button type="submit" variant="primary">{{ __('Comment') }}</flux:button>
        </x-file-uploads>
    </form>
</section>
