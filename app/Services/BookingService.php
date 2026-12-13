<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class BookingService
{
    /** Giá 1 ô 30 phút = giá 1 giờ / 2, tra theo loại ngày và khung giờ. */
    public function slotPrice(Carbon $slot): ?int
    {
        $dayType = DB::table('holidays')->where('date', $slot->toDateString())->exists()
            ? 'holiday'
            : ($slot->isWeekend() ? 'weekend' : 'weekday');

        $time = $slot->format('H:i:s');
        $rule = DB::table('pricing_rules')
            ->where('day_type', $dayType)
            ->where('start_time', '<=', $time)
            ->where('end_time', '>', $time)
            ->first();

        return $rule ? intdiv($rule->price_per_hour, 2) : null;
    }

    /** Giá 1 ô cho người dùng cụ thể: tài khoản test (SEPAY_TEST_EMAILS) dùng giá dev. */
    public function slotPriceFor($user, Carbon $slot): ?int
    {
        $price = $this->slotPrice($slot);
        if ($price !== null && $user && in_array(strtolower($user->email), array_map('strtolower', config('services.sepay.test_emails', [])), true)) {
            return config('services.sepay.test_slot_price');
        }

        return $price;
    }

    public function setting(string $key, $default = null)
    {
        return DB::table('settings')->where('key', $key)->value('value') ?? $default;
    }

    public function holdMinutes(): int
    {
        return (int) $this->setting('hold_minutes', 5);
    }

    /** Hồ sơ khách hàng của tài khoản (tạo mới nếu chưa có). */
    public function profileId($user): int
    {
        $p = DB::table('customer_profiles')->where('user_id', $user->id)->first();
        if ($p) {
            return $p->id;
        }

        return DB::table('customer_profiles')->insertGetId([
            'user_id' => $user->id,
            'full_name' => $user->name,
            'phone' => $user->phone ?: 'U'.str_pad($user->id, 9, '0', STR_PAD_LEFT),
            'no_show_count' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * Mã đơn dùng làm nội dung chuyển khoản. Chỉ chữ + số (ngân hàng hay bỏ dấu "-"),
     * bắt đầu bằng "DB" để SePay nhận diện theo "Cấu trúc mã thanh toán".
     */
    public function newCode(): string
    {
        do {
            $code = 'DB'.now()->format('ymd').strtoupper(Str::random(5));
            $code = preg_replace('/[^A-Z0-9]/', '7', $code);
        } while (DB::table('bookings')->where('code', $code)->exists());

        return $code;
    }

    public function qrUrl(string $code, int $amount): ?string
    {
        $acc = config('services.sepay.account');
        if (! $acc) {
            return null;
        }

        return 'https://qr.sepay.vn/img?'.http_build_query([
            'acc' => $acc,
            'bank' => config('services.sepay.bank'),
            'amount' => $amount,
            'des' => $code,
            'template' => 'compact',
        ]);
    }

    /** Hủy các đơn chờ thanh toán đã hết hạn giữ chỗ, trả lại ô giờ. */
   public function expireHolds(): int
{
    $query = DB::table('bookings')
        ->where('status', 'pending')
        ->whereNotNull('hold_expires_at')
        ->where('hold_expires_at', '<', now());

    // Không tự động hủy đơn thuộc lịch cố định nếu bảng bookings có cột series_id
    if (\Illuminate\Support\Facades\Schema::hasColumn('bookings', 'series_id')) {
        $query->whereNull('series_id');
    }

    $ids = $query->pluck('id');

    foreach ($ids as $id) {
        $this->cancel($id, 'Hết thời gian giữ chỗ');
    }

    return $ids->count();
}

    public function cancel(int $bookingId, string $reason): void
    {
        DB::transaction(function () use ($bookingId, $reason) {
            DB::table('bookings')->where('id', $bookingId)->update([
                'status' => 'cancelled',
                'cancelled_at' => now(),
                'cancel_reason' => $reason,
                'updated_at' => now(),
            ]);
            // active_flag = NULL: ô giờ được giải phóng (không vướng ràng buộc unique)
            DB::table('booking_slots')->where('booking_id', $bookingId)->update([
                'active_flag' => null,
                'updated_at' => now(),
            ]);
        });
    }

    /** Dữ liệu đơn trả về cho FE. */
    public function present(object $b): array
    {
        $slots = DB::table('booking_slots as s')
            ->join('courts as c', 'c.id', '=', 's.court_id')
            ->where('s.booking_id', $b->id)
            ->orderBy('s.court_id')->orderBy('s.slot_start')
            ->get(['s.court_id', 'c.name as court_name', 's.slot_start', 's.price']);

        $first = $slots->min('slot_start');

        return [
            'id' => $b->id,
            'code' => $b->code,
            'status' => $b->status,
            'total_amount' => (int) $b->total_amount,
            'date' => $first ? Carbon::parse($first)->toDateString() : null,
            'hold_expires_at' => $b->hold_expires_at ? Carbon::parse($b->hold_expires_at)->toIso8601String() : null,
            'confirmed_at' => $b->confirmed_at ? Carbon::parse($b->confirmed_at)->toIso8601String() : null,
            'cancel_reason' => $b->cancel_reason,
            'created_at' => Carbon::parse($b->created_at)->toIso8601String(),
            'slots' => $slots->map(fn ($s) => [
                'court_id' => $s->court_id,
                'court_name' => $s->court_name,
                'slot' => Carbon::parse($s->slot_start)->format('H:i').'-'.Carbon::parse($s->slot_start)->addMinutes(30)->format('H:i'),
                'price' => (int) $s->price,
            ])->values(),
            'payment' => $b->status === 'pending' ? [
                'qr_url' => $this->qrUrl($b->code, (int) $b->total_amount),
                'bank' => config('services.sepay.bank'),
                'account' => config('services.sepay.account'),
                'account_name' => config('services.sepay.account_name'),
                'content' => $b->code,
                'amount' => (int) $b->total_amount,
            ] : null,
        ];
    }
}
