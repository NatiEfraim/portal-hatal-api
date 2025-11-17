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
    protected $ImageService;

    public function __construct(ImageService $ImageService)
    {
        $this->ImageService = $ImageService;
    }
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
            Log::info('hero...', ['hero' => $hero]);

            if (!$hero) {
                return HttpStatusEnum::NOT_FOUND;
            }
            DB::beginTransaction();
            Log::info('hero...');

            if ($request->hasFile('image')) {
                Log::info('image...', ['image' => $request->hasFile('image')]);
                $associatedImageId = $hero->image_id;
                Log::info('associatedImageId...', ['associatedImageId' => $associatedImageId]);
                $this->ImageService->updateImage($associatedImageId, $request->file('image'));
            }
            if ($request->filled('full_name')) {
                $hero->full_name = $request->full_name;
            }
            Log::info('hero...', ['hero' => $hero]);
            $hero->save();
            DB::commit();
            return Response::HTTP_OK;
        } catch (\Exception $e) {
            Log::error($e->getMessage());
            return HttpStatusEnum::ERROR;
        }
    }
}
