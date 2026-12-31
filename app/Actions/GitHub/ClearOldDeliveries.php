<?php

namespace App\Actions\GitHub;

use App\Models\GitHubDelivery;
use Carbon\CarbonImmutable;

/**
 * Deletes the deliveries that came GitHubDelivery::KEPT_DAYS ago or earlier, handled or not, since they hold the text of
 * private repositories' pull requests. Run daily (routes/console.php).
 */
class ClearOldDeliveries
{
    public function handle(): void
    {
        GitHubDelivery::query()
            ->where('created_at', '<=', CarbonImmutable::now()->subDays(GitHubDelivery::KEPT_DAYS))
            ->delete();
    }
}
