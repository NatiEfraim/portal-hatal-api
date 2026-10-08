<?php

namespace App\Services;

use App\Enums\HttpStatusEnum;
use App\Http\Resources\HeroResource;
use App\Models\Hero;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class HeroService
{
    public function __construct(private ImageService $ImageService) {}

    public function getCurrentHero()
    {
        try {
            $hero = Hero::find(1);
            if (!$hero) {
                return HttpStatusEnum::ERROR;
            }
            return new HeroResource($hero);
        } catch (\Exception $e) {
            Log::error($e->getMessage());
            return HttpStatusEnum::ERROR;
        }
    }

    public function updateHero(Request $request, $uuid)
    {
        try {
            $hero = Hero::where("uuid", $uuid)->first();
            if (!$hero) {
                return HttpStatusEnum::NOT_FOUND;
            }
            DB::beginTransaction();

            if ($request->hasFile('image')) {
                $this->ImageService->updateImage($hero->image_id, $request->file('image'));
            }
            if ($request->filled('full_name')) {
                $hero->full_name = $request->full_name;
            }
            $hero->save();
            DB::commit();
            return Response::HTTP_OK;
        } catch (\Exception $e) {
            Log::error($e->getMessage());
            return HttpStatusEnum::ERROR;
        }
    }
}
