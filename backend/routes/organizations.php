<?php

declare(strict_types=1);

use App\Modules\Organizations\DirectoryController;
use App\Modules\Organizations\MembershipController;
use App\Modules\Organizations\SettingsController;
use App\Modules\Organizations\StructureController;
use Illuminate\Support\Facades\Route;

Route::pattern("organization", "[0-9]+");
Route::apiResource("organizations", DirectoryController::class)->except("update");
Route::patch("organizations/{organization}", [DirectoryController::class, "update"])->name(
    "organizations.update",
);

Route::prefix("organizations/{organization}")->group(function (): void {
    Route::apiResource("branches", StructureController::class)->except("update")->whereNumber("branch");
    Route::patch("branches/{branch}", [StructureController::class, "update"])
        ->whereNumber("branch")
        ->name("branches.update");
    Route::get("teams/{team}/vicidial", [\App\Modules\Organizations\GroupVicidialController::class, "show"])->whereNumber("team");
    Route::put("teams/{team}/vicidial", [\App\Modules\Organizations\GroupVicidialController::class, "update"])->whereNumber("team");
    Route::get('team-numbers', [StructureController::class, 'numbers'])->name('teams.numbers');
    Route::apiResource("teams", StructureController::class)->except("update")->whereNumber("team");
    Route::patch("teams/{team}", [StructureController::class, "update"])
        ->whereNumber("team")
        ->name("teams.update");
    Route::apiResource("memberships", MembershipController::class)
        ->except("update")
        ->parameters(["memberships" => "member"])
        ->whereNumber("member");
    Route::patch("memberships/{member}", [MembershipController::class, "update"])
        ->whereNumber("member")
        ->name("memberships.update");
    Route::patch('memberships/{member}/agent-group', [MembershipController::class, 'agentGroup'])
        ->whereNumber('member')->name('memberships.agent-group');
    Route::middleware(\App\Modules\Workspace\RequireDomainPermission::class.':settings')->group(function (): void {
        Route::get("settings", [SettingsController::class, "show"])->name("settings.show");
        Route::post("settings", [SettingsController::class, "store"])->name("settings.store");
        Route::get("settings/history", [SettingsController::class, "history"])->name("settings.history");
    });
});
