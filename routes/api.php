<?php

use App\Http\Controllers\Api\AdminUserController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BookingApiController;
use App\Http\Controllers\Api\SepayWebhookController;
use App\Http\Controllers\Api\CourtApiController;
use Illuminate\Support\Facades\Route;

Route::post('/register', [AuthController::class, 'register']);
Route::post('/login', [AuthController::class, 'login']);

// Công khai: ai cũng xem được danh sách và chi tiết sân
Route::apiResource('courts', CourtApiController::class)->only(['index', 'show']);

// Lịch trống + giá theo ngày (công khai)
Route::get('/bookings/availability', [BookingApiController::class, 'availability']);

// SePay báo có tiền vào (xác thực bằng API Key trong controller)
Route::post('/sepay/webhook', SepayWebhookController::class);

// Bắt buộc đăng nhập (có Bearer token)
Route::middleware('auth:sanctum')->group(function () {
    Route::get('/me', [AuthController::class, 'me']);
    Route::post('/logout', [AuthController::class, 'logout']);

    // Đặt sân + thanh toán QR
    Route::get('/bookings', [BookingApiController::class, 'index']);
    Route::post('/bookings', [BookingApiController::class, 'store']);
    Route::get('/bookings/{code}', [BookingApiController::class, 'show']);
    Route::post('/bookings/{code}/cancel', [BookingApiController::class, 'cancel']);
    Route::post('/bookings/{code}/check-in', [BookingApiController::class, 'checkIn']);

    // Nhân viên / chủ sân / admin: xem toàn bộ đơn
    Route::get('/staff/bookings', [BookingApiController::class, 'staffIndex']);
     Route::post('/staff/bookings', [BookingApiController::class, 'staffStore']);
    // Thêm, sửa, xóa sân (dùng cho Admin & Chủ sân)
    Route::apiResource('courts', CourtApiController::class)->only(['store', 'update', 'destroy']);

    // Quản lý người dùng (dành cho Admin)
    Route::prefix('admin')->group(function () {
        Route::get('/users', [AdminUserController::class, 'index']);
        Route::post('/users', [AdminUserController::class, 'store']);
        Route::put('/users/{user}', [AdminUserController::class, 'update']);
    });
});