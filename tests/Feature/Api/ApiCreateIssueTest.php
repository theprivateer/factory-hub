<?php

use App\Models\Issue;
use App\Models\Label;
use App\Models\LabelGroup;
use App\Models\Program;
use App\Models\Project;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    Project::factory()->create(['key' => 'HUB', 'name' => 'Hub']);
    Project::factory()->create(['key' => 'SHED', 'name' => 'Shed']);
    $this->token = mcpToken();
    $this->program = Program::query()->sole();
    $this->person = User::factory()->create(['name' => 'Ada Member', 'email' => 'ada@example.com']);
    config(['hub.admin.email' => 'ada@example.com']);
    $this->rae = ['reporter_email' => 'rae@example.com', 'reporter_name' => 'Rae Reporter'];
    $this->create = fn (array $arguments = []) => askApi($this->token, 'POST', 'issues', ['project' => 'HUB', 'title' => 'The kettle leaks', ...$arguments]);

    Label::factory()->inGroup($type = LabelGroup::factory()->pickOne()->create(['name' => 'Type']))->create(['name' => 'Bug']);
    Label::factory()->inGroup($type)->create(['name' => 'Feature']);
    Label::factory()->create(['name' => 'agent-ready']);
    Label::factory()->retired()->create(['name' => 'old']);

    $this->nothingMade = fn (): bool => Issue::query()->count() === 0 && User::query()->count() === 1;
});

test('an issue with everything, made by the program and reported by someone new', function () {
    $response = ($this->create)([
        'project' => ' hub ',
        'title' => '  The kettle leaks ',
        'description' => "It drips.\r\n",
        'labels' => ['bug', 'agent-ready'],
        'key' => 'report-7',
        ...$this->rae,
    ])->assertCreated();

    expect($response->json())->toBe([
        'id' => 'HUB-1',
        'title' => 'The kettle leaks',
        'url' => url('/issues/HUB-1'),
        'status' => 'Triage',
        'status_type' => 'triage',
        'priority' => 'No priority',
        'labels' => [['name' => 'agent-ready', 'group' => null], ['name' => 'Bug', 'group' => 'Type']],
        'initiative' => null,
        'parent' => null,
        'links' => ['related' => [], 'blocks' => [], 'blocked_by' => [], 'duplicate_of' => [], 'duplicated_by' => []],
        'branch' => 'feature/hub-1-the-kettle-leaks',
        'reporter' => ['name' => 'Rae Reporter'],
        'created' => true,
        'person_added' => true,
    ]);

    $issue = Issue::query()->sole();
    expect($issue->actor->is($this->program))->toBeTrue()
        ->and($issue->description)->toBe('It drips.')
        ->and($issue->reporter->email)->toBe('rae@example.com');
});

test('a project and a title are enough, and null is the same as not given', function () {
    ($this->create)(['description' => null, 'labels' => null, 'reporter_email' => null, 'reporter_name' => null, 'key' => null])
        ->assertCreated()
        ->assertJsonPath('reporter.name', 'Ada Member')
        ->assertJsonPath('person_added', false);
    ($this->create)(['labels' => [], 'description' => ''])->assertCreated()->assertJsonPath('id', 'HUB-2');
});

test('the same call again with a key never makes a second issue, or adds anyone', function () {
    ($this->create)(['key' => 'report-7'])->assertCreated();
    ($this->create)(['key' => 'report-7', ...$this->rae])->assertOk()->assertJsonPath('created', false)->assertJsonPath('person_added', false);
    toolData($this->token, 'update_issue', ['id' => 'HUB-1', 'title' => 'The kettle drips', 'status' => 'Done']);

    ($this->create)(['key' => 'report-7', ...$this->rae])
        ->assertOk()
        ->assertJsonPath('id', 'HUB-1')
        ->assertJsonPath('status', 'Done')
        ->assertJsonPath('created', false);
    ($this->create)(['key' => 'report-7', 'title' => 'The tap drips', ...$this->rae])
        ->assertUnprocessable()
        ->assertJsonPath('errors.key.0', "That key has already made HUB-1. If this is the same issue, it's there already. If not, give another key.");

    expect(Issue::query()->count())->toBe(1)
        ->and(User::query()->count())->toBe(1);
});

