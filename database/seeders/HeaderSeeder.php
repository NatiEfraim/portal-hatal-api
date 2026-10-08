<?php

namespace Database\Seeders;

use App\Models\Header;
use Database\Seeders\Concerns\SeedsImages;
use Illuminate\Database\Seeder;

class HeaderSeeder extends Seeder
{
    use SeedsImages;

    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $files = [
            "hatal-inside-white1.png",
            "Hatal1.png",
            "Atal_logo1.png",
            "zroa-hayabasha1.png",
        ];

        $icons = [];
        foreach ($files as $index => $file) {
            $createdImage = $this->seedImage($file, "header_" . ($index + 1));
            $icons[] = ["position" => (string)($index + 1), "id" => $createdImage->id];
        }
        Header::create(["icons" => $icons, "description" => "עליונות טכנולוגית "]);
    }
}
