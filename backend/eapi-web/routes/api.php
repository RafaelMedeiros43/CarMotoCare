<?php

use App\Http\Controllers\Account\MeController;
use App\Http\Controllers\Account\TokenController;
use App\Http\Controllers\Account\UserController;
use App\Http\Controllers\Admin\AdminController;
use App\Http\Controllers\Alerts\AlertController;
use App\Http\Controllers\Costs\DeadlineController;
use App\Http\Controllers\Costs\ExpenseController;
use App\Http\Controllers\Obd\ObdDeviceController;
use App\Http\Controllers\Obd\ObdStateController;
use App\Http\Controllers\Servicing\InspectionController;
use App\Http\Controllers\Servicing\MaintenanceController;
use App\Http\Controllers\Vehicles\PartController;
use App\Http\Controllers\Vehicles\VehicleController;
use App\Http\Controllers\Workshops\WorkshopController;
use Illuminate\Support\Facades\Route;

Route::get('/health', fn () => ['status' => 'UP']);

// Public
Route::post('/users', [UserController::class, 'store']);
Route::post('/auth/tokens', [TokenController::class, 'store']);

// Needs a valid JWT
Route::middleware('auth.jwt')->group(function () {
    Route::get('/users/me', [MeController::class, 'show']);
    Route::patch('/users/me', [MeController::class, 'update']);

    Route::get('/vehicles', [VehicleController::class, 'index']);
    Route::post('/vehicles', [VehicleController::class, 'store']);

    // Alerts of every vehicle of the user.
    Route::get('/alerts', [AlertController::class, 'index']);

    // Workshops near a point (sapi-workshops, OpenStreetMap).
    Route::get('/workshops', [WorkshopController::class, 'index']);

    // whereUuid: an id that is not a UUID is a 404 and never reaches the sapi-vehicles.
    Route::whereUuid(['vehicleId', 'maintenanceId', 'partId', 'inspectionId', 'deadlineId'])->group(function () {
        Route::get('/vehicles/{vehicleId}', [VehicleController::class, 'show']);
        Route::patch('/vehicles/{vehicleId}', [VehicleController::class, 'update']);
        Route::delete('/vehicles/{vehicleId}', [VehicleController::class, 'destroy']);

        Route::get('/vehicles/{vehicleId}/deadlines', [DeadlineController::class, 'index']);
        Route::post('/vehicles/{vehicleId}/deadlines', [DeadlineController::class, 'store']);
        Route::put('/vehicles/{vehicleId}/deadlines/{deadlineId}/due-date', [DeadlineController::class, 'changeDueDate']);

        Route::get('/vehicles/{vehicleId}/maintenances', [MaintenanceController::class, 'index']);
        Route::post('/vehicles/{vehicleId}/maintenances', [MaintenanceController::class, 'store']);
        Route::get('/vehicles/{vehicleId}/maintenances/{maintenanceId}', [MaintenanceController::class, 'show']);
        Route::patch('/vehicles/{vehicleId}/maintenances/{maintenanceId}', [MaintenanceController::class, 'update']);

        Route::get('/vehicles/{vehicleId}/inspections', [InspectionController::class, 'index']);
        Route::post('/vehicles/{vehicleId}/inspections', [InspectionController::class, 'store']);
        Route::get('/vehicles/{vehicleId}/inspections/{inspectionId}', [InspectionController::class, 'show']);

        Route::get('/vehicles/{vehicleId}/expenses', [ExpenseController::class, 'index']);
        Route::post('/vehicles/{vehicleId}/expenses', [ExpenseController::class, 'store']);

        Route::get('/vehicles/{vehicleId}/parts', [PartController::class, 'index']);
        Route::patch('/vehicles/{vehicleId}/parts/{partId}', [PartController::class, 'update']);

        Route::put('/vehicles/{vehicleId}/obd-device', [ObdDeviceController::class, 'pair']);
        Route::get('/vehicles/{vehicleId}/obd-device', [ObdDeviceController::class, 'show']);
        Route::delete('/vehicles/{vehicleId}/obd-device', [ObdDeviceController::class, 'destroy']);
        Route::get('/vehicles/{vehicleId}/obd-state', [ObdStateController::class, 'show']);
    });
});

// Administrators only: a valid JWT whose "role" claim is ADMIN (403 otherwise). Read-only.
Route::middleware(['auth.jwt', 'admin'])->prefix('admin')->group(function () {
    Route::get('/stats', [AdminController::class, 'stats']);
    Route::get('/users', [AdminController::class, 'users']);

    // whereUuid: an id that is not a UUID is a 404 and never reaches the SAPIs.
    Route::whereUuid('userId')->group(function () {
        Route::get('/users/{userId}', [AdminController::class, 'user']);
        Route::get('/users/{userId}/vehicles', [AdminController::class, 'userVehicles']);
    });
});
