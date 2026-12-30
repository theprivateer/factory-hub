<?php

namespace App\Mcp\Tools;

use App\Actions\Issues\CreateIssueWithLinks;
use App\Enums\IssuePriority;
use App\Enums\IssueStatus;
use App\Http\Resources\IssueResource;
use App\Mcp\Concerns\ActsAsCaller;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('create_issue')]
#[Description('Makes an issue in a project, with its labels, parent and links. Everything in a call happens together, or none of it when any part is refused. Give key, your own text for this one issue: the same call sent again with it gives back the issue it made, and never makes a second. If an answer is lost and you gave no key, look for the issue with list_issues, by title and created_since, before you send it again. The reply shows the issue as it is, whether it was created, and whether its reporter was added to Hub.')]
#[IsReadOnly(false)]
#[IsDestructive(false)]
#[IsIdempotent(false)]
#[IsOpenWorld(false)]
class CreateIssue extends HubTool
{
    use ActsAsCaller;

    /**
     * The longest key, name or address, in characters.
     */
    private const int MAX_SHORT_TEXT = 255;

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'project' => $schema->string()->description("The project's key, such as HUB.")->required(),
            'title' => $schema->string()->description('The title, up to 255 characters.')->required(),
            'description' => $schema->string()->description('The description, in Markdown.'),
            'status' => $schema->string()
                ->enum($this->statusNames($this->startingStatuses()))
                ->description("Triage unless given, for someone to look at. A duplicate can't be made as one: create it, then call update_issue with duplicate_of."),
            'priority' => $schema->string()
                ->enum([...array_column(IssuePriority::cases(), 'name'), IssuePriority::None->label()])
                ->description('None and No priority are the same, and what it has unless given.'),
            'labels' => $schema->array()->items($schema->string())
                ->description('Up to '.self::MAX_LABELS_CHANGED.' label names. A group that allows one label refuses a second.'),
            'initiative' => $schema->integer()->description('The id of an initiative in the same project, such as 3.'),
            'parent' => $schema->string()->description('The id of the issue to make this one a sub-issue of.'),
            'links' => $this->linksSchema($schema, 'Links to other issues, up to '.self::MAX_LINKS.' in all, with the same keys as the links in get_issue.'),
            'reporter_email' => $schema->string()->description("The email address of the person the issue came from. Without it, the reporter is the person who connected or, for a program, Hub's default. Only a program or an admin can give the address of someone who isn't in Hub: it adds them, and they can then sign in."),
            'reporter_name' => $schema->string()->description("The reporter's name, to add someone who isn't in Hub yet. It changes nothing for someone who is."),
            'key' => $schema->string()->description("Your own text for this one issue, up to 255 characters, such as a report's number. Use another for each issue."),
        ];
    }

    protected function answer(Request $request): ResponseFactory
    {
        $actor = $this->actor($request);
        $project = $this->project($request) ?? throw $this->refusal("Give project: a project's key, such as HUB. Use list_projects to see them.");
        $title = $this->givenText($request, 'title') ?? throw $this->refusal('Give title: a few words that say what the issue is about.');
        [$reporterEmail, $reporterName] = $this->givenReporter($request);

        ['issue' => $issue, 'created' => $created, 'personAdded' => $personAdded] = app(CreateIssueWithLinks::class)->handle(
            actor: $actor,
            project: $project,
            title: $title,
            description: $this->givenText($request, 'description'),
            status: $this->startingStatus($request),
            priority: $this->priority($request) ?? IssuePriority::None,
            initiative: $request->get('initiative') === null ? null : $this->initiative($request, 'initiative'),
            parent: $request->get('parent') === null ? null : $this->issue($request, 'parent'),
            labels: $this->namedLabels($request, 'labels', self::MAX_LABELS_CHANGED),
            links: $this->links($request, 'links'),
            reporterEmail: $reporterEmail,
            reporterName: $reporterName,
            key: $this->givenKey($request),
        );

        $summary = $created
            ? "Created {$issue->identifier()}: {$issue->title}. Reporter: {$issue->reporter->name}".($personAdded ? ', who was added to Hub.' : '.')
            : "{$issue->identifier()} was already made with this key, so nothing was made or changed.";

        return $this->reply($summary, [
            ...$this->shown($issue),
            'links' => IssueResource::linksOf($issue),
            'branch' => $issue->branchName(),
            'reporter' => ['name' => $issue->reporter->name],
            'created' => $created,
            'person_added' => $personAdded,
        ]);
    }

    /**
     * @return list<IssueStatus>
     */
    private function startingStatuses(): array
    {
        return array_filter(IssueStatus::cases(), fn (IssueStatus $status): bool => $status !== IssueStatus::Duplicate);
    }

    /**
     * @throws ValidationException
     */
    private function startingStatus(Request $request): IssueStatus
    {
        $given = $request->get('status');

        if ($given === IssueStatus::Duplicate->label()) {
            throw $this->refusal("A new issue can't start as Duplicate. Create it, then call update_issue with duplicate_of.");
        }

        return $given === null ? IssueStatus::Triage : $this->statusNamed($given, $this->startingStatuses());
    }

    /**
     * The reporter's address and name. No refusal repeats either, since the name could be an address too.
     *
     * @return array{string|null, string|null}
     *
     * @throws ValidationException
     */
    private function givenReporter(Request $request): array
    {
        $email = $this->givenText($request, 'reporter_email', self::MAX_SHORT_TEXT);
        $name = $this->givenText($request, 'reporter_name', self::MAX_SHORT_TEXT);

        if ($email !== null && User::normaliseEmail($email) === '') {
            throw $this->refusal("reporter_email can't be blank. Leave it out for the usual reporter.");
        }

        if ($name !== null && $email === null) {
            throw $this->refusal('reporter_name needs reporter_email, which is how Hub finds a person. Give both, or neither.');
        }

        return [$email, $name];
    }

    /**
     * @throws ValidationException
     */
    private function givenKey(Request $request): ?string
    {
        $key = $this->givenText($request, 'key', self::MAX_SHORT_TEXT);

        if ($key !== null && trim($key) === '') {
            throw $this->refusal("key can't be blank. Give your own text for this one issue, such as a report's number, or leave it out.");
        }

        return $key;
    }
}
