<?php

namespace Database\Seeders;

use App\Enums\Role;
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

        $this->seedAdmin('Test User', 'test@example.com');

        $this->seedProjects();

        $this->call(LabelSeeder::class);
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
