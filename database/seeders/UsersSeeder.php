<?php

namespace Database\Seeders;

use App\Enums\Role;
use App\Models\Hero;
use App\Models\User;
use Database\Seeders\Concerns\SeedsImages;
use Illuminate\Database\Seeder;

class UsersSeeder extends Seeder
{
    use SeedsImages;

    public function run(): void
    {
        $users = [
            ['personal_number' => '99804761', 'personal_id' => '206094468', 'full_name' => 'רועי סחייק', 'role' => Role::ADMIN],
            ['personal_number' => '99810738', 'personal_id' => '315552810', 'full_name' => 'נתנאל רפאל אפרים', 'role' => Role::ADMIN],
            ['personal_number' => '99802210', 'personal_id' => '057723439', 'full_name' => 'משה כרמל', 'role' => Role::ADMIN],
            ['personal_number' => '99801758', 'full_name' => 'לירן אסלן', 'role' => Role::ARCHIVE_VIEWER],
            ['personal_number' => '99815080', 'personal_id' => '325639797', 'full_name' => 'ליאון לב', 'role' => Role::USER],
            ['personal_number' => '99815386', 'full_name' => 'דניאל יצחק קם', 'role' => Role::ARCHIVE_VIEWER],
        ];

        foreach ($users as $data) {
            // the core users are also created by the sync_roles_permissions_and_core_users and set_admin_users migrations
            $user = User::firstOrCreate(
                ['personal_number' => $data['personal_number']],
                ['full_name' => $data['full_name'], 'personal_id' => $data['personal_id'] ?? null]
            );
            $user->syncRoles([$data['role']]);
        }

        $image = $this->seedImage('Hatal1.png', 'hero');

        Hero::create([
            'full_name' => 'שלמה העברי',
            'image_id' => $image->id,
        ]);
    }
}
