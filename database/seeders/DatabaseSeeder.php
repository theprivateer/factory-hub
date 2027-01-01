<?php

namespace Database\Seeders;

use App\Enums\Role;
use App\Models\Program;
use App\Models\Project;
use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $this->seedConfiguredAdmin();

        // Nobody can receive mail there, but on the server it would be a second admin.
        if (! app()->isProduction()) {
            $this->seedAdmin('Test User', 'test@example.com');
        }

        $this->seedProjects();

        $this->call(LabelSeeder::class);

        $this->seedPrograms();
    }

    /**
     * Seed the programs that connect to Hub, found by their name. They get no tokens: make those with program:token.
     */
    protected function seedPrograms(): void
    {
        foreach (['Factory', 'Capture processor', 'Caitlin'] as $name) {
            Program::query()->firstOrCreate(['name' => $name]);
        }
    }

    /**
     * Seed the projects Phil works in, found by their key.
     */
    protected function seedProjects(): void
    {
        $projects = [
            'CTLN' => 'Caitlin',
            'SEC' => 'Second Brain',
            'FAC' => 'Software Factory',
            'WEB' => 'Website',
            'SUB' => 'Subworthy',
            'HUB' => 'Hub',
        ];

        foreach ($projects as $key => $name) {
            Project::query()->updateOrCreate(['key' => $key], ['name' => $name]);
        }
    }

    /**
     * Seed the admin named by HUB_ADMIN_NAME and HUB_ADMIN_EMAIL, when there is one.
     */
    protected function seedConfiguredAdmin(): void
    {
        $email = trim((string) config('hub.admin.email'));

        if ($email === '') {
            return;
        }

        $name = trim((string) config('hub.admin.name'));

        $this->seedAdmin($name !== '' ? $name : Str::before($email, '@'), $email);
    }

    /**
     * Make or update an admin, found by their normalised email address.
     */
    protected function seedAdmin(string $name, string $email): void
    {
        User::query()->updateOrCreate(
            ['email' => User::normaliseEmail($email)],
            ['name' => $name, 'role' => Role::Admin],
        );
    }
}
