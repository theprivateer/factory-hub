<?php

namespace App\Actions\Labels;

use App\Enums\LabelGroupType;
use App\Models\LabelGroup;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

/**
 * Changes a group's name, type, colour and description, by the same rules as CreateLabelGroup. It doesn't look at the
 * issues that have its labels, so one changed to pick-one can leave an issue with two of them.
 */
class UpdateLabelGroup
{
    public function __construct(private ValidateLabel $validate) {}

    /**
     * @throws ValidationException
     */
    public function handle(LabelGroup $group, string $name, LabelGroupType $type, string $colour, #[SensitiveParameter] ?string $description): LabelGroup
    {
        $group->update([
            ...$this->validate->handle($name, $colour, $description, $group),
            'type' => $type,
        ]);

        return $group;
    }
}
