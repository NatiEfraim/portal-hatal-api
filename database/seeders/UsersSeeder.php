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

    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $users = [
            ['personal_number' => '9782125', 'full_name' => 'רועי סחייק', 'role' => Role::ADMIN],
            ['personal_number' => '9810738', 'full_name' => 'נתנאל אפרים', 'role' => Role::ADMIN],
            ['personal_number' => '9825142', 'full_name' => 'קארין יעקב', 'role' => Role::ADMIN],
            ['personal_number' => '5241202', 'full_name' => 'ליאון לב', 'role' => Role::USER],
            ['personal_number' => '9842512', 'full_name' => 'מתנאל ממן', 'role' => Role::USER],
        ];

        foreach ($users as $data) {
            $user = User::create([
                'personal_number' => $data['personal_number'],
                'full_name' => $data['full_name'],
            ]);
            $user->assignRole($data['role']);
        }

        $image = $this->seedImage('Hatal1.png', 'hero');

        Hero::create([
            'full_name' => 'שלמה העברי',
            'image_id' => $image->id,
        ]);
    }
}
