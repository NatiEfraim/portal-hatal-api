<?php

namespace Database\Seeders;

use App\Models\Website;
use Database\Seeders\Concerns\SeedsImages;
use Illuminate\Database\Seeder;

class WebsitesSeeder extends Seeder
{
    use SeedsImages;

    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $websites = [
            ['name' => 'Class', 'link' => 'https://www.Class.com/', 'image' => 'hatal-inside-white1.png'],
            ['name' => 'Ibiza', 'link' => 'https://www.Ibiza.com/', 'image' => 'Hatal1.png'],
            ['name' => 'Inzim', 'link' => 'https://www.Inzim.com/', 'image' => 'Atal_logo1.png'],
            ['name' => 'Lo yodea', 'link' => 'https://www.Loyodea.com/', 'image' => 'zroa-hayabasha1.png'],
            ['name' => 'Ronaldinio', 'link' => 'https://www.Ronaldinio.com/', 'image' => 'hatal-inside-white1.png'],
            ['name' => 'Raccoon', 'link' => 'https://www.Raccoon.com/', 'image' => 'Hatal1.png'],
            ['name' => 'Mathematics', 'link' => 'https://www.Mathematics.com/', 'image' => 'Atal_logo1.png'],
        ];

        foreach ($websites as $position => $website) {
            $image = $this->seedImage($website['image'], "website_{$position}");

            Website::create([
                'name' => $website['name'],
                'description' => "מערכת לניהול אתרים פוריל",
                'link' => $website['link'],
                'image_id' => $image->id,
                'position' => $position,
            ]);
        }
    }
}
