<?php

use App\Enums\IssueLinkType;

$types = [
    ['related', IssueLinkType::Related, 'Related', IssueLinkType::Related, true],
    ['blocks', IssueLinkType::Blocks, 'Blocks', IssueLinkType::BlockedBy, true],
    ['blocked_by', IssueLinkType::BlockedBy, 'Blocked by', IssueLinkType::Blocks, false],
    ['duplicate_of', IssueLinkType::DuplicateOf, 'Duplicate of', IssueLinkType::DuplicatedBy, true],
    ['duplicated_by', IssueLinkType::DuplicatedBy, 'Duplicated by', IssueLinkType::DuplicateOf, false],
];

test('each type has its value, label and inverse, and says whether it is stored', function (string $value, IssueLinkType $type, string $label, IssueLinkType $inverse, bool $stored) {
    expect($type->value)->toBe($value)
        ->and($type->label())->toBe($label)
        ->and($type->inverse())->toBe($inverse)
        ->and($type->isStored())->toBe($stored);
})->with($types);

test('the table covers every type, in order', function () use ($types) {
    expect(array_column($types, 1))->toBe(IssueLinkType::cases());
});
