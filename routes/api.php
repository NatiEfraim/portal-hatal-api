<?php

use App\Http\Controllers\ArchiveController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\GeneralController;
use App\Http\Controllers\HeaderController;
use App\Http\Controllers\HeroController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\WebsiteController;
use Illuminate\Support\Facades\Route;


Route::post("login", [AuthController::class, 'login']);
Route::get("user", [UserController::class, 'user'])->middleware(['auth:api']);

// testing only - no middleware
Route::get("users/testing-import-tasks", [UserController::class, 'testingImportTasks']);
Route::get("test-ftp", [ArchiveController::class, 'importFtp']);

Route::controller(WebsiteController::class)
    ->prefix("websites")
    ->group(function () {
        Route::post("/", "store")->middleware(['role:admin', 'auth:api']);
        Route::post("/update", "update")->middleware(['role:admin', 'auth:api']);
        Route::get("/", "index");
        Route::delete("/", "delete")->middleware(['role:admin', 'auth:api']);
    });
Route::controller(UserController::class)
    ->prefix("users")
    ->middleware(['auth:api', 'role:admin'])
    ->group(function () {
        Route::post("/admins", "store");
        Route::get("/admins", "index");
        Route::get("/archive-viewers", "indexArchiveViewers");
        Route::post("/archive-viewers", "storeArchiveViewers");
        Route::delete("/archive-viewers", "deleteArchiveViewers");
        Route::get("/{personal_number}", "getUserByPersonalNumber");
        Route::delete("/admins", "delete");
    });
Route::controller(HeroController::class)
    ->prefix("hero")
    ->group(function () {
        Route::post("/{uuid}", "update")->middleware(['auth:api', 'role:admin']);
        Route::get("/", "index");
    });
Route::controller(GeneralController::class)->prefix("general")->group(function () {
    Route::get("/", "index");
    Route::put("/", "update")->middleware(['auth:api', 'role:admin']);
});
Route::controller(HeaderController::class)->prefix("header")->group(function () {
    Route::get("/", "index");
    Route::put("/", "update")->middleware(['auth:api', 'role:admin']);
    Route::delete("/", "delete")->middleware(['auth:api', 'role:admin']);
    Route::post("/", "post")->middleware(['auth:api', 'role:admin']);
});

Route::controller(ArchiveController::class)
    ->prefix("archive")
    ->middleware(['auth:api'])
    ->group(function () {
        Route::get("/", "index")->middleware('role:admin|archive_viewer');
        Route::get("/{uuid}", "show")->middleware('role:admin|archive_viewer');
        Route::post("/import", "import")->middleware('role:admin');
        Route::post("/files", "importFiles")->middleware('role:admin');
        Route::post("/ftp", "importFtp")->middleware('role:admin');
    });
