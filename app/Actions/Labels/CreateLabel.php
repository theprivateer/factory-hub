<?php

namespace App\Actions\Labels;

use App\Models\Label;
use App\Models\LabelGroup;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

/**
 * Makes a label, in a group or outside any. A label's name can't be used by any other label or group, in any case.
 */
class CreateLabel
{
    public function __construct(private ValidateLabel $validate) {}

    /**
     * @throws ValidationException
     */
    public function handle(string $name, string $colour, #[SensitiveParameter] ?string $description = null, ?LabelGroup $group = null): Label
    {
        return Label::query()->create([
            ...$this->validate->handle($name, $colour, $description),
            'label_group_id' => $group?->id,
        ]);
    }
}