test('a blank address, a name with no address and a blank key are refused', function (array $arguments, string $argument, string $message) {
    ($this->create)($arguments)->assertUnprocessable()->assertJsonPath("errors.{$argument}.0", $message);

    expect(($this->nothingMade)())->toBeTrue();
})->with(function (): array {
    $address = "reporter_email can't be blank. Leave it out for the usual reporter.";
    $name = 'reporter_name needs reporter_email, which is how Hub finds a person. Give both, or neither.';
    $key = "key can't be blank. Give your own text for this one issue, such as a report's number, or leave it out.";

    return [
        'an empty address' => [['reporter_email' => ''], 'reporter_email', $address],
        'an address of spaces' => [['reporter_email' => "  \t", 'reporter_name' => 'Rae'], 'reporter_email', $address],
        'a name alone' => [['reporter_name' => 'Rae'], 'reporter_name', $name],
        'an empty name alone' => [['reporter_name' => ''], 'reporter_name', $name],
        'an empty key' => [['key' => ''], 'key', $key],
        'a key of spaces' => [['key' => '  '], 'key', $key],
    ];
});

test('a blank address in a form is refused too', function () {
    asANewRequest();

    $this->post('/api/v1/issues', ['project' => 'HUB', 'title' => 'The kettle leaks', 'reporter_email' => ''], ['Authorization' => "Bearer {$this->token}"])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('reporter_email');

    expect(($this->nothingMade)())->toBeTrue();
});

test('a label that cannot be added makes nothing', function (mixed $labels, string $message) {
    ($this->create)(['labels' => $labels, ...$this->rae])
        ->assertUnprocessable()
        ->assertJsonPath('errors.labels.0', $message);

    expect(($this->nothingMade)())->toBeTrue();
})->with(function (): array {
    $list = 'labels is a list of up to 20 label names. GET /api/v1/labels lists them.';

    return [
        'an unknown one' => [['Bug', 'kettle'], 'There\'s no label "kettle". GET /api/v1/labels lists them.'],
        'a null byte' => [["Bug\0"], "There's no label \"Bug\0\". GET /api/v1/labels lists them."],
        'a retired one' => [['old'], "old is retired and can't be added."],
        'a second pick-one' => [['Bug', 'Feature'], 'An issue can have only one Type label: Bug and Feature.'],
        'text' => ['Bug', $list],
        'blank text' => ['', $list],
        'an object' => [['a' => 'Bug'], $list],
        'a number' => [[1], $list],
        'twenty-one' => [array_fill(0, 21, 'Bug'), $list],
    ];
});

test('wrong arguments are refused and make nothing', function (array $arguments, string $argument) {
    ($this->create)($arguments)->assertUnprocessable()->assertJsonValidationErrors($argument);

    expect(($this->nothingMade)())->toBeTrue();
})->with([
    'no project' => [['project' => null], 'project'],
    'a blank project' => [['project' => ''], 'project'],
    'an unknown project' => [['project' => 'NOPE'], 'project'],
    'no title' => [['title' => null], 'title'],
    'a blank title' => [['title' => '  '], 'title'],
    'a title too long' => [['title' => str_repeat('a', 256)], 'title'],
    'a description too long' => [['description' => str_repeat('a', 100_001)], 'description'],
    'a description in a list' => [['description' => ['a']], 'description'],
    'a key too long' => [['key' => str_repeat('a', 256)], 'key'],
    'a status' => [['status' => 'Done'], 'status'],
    'a priority' => [['priority' => 'Urgent'], 'priority'],
    'links' => [['links' => []], 'links'],
]);

