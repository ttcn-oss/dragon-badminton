<?php

use App\Http\Controllers\Api\AdminUserController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CourtApiController;
use Illuminate\Support\Facades\Route;

Route::post('/register', [AuthController::class, 'register']);
Route::post('/login', [AuthController::class, 'login']);

// Công khai: ai cũng xem được danh sách và chi tiết sân
Route::apiResource('courts', CourtApiController::class)->only(['index', 'show']);

// Bắt buộc đăng nhập (có Bearer token)
Route::middleware('auth:sanctum')->group(function () {
    Route::get('/me', [AuthController::class, 'me']);
    Route::post('/logout', [AuthController::class, 'logout']);

    // Thêm, sửa, xóa sân (dùng cho Admin & Chủ sân)
    Route::apiResource('courts', CourtApiController::class)->only(['store', 'update', 'destroy']);

    // Quản lý người dùng (dành cho Admin)
    Route::prefix('admin')->group(function () {
        Route::get('/users', [AdminUserController::class, 'index']);
        Route::post('/users', [AdminUserController::class, 'store']);
        Route::put('/users/{user}', [AdminUserController::class, 'update']);
    });
});