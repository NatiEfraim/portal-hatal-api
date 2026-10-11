<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\User;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Passport\ClientRepository;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase;

    private const COOKIE = 'portal_token';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
        config(['auth.access_token_name' => self::COOKIE]);
        app(ClientRepository::class)->createPersonalAccessGrantClient('Personal', 'users');
    }

    private function makeUser(string $number, Role $role): User
    {
        $user = User::create(['personal_number' => $number, 'full_name' => 'Test ' . $number]);
        $user->assignRole($role);
        return $user;
    }

    private function tokenCookie($response): ?string
    {
        $cookie = collect($response->headers->getCookies())->first(fn ($c) => $c->getName() === self::COOKIE);
        return $cookie?->getValue();
    }

    public function test_admin_login_returns_a_token_cookie_that_authenticates(): void
    {
        $this->makeUser('1234567', Role::ADMIN);

        $response = $this->postJson('/api/login', ['personal_number' => '1234567'])->assertOk();
        $token = $this->tokenCookie($response);
        $this->assertNotEmpty($token);

        $this->call('GET', '/api/user', [], [self::COOKIE => $token], [], ['HTTP_ACCEPT' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.personal_number', '1234567')
            ->assertJsonPath('data.role.0', 'admin');
    }

    public function test_archive_viewer_receives_a_token(): void
    {
        $this->makeUser('2345678', Role::ARCHIVE_VIEWER);

        $response = $this->postJson('/api/login', ['personal_number' => '2345678'])->assertOk();

        $this->assertNotEmpty($this->tokenCookie($response));
    }

    public function test_regular_and_unknown_users_get_no_token(): void
    {
        $this->makeUser('3456789', Role::USER);

        foreach (['3456789', '9999999'] as $number) {
            $response = $this->postJson('/api/login', ['personal_number' => $number])->assertOk();
            $this->assertNull($this->tokenCookie($response));
            $this->assertNull($response->json('user'));
        }
    }

    public function test_malformed_personal_number_is_rejected(): void
    {
        $this->postJson('/api/login', ['personal_number' => '12'])->assertStatus(400);
        $this->postJson('/api/login', [])->assertStatus(400);
    }

    public function test_upgrade_migration_rebuilds_old_passport_tables_and_keeps_the_personal_client(): void
    {
        foreach (['oauth_device_codes', 'oauth_refresh_tokens', 'oauth_access_tokens', 'oauth_auth_codes', 'oauth_clients'] as $table) {
            Schema::dropIfExists($table);
        }
        foreach (glob(database_path('migrations/2024_09_17_0820*_create_oauth_*.php')) as $file) {
            (require $file)->up();
        }
        DB::table('oauth_clients')->insert([
            'name' => 'Legacy personal', 'provider' => 'users', 'redirect' => 'http://localhost',
            'personal_access_client' => true, 'password_client' => false, 'revoked' => false,
        ]);

        (require database_path('migrations/2026_10_08_090000_upgrade_passport_tables_to_v13.php'))->up();

        $this->assertFalse(Schema::hasColumn('oauth_clients', 'redirect'));
        $this->assertTrue(Schema::hasColumn('oauth_clients', 'grant_types'));
        $this->assertFalse(Schema::hasTable('oauth_personal_access_clients'));
        $client = DB::table('oauth_clients')->first();
        $this->assertSame('Legacy personal', $client->name);
        $this->assertStringContainsString('personal_access', $client->grant_types);

        $this->makeUser('1234567', Role::ADMIN);
        $this->assertNotEmpty($this->tokenCookie($this->postJson('/api/login', ['personal_number' => '1234567'])->assertOk()));
    }

    public function test_upgrade_migration_does_nothing_on_the_new_layout(): void
    {
        $before = DB::table('oauth_clients')->count();

        (require database_path('migrations/2026_10_08_090000_upgrade_passport_tables_to_v13.php'))->up();

        $this->assertSame($before, DB::table('oauth_clients')->count());
    }

    public function test_user_endpoint_requires_a_token(): void
    {
        $this->getJson('/api/user')->assertUnauthorized();
    }
}
