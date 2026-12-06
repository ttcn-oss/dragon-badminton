<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Hủy đơn quá hạn giữ chỗ chưa thanh toán (chạy bằng: php artisan schedule:work)
Artisan::command('bookings:expire-holds', function (\App\Services\BookingService $svc) {
    $this->info('Đã hủy '.$svc->expireHolds().' đơn quá hạn giữ chỗ.');
})->purpose('Cancel unpaid bookings whose hold has expired');

\Illuminate\Support\Facades\Schedule::command('bookings:expire-holds')->everyMinute();
