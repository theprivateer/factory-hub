<?php

use App\Enums\IssuePriority;

$priorities = [
    [0, IssuePriority::None, 'No priority'],
    [1, IssuePriority::Urgent, 'Urgent'],
    [2, IssuePriority::High, 'High'],
    [3, IssuePriority::Medium, 'Medium'],
    [4, IssuePriority::Low, 'Low'],
];

test("each priority has Linear's value and its label", function (int $value, IssuePriority $priority, string $label) {
    expect($priority->value)->toBe($value)
        ->and($priority->label())->toBe($label)
        ->and(IssuePriority::from($value))->toBe($priority);
})->with($priorities);

test('the table covers every priority, in order', function () use ($priorities) {
    expect(array_column($priorities, 1))->toBe(IssuePriority::cases());
});
