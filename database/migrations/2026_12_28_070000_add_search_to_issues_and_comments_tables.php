<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations. Each table gets the words SearchIssues looks through, which Postgres generates and keeps up to
     * date itself, for the rows already there too. A title weighs more than a description, and that more than a comment.
     */
    public function up(): void
    {
        Schema::table('issues', function (Blueprint $table) {
            $table->rawColumn('search', 'tsvector')
                ->storedAs("setweight({$this->words('title')}, 'A') || setweight({$this->words('description')}, 'B')");
            $table->index('search', algorithm: 'gin');
        });

        Schema::table('comments', function (Blueprint $table) {
            $table->rawColumn('search', 'tsvector')->storedAs("setweight({$this->words('body')}, 'C')");
            $table->index('search', algorithm: 'gin');
        });
    }

    /**
     * Reverse the migrations. Each index goes with its column.
     */
    public function down(): void
    {
        Schema::table('issues', function (Blueprint $table) {
            $table->dropColumn('search');
        });

        Schema::table('comments', function (Blueprint $table) {
            $table->dropColumn('search');
        });
    }

    /**
     * The words in a column. Only its start is read, since to_tsvector fails past 1 MB of words, and saving would fail
     * with it. `/`, `.`, `<` and `>` become spaces, as in the query: `Issue.php` then finds `app/Models/Issue.php`,
     * and `<flux:button>` isn't left out as an HTML tag.
     */
    private function words(string $column): string
    {
        return "to_tsvector('english', translate(left(coalesce({$column}, ''), 100000), '/.<>', '    '))";
    }
};
