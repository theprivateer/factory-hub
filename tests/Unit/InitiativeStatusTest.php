<?php

use App\Enums\InitiativeStatus;

$statuses = [
    ['backlog', InitiativeStatus::Backlog, 'Backlog'],
    ['planned', InitiativeStatus::Planned, 'Planned'],
    ['in_progress', InitiativeStatus::InProgress, 'In Progress'],
    ['completed', InitiativeStatus::Completed, 'Completed'],
    ['canceled', InitiativeStatus::Canceled, 'Canceled'],
];

test('each initiative status has its value and label', function (string $value, InitiativeStatus $status, string $label) {
    expect($status->value)->toBe($value)
        ->and($status->label())->toBe($label);
})->with($statuses);

test('only Completed and Canceled are closed', function (InitiativeStatus $status) {
    expect($status->isClosed())->toBe(in_array($status, [InitiativeStatus::Completed, InitiativeStatus::Canceled], true));
})->with(InitiativeStatus::cases());

test('the table covers every initiative status, in order', function () use ($statuses) {
    expect(array_column($statuses, 1))->toBe(InitiativeStatus::cases());
});
