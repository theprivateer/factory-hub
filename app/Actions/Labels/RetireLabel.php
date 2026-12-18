<?php

namespace App\Actions\Labels;

use App\Models\Label;

/**
 * Retires a label: it stays on the issues that have it, but can't be added to others. Nothing is deleted, so its
 * name stays taken.
 */
class RetireLabel
{
    public function handle(Label $label): Label
    {
        if (! $label->isRetired()) {
            $label->forceFill(['retired_at' => now()])->save();
        }

        return $label;
    }
}
