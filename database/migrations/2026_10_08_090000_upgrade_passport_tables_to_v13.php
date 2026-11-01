<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Passport\ClientRepository;

return new class extends Migration
{
    private const OAUTH_TABLES = [
        'oauth_device_codes',
        'oauth_personal_access_clients',
        'oauth_refresh_tokens',
        'oauth_access_tokens',
        'oauth_auth_codes',
        'oauth_clients',
    ];

    /** Rebuilds the oauth tables for Passport 13 and recreates the personal access client; existing tokens are lost. */
    public function up(): void
    {
        if (!Schema::hasColumn('oauth_clients', 'redirect')) {
            return;
        }

        $personal = DB::table('oauth_clients')
            ->where('personal_access_client', true)
            ->where('revoked', false)
            ->first();

        foreach (self::OAUTH_TABLES as $table) {
            Schema::dropIfExists($table);
        }

        $files = glob(base_path('vendor/laravel/passport/database/migrations/*.php'));
        sort($files);
        foreach ($files as $file) {
            (require $file)->up();
        }

        if ($personal) {
            app(ClientRepository::class)->createPersonalAccessGrantClient($personal->name, $personal->provider ?: 'users');
        }
    }

    /** Not reversible: the old numeric client ids and tokens are gone. */
    public function down(): void {}
};