test('anything in the address of a POST is refused, without being repeated', function (string $query) {
    $response = askApi($this->token, 'POST', "issues?{$query}", ['project' => 'HUB', 'title' => 'The kettle leaks'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('query');

    expect($response->getContent())->not->toContain('rae')
        ->and(($this->nothingMade)())->toBeTrue();
})->with([
    'an argument' => ['reporter_email=rae@example.com'],
    'an address on its own' => ['rae@example.com'],
    'bad UTF-8' => ['rae=%FF'],
    'another method' => ['_method=GET&reporter_email=rae@example.com'],
]);

test('a body that cannot be read is refused', function (string|array $body, string $type, string $argument) {
    asANewRequest();

    // A test doesn't read a form's body as PHP does, so a form is given as what PHP would make of it.
    $response = $this->call('POST', '/api/v1/issues', is_array($body) ? $body : [], server: [
        'HTTP_AUTHORIZATION' => "Bearer {$this->token}", 'CONTENT_TYPE' => $type, 'HTTP_ACCEPT' => 'text/html',
    ], content: is_array($body) ? '' : $body);

    $response->assertUnprocessable()->assertJsonValidationErrors($argument);
    expect($response->getContent())->not->toContain('example.com')
        ->and(($this->nothingMade)())->toBeTrue();
})->with([
    'broken JSON' => ['{"project":"HUB","reporter_email":"rae@example.com"', 'application/json', 'body'],
    'bad UTF-8 in JSON' => ["{\"project\":\"HUB\",\"title\":\"\xFF\"}", 'application/json', 'body'],
    'a list' => ['["rae@example.com"]', 'application/json', 'body'],
    'a number' => ['5', 'application/json', 'body'],
    'bad UTF-8 in a form' => [['project' => 'HUB', 'title' => "\xFF"], 'application/x-www-form-urlencoded', 'argument'],
    // Sent as a form, the whole body is one argument's name.
    'JSON sent as a form' => [['{"project":"HUB","reporter_email":"rae@example_com"}' => ''], 'application/x-www-form-urlencoded', 'argument'],
]);

test('no reply holds an address', function (array $arguments) {
    expect(($this->create)($arguments)->getContent())->not->toContain('@')
        ->and(($this->create)($arguments)->getContent())->not->toContain('example.com');
})->with([
    'new' => [['reporter_email' => 'rae@example.com', 'reporter_name' => 'Rae']],
    'existing' => [['reporter_email' => 'ada@example.com']],
    'malformed' => [['reporter_email' => 'rae@@example.com', 'reporter_name' => 'Rae']],
    'too long' => [['reporter_email' => str_repeat('a', 250).'@example.com', 'reporter_name' => 'Rae']],
    'in a list' => [['reporter_email' => ['rae@example.com'], 'reporter_name' => 'Rae']],
    'as the name' => [['reporter_email' => 'rae@example.com', 'reporter_name' => 'rae@example.com']],
    'as the name, with no address' => [['reporter_name' => 'rae@example.com']],
    "as an argument's name" => [['rae@example.com' => 'Rae']],
]);

test('a database error logs neither the address nor the name, even in its trace', function (array $email) {
    config(['app.debug' => false]);
    $logged = [];
    Event::listen(function (MessageLogged $message) use (&$logged): void {
        $logged[] = $message->message.' '.($message->context['exception'] ?? '');
    });
    Schema::table('users', fn (Blueprint $table) => $table->renameColumn('email', 'renamed'));

    // With this off, a trace shows the first 15 characters of each argument. PHP's production settings turn it on.
    $ignoresArguments = ini_set('zend.exception_ignore_args', '0');

    try {
        $response = ($this->create)(['reporter_email' => $email[0], 'reporter_name' => 'Rae Reporter']);
    } finally {
        ini_set('zend.exception_ignore_args', (string) $ignoresArguments);
    }

    $response->assertInternalServerError()->assertExactJson(['message' => 'Server Error']);
    expect($logged)->toHaveCount(1)
        ->and($logged[0])->toContain('SQL: select * from "users"', 'FindOrAddPerson->handle(Object(App\\Models\\Program), ')
        ->and(str_contains($logged[0], mb_substr($email[0], 0, 15)))->toBeFalse('The log has the address.')
        ->and(str_contains($logged[0], 'Rae Reporter'))->toBeFalse('The log has the name.');
})->with([
    // In lists, as this test is in the trace too.
    'an address a trace would show whole' => [['rae@example.com']],
    'a longer one' => [['rae.the.reporter@example.com']],
]);
