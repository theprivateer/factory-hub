<?php

namespace App\Actions\Issues;

use App\Models\Comment;
use App\Models\Issue;
use Illuminate\Database\Eloquent\Collection;

/**
 * A page of an issue's comments, oldest first, each with its actor. A page is cut by the number of comments and by the
 * length of their text, but always has at least one, and no comment is ever cut.
 *
 * The next page starts after the last comment given, not at a page number, so one added in between is neither missed nor
 * makes another come twice.
 */
class ListComments
{
    public const int PER_PAGE = 50;

    public const int MAX_CHARACTERS = 60_000;

    /**
     * @param  Comment|null  $after  the last comment already given, on this issue
     * @return array{comments: Collection<int, Comment>, total: int, hasMore: bool}
     */
    public function handle(Issue $issue, ?Comment $after = null): array
    {
        // The lengths first, so that only the bodies being given are read. One more than a page says whether there are more.
        $next = $issue->comments()
            ->when($after !== null, fn ($query) => $query->whereRaw(
                '(created_at, id) > (select created_at, id from comments where id = ?)',
                [$after?->id],
            ))
            ->limit(self::PER_PAGE + 1)
            ->toBase()
            ->selectRaw('id, char_length(body) as length')
            ->get();

        $ids = [];
        $characters = 0;

        foreach ($next->take(self::PER_PAGE) as $comment) {
            $characters += (int) $comment->length;

            if ($ids !== [] && $characters > self::MAX_CHARACTERS) {
                break;
            }

            $ids[] = (int) $comment->id;
        }

        return [
            'comments' => $issue->comments()->whereKey($ids)->with('actor')->get(),
            'total' => $issue->comments()->count(),
            'hasMore' => $next->count() > count($ids),
        ];
    }
}
