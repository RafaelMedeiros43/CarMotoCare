<?php

use App\Http\Controllers\AlertController;
use App\Http\Controllers\DeadlineController;
use App\Http\Controllers\ExpenseController;
use App\Http\Controllers\InspectionController;
use App\Http\Controllers\MaintenanceController;
use App\Http\Controllers\ObdDeviceController;
use App\Http\Controllers\ObdReadingController;
use App\Http\Controllers\PartController;
use App\Http\Controllers\VehicleController;
use Illuminate\Support\Facades\Route;

Route::get('/health', fn () => ['status' => 'UP']);

Route::get('/vehicles', [VehicleController::class, 'index']);
Route::post('/vehicles', [VehicleController::class, 'store']);

// whereUuid: an id that is not a UUID is a 404, not a database error.
Route::whereUuid(['vehicleId', 'maintenanceId', 'partId', 'deadlineId', 'inspectionId'])->group(function () {
    Route::get('/vehicles/{vehicleId}', [VehicleController::class, 'show']);
    Route::patch('/vehicles/{vehicleId}', [VehicleController::class, 'update']);
    Route::delete('/vehicles/{vehicleId}', [VehicleController::class, 'destroy']);
    // Only for the OBD microservice: the eapi-web does not expose it (the km is never typed by hand).
    Route::put('/vehicles/{vehicleId}/mileage', [VehicleController::class, 'updateMileage']);

    Route::get('/vehicles/{vehicleId}/deadlines', [DeadlineController::class, 'index']);
    Route::post('/vehicles/{vehicleId}/deadlines', [DeadlineController::class, 'store']);
    Route::patch('/vehicles/{vehicleId}/deadlines/{deadlineId}', [DeadlineController::class, 'pay']);

    Route::get('/vehicles/{vehicleId}/maintenances', [MaintenanceController::class, 'index']);
    Route::post('/vehicles/{vehicleId}/maintenances', [MaintenanceController::class, 'store']);
    Route::get('/vehicles/{vehicleId}/maintenances/{maintenanceId}', [MaintenanceController::class, 'show']);
    Route::patch('/vehicles/{vehicleId}/maintenances/{maintenanceId}', [MaintenanceController::class, 'update']);

    Route::get('/vehicles/{vehicleId}/inspections', [InspectionController::class, 'index']);
    Route::post('/vehicles/{vehicleId}/inspections', [InspectionController::class, 'store']);
    Route::get('/vehicles/{vehicleId}/inspections/{inspectionId}', [InspectionController::class, 'show']);

    Route::get('/vehicles/{vehicleId}/expenses', [ExpenseController::class, 'index']);

    Route::get('/vehicles/{vehicleId}/parts', [PartController::class, 'index']);
    Route::patch('/vehicles/{vehicleId}/parts/{partId}', [PartController::class, 'update']);

    Route::put('/vehicles/{vehicleId}/obd-device', [ObdDeviceController::class, 'pair']);
    Route::get('/vehicles/{vehicleId}/obd-device', [ObdDeviceController::class, 'show']);
    Route::delete('/vehicles/{vehicleId}/obd-device', [ObdDeviceController::class, 'destroy']);

    // Readings are saved by the OBD microservice; the latest one is also read by the eapi-web (obd-state).
    Route::post('/vehicles/{vehicleId}/readings', [ObdReadingController::class, 'store']);
    Route::get('/vehicles/{vehicleId}/readings/latest', [ObdReadingController::class, 'latest']);
});

// Vehicle and owner of a device (for the OBD microservice; no X-User-Id). The same format as the pairing
// (PairObdDeviceRequest), so any other text is a 404 without a query.
Route::get('/obd-devices/{deviceId}', [ObdDeviceController::class, 'lookup'])
    ->where('deviceId', '[A-Za-z0-9_-]{1,50}');

// Pending deadlines of every vehicle (for the alerts microservice; no X-User-Id).
Route::get('/deadlines', [DeadlineController::class, 'pending']);

// Pending inspection deadlines of every vehicle, with the vehicle (for the alerts microservice; no X-User-Id).
Route::get('/inspections', [InspectionController::class, 'pending']);

// Parts of every vehicle, by filter (for the alerts microservice; no X-User-Id).
Route::get('/parts', [PartController::class, 'filter']);

// Alerts: created by the alerts microservice, read also by the eapi-web. There is no way to close one by hand (R9).
Route::get('/alerts', [AlertController::class, 'index']);
Route::post('/alerts', [AlertController::class, 'store']);
Route::get('/alerts/{alertId}', [AlertController::class, 'show'])->whereUuid('alertId');
