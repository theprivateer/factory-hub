<?php

use App\Actions\Issues\TriageIssue;
use App\Enums\IssueStatus;
use App\Models\Issue;
use App\Models\IssueStatusChange;
use App\Models\Program;
use Illuminate\Validation\ValidationException;

test('a program can triage an issue, and is kept as the actor', function () {
    $program = Program::factory()->create();
    $issue = Issue::factory()->create();

    $moved = app(TriageIssue::class)->handle($program, $issue, IssueStatus::Todo);

    expect($moved->status)->toBe(IssueStatus::Todo)
        ->and(IssueStatusChange::query()->sole()->actor->is($program))->toBeTrue();
});

test('the status is read from the database, not the model passed in', function () {
    $issue = Issue::factory()->create();
    Issue::query()->whereKey($issue->id)->update(['status' => IssueStatus::InReview]);

    expect(fn () => app(TriageIssue::class)->handle(Program::factory()->create(), $issue, IssueStatus::Backlog))
        ->toThrow(ValidationException::class, "{$issue->identifier()} is already in In Review, so it wasn't moved.");

    expect($issue->fresh()->status)->toBe(IssueStatus::InReview)
        ->and(IssueStatusChange::query()->count())->toBe(0);
});

test('a status triage does not offer, or Duplicate with no original, changes nothing', function (IssueStatus $status, string $message) {
    $issue = Issue::factory()->create();

    expect(fn () => app(TriageIssue::class)->handle(Program::factory()->create(), $issue, $status))
        ->toThrow(ValidationException::class, $message);

    expect($issue->fresh()->status)->toBe(IssueStatus::Triage)
        ->and(IssueStatusChange::query()->count())->toBe(0);
})->with([
    [IssueStatus::Triage, 'Triage can move an issue only to'],
    [IssueStatus::InProgress, 'Triage can move an issue only to'],
    [IssueStatus::InReview, 'Triage can move an issue only to'],
    [IssueStatus::Done, 'Triage can move an issue only to'],
    [IssueStatus::Duplicate, "Say which issue it's a duplicate of."],
]);
