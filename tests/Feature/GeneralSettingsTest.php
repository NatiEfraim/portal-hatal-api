<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\User;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;
use Tests\TestCase;

class GeneralSettingsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
    }

    private function actAs(Role $role): void
    {
        $user = User::create(['personal_number' => '1000001', 'full_name' => $role->value]);
        $user->assignRole($role);
        Passport::actingAs($user);
    }

    public function test_an_admin_saves_the_general_settings_and_anyone_reads_them(): void
    {
        $this->actAs(Role::ADMIN);

        $this->putJson('/api/general', ['content' => [['title' => 'כותרת']], 'type' => 'docs'])->assertOk();
        $this->putJson('/api/general', ['content' => [['title' => 'כותרת חדשה']], 'type' => 'docs'])->assertOk();

        $this->getJson('/api/general')
            ->assertOk()
            ->assertJsonPath('type', 'docs')
            ->assertJsonPath('content.0.title', 'כותרת חדשה');
    }

    public function test_only_an_admin_can_save_the_general_settings(): void
    {
        $this->actAs(Role::USER);

        $this->putJson('/api/general', ['content' => [['title' => 'x']], 'type' => 'docs'])->assertForbidden();
    }

    public function test_the_general_settings_need_content_and_a_type(): void
    {
        $this->actAs(Role::ADMIN);

        $this->putJson('/api/general', ['type' => 'docs'])->assertUnprocessable();
        $this->putJson('/api/general', ['content' => [['title' => 'x']]])->assertUnprocessable();
    }
}
