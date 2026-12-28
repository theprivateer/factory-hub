<?php

use App\Enums\IssueStatus;
use App\Enums\StatusType;

$statuses = [
    ['triage', IssueStatus::Triage, 'Triage', StatusType::Triage],
    ['backlog', IssueStatus::Backlog, 'Backlog', StatusType::Backlog],
    ['todo', IssueStatus::Todo, 'Todo', StatusType::Unstarted],
    ['in_progress', IssueStatus::InProgress, 'In Progress', StatusType::Started],
    ['in_review', IssueStatus::InReview, 'In Review', StatusType::Started],
    ['done', IssueStatus::Done, 'Done', StatusType::Completed],
    ['canceled', IssueStatus::Canceled, 'Canceled', StatusType::Canceled],
    ['duplicate', IssueStatus::Duplicate, 'Duplicate', StatusType::Duplicate],
];

test('each status has its value, label and type', function (string $value, IssueStatus $status, string $label, StatusType $type) {
    expect($status->value)->toBe($value)
        ->and($status->label())->toBe($label)
        ->and($status->type())->toBe($type);
})->with($statuses);

test('only Done, Canceled and Duplicate are closed', function (IssueStatus $status) {
    expect($status->isClosed())->toBe(in_array($status, [IssueStatus::Done, IssueStatus::Canceled, IssueStatus::Duplicate], true));
})->with(IssueStatus::cases());

test("every status but Canceled and Duplicate counts towards an initiative's progress", function (IssueStatus $status) {
    expect($status->countsTowardsProgress())->toBe(! in_array($status, [IssueStatus::Canceled, IssueStatus::Duplicate], true));
})->with(IssueStatus::cases());

test('the table covers every status, in order', function () use ($statuses) {
    expect(array_column($statuses, 1))->toBe(IssueStatus::cases());
});
