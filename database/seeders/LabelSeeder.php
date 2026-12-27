<?php

namespace Database\Seeders;

use App\Enums\LabelGroupType;
use App\Models\Label;
use App\Models\LabelGroup;
use Illuminate\Database\Seeder;

/**
 * Today's labels and groups, as they were in Linear. Found by name, so running it again changes nothing and never
 * un-retires a label.
 */
class LabelSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        foreach ($this->groups() as $group) {
            $model = LabelGroup::query()->updateOrCreate(
                ['name' => $group['name']],
                ['type' => $group['type'], 'colour' => $group['colour'], 'description' => $group['description']],
            );

            foreach ($group['labels'] as $label) {
                $this->seedLabel($label, $model);
            }
        }

        foreach ($this->ungroupedLabels() as $label) {
            $this->seedLabel($label, null);
        }
    }

    /**
     * @param  array{name: string, colour: string, description: string|null}  $label
     */
    protected function seedLabel(array $label, ?LabelGroup $group): void
    {
        Label::query()->updateOrCreate(
            ['name' => $label['name']],
            [
                'label_group_id' => $group?->id,
                'colour' => $label['colour'],
                'description' => $label['description'],
            ],
        );
    }

    /**
     * @return list<array{name: string, type: LabelGroupType, colour: string, description: string, labels: list<array{name: string, colour: string, description: string|null}>}>
     */
    protected function groups(): array
    {
        $areas = [
            'Chat apps (MCP)', 'Settings & accounts', 'Approvals & notifications', 'Family context', 'Email',
            'Documents', 'Meals & specials', 'Shopping', 'Chores & routines', 'Tasks', 'Calendar', 'Chat',
            'Today & overviews',
        ];

        return [
            [
                'name' => 'Type',
                'type' => LabelGroupType::PickOne,
                'colour' => '#95A2B3',
                'description' => 'What kind of issue this is. One per issue.',
                'labels' => [
                    ['name' => 'Feature', 'colour' => '#BB87FC', 'description' => 'Something new.'],
                    ['name' => 'Improvement', 'colour' => '#4EA7FC', 'description' => 'Something that already exists, done better.'],
                    ['name' => 'Bug', 'colour' => '#EB5757', 'description' => "Something that used to work, or should work, doesn't."],
                ],
            ],
            [
                'name' => 'Platform',
                'type' => LabelGroupType::PickAny,
                'colour' => '#5E6AD2',
                'description' => 'Where it shows up. Apply both Web and iOS when it affects both.',
                'labels' => [
                    ['name' => 'Web', 'colour' => '#5E6AD2', 'description' => 'The website (family.philstephens.com).'],
                    ['name' => 'iOS', 'colour' => '#26B5CE', 'description' => 'The iPhone and iPad app.'],
                ],
            ],
            [
                'name' => 'Area',
                'type' => LabelGroupType::PickAny,
                'colour' => '#4CB782',
                'description' => "Which part of Caitlin it's about.",
                'labels' => array_map(
                    fn (string $name): array => ['name' => $name, 'colour' => '#4CB782', 'description' => null],
                    $areas,
                ),
            ],
        ];
    }

    /**
     * @return list<array{name: string, colour: string, description: string}>
     */
    protected function ungroupedLabels(): array
    {
        return [
            ['name' => 'agent-ready', 'colour' => '#000000', 'description' => 'Triaged, with clear acceptance criteria: Claude may pick this up and work on it. Only Phil applies it.'],
            ['name' => 'agent-run-blocked', 'colour' => '#EB5757', 'description' => "An unattended linear-pickup run got stuck or had questions on this issue; see its comment. Phil clears it when it's ready again."],
            ['name' => 'voice-memo', 'colour' => '#F2994A', 'description' => "Drafted by the capture processor from Phil's voice memos and notes. Lands in Triage for Phil to accept, edit or decline."],
            ['name' => 'user-reported', 'colour' => '#26B5CE', 'description' => 'Made from a report a family member sent through Caitlin (website, app, chat or a chat app).'],
            ['name' => 'Technical health', 'colour' => '#27AE60', 'description' => 'Improves maintainability, recovery or operations without adding a household capability.'],
            ['name' => 'Decision', 'colour' => '#F2C94C', 'description' => 'Requires a product or architecture choice.'],
            ['name' => 'Privacy', 'colour' => '#EB5757', 'description' => 'Changes a private or shared visibility boundary.'],
        ];
    }
}
