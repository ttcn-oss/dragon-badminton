<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\BookingService;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class BookingApiController extends Controller
{
    public function __construct(private BookingService $svc) {}

    private function parseMinutes(string $hhmm, int $fallback): int
    {
        if (preg_match('/^(\d{1,2}):(\d{2})$/', trim($hhmm), $m)) {
            return ((int) $m[1]) * 60 + (int) $m[2];
        }

        return $fallback;
    }

    private function normalizeVnPhone(string $raw): string
    {
        $digits = preg_replace('/[\s.\-]/', '', trim($raw));
        if (str_starts_with($digits, '+84')) {
            $digits = '0'.substr($digits, 3);
        } elseif (str_starts_with($digits, '84') && strlen($digits) === 11) {
            $digits = '0'.substr($digits, 2);
        }

        return $digits;
    }

    /** Lịch 1 ngày: ô đã có người giữ/đặt + giá từng khung 30 phút. */
    public function availability(Request $request)
    {
        $data = $request->validate(['date' => 'required|date_format:Y-m-d']);
        $this->svc->expireHolds();

        $day = Carbon::parse($data['date']);
        $user = auth('sanctum')->user(); // route công khai nhưng vẫn đọc token nếu có
        $booked = DB::table('booking_slots')
            ->where('active_flag', 1)
            ->whereBetween('slot_start', [$day->copy()->startOfDay(), $day->copy()->endOfDay()])
            ->get(['court_id', 'slot_start'])
            ->map(fn ($s) => $s->court_id.'_'.Carbon::parse($s->slot_start)->format('H:i'));

        $openMin = $this->parseMinutes((string) $this->svc->setting('open_time', '06:00'), 6 * 60);
        $closeMin = $this->parseMinutes((string) $this->svc->setting('close_time', '22:00'), 22 * 60);
        $prices = [];

        for ($mins = $openMin; $mins + 30 <= $closeMin; $mins += 30) {
            $slotTime = $day->copy()->startOfDay()->addMinutes($mins);
            $prices[$slotTime->format('H:i')] = $this->svc->slotPriceFor($user, $slotTime);
        }

        return response()->json([
            'date' => $day->toDateString(),
            'booked' => $booked->values(),
            'prices' => $prices,
        ]);
    }

    public function index(Request $request)
    {
        $this->svc->expireHolds();
        $cid = $this->svc->profileId($request->user());

        $list = DB::table('bookings')->where('customer_id', $cid)
            ->when($request->filled('status'), fn ($q) => $q->where('status', (string) $request->string('status')))
            ->orderByDesc('id')->limit(100)->get();

        return response()->json($list->map(fn ($b) => $this->svc->present($b))->values(), 200, [], JSON_UNESCAPED_UNICODE);
    }

    public function show(Request $request, string $code)
    {
        $this->svc->expireHolds();

        return response()->json($this->svc->present($this->ownBooking($request, $code)), 200, [], JSON_UNESCAPED_UNICODE);
    }

    /**
     * Tạo đơn giữ chỗ. Body: { date: "2026-12-06", slots: [{ court_id: 1, slot: "18:00-18:30" }, ...] }
     * Giá luôn tính ở server, không tin giá FE gửi lên.
     */
    public function store(Request $request)
    {
        $data = $request->validate([
            'date' => 'required|date_format:Y-m-d|after_or_equal:today',
            'slots' => 'required|array|min:1|max:32',
            'slots.*.court_id' => 'required|integer|exists:courts,id',
            'slots.*.slot' => ['required', 'string', 'regex:/^\d{2}:[03]0(-\d{2}:[03]0)?$/'],
        ]);

        $this->svc->expireHolds();

        $activeCourts = DB::table('courts')->where('status', 'active')->pluck('id')->all();
        $rows = [];
        foreach ($data['slots'] as $item) {
            if (! in_array($item['court_id'], $activeCourts)) {
                return $this->fail('Sân đang bảo trì, vui lòng chọn sân khác.');
            }
            $start = Carbon::parse($data['date'].' '.substr($item['slot'], 0, 5));
            if ($start->lt(now())) {
                return $this->fail('Khung giờ '.$start->format('H:i').' đã qua.');
            }
            $price = $this->svc->slotPriceFor($request->user(), $start);
            if ($price === null) {
                return $this->fail('Chưa có bảng giá cho khung '.$start->format('H:i').'.');
            }
            $key = $item['court_id'].'_'.$start->format('Y-m-d H:i:s');
            $rows[$key] = [
                'court_id' => $item['court_id'],
                'slot_start' => $start->format('Y-m-d H:i:s'),
                'price' => $price,
            ];
        }
        $total = array_sum(array_column($rows, 'price'));

        try {
            $bookingId = DB::transaction(function () use ($request, $rows, $total) {
                $id = DB::table('bookings')->insertGetId([
                    'code' => $this->svc->newCode(),
                    'customer_id' => $this->svc->profileId($request->user()),
                    'created_by' => $request->user()->id,
                    'source' => 'online',
                    'status' => 'pending',
                    'total_amount' => $total,
                    'hold_expires_at' => now()->addMinutes($this->svc->holdMinutes()),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                foreach ($rows as $r) {
                    DB::table('booking_slots')->insert($r + [
                        'booking_id' => $id,
                        'active_flag' => 1,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }

                return $id;
            });
        } catch (QueryException $e) {
            // unique(court_id, slot_start, active_flag) chặn đặt trùng, kể cả khi 2 người bấm cùng lúc
            return $this->fail('Có khung giờ vừa được người khác đặt, vui lòng chọn lại.', 409);
        }

        return response()->json(
            $this->svc->present(DB::table('bookings')->find($bookingId)),
            201,
            [],
            JSON_UNESCAPED_UNICODE
        );
    }

    /** Nhân viên / chủ sân / admin đặt sân trực tiếp cho khách. */
    public function staffStore(Request $request)
    {
        abort_unless(
            in_array($request->user()->role, ['staff', 'owner', 'admin']),
            403,
            'Bạn không có quyền đặt sân cho khách.'
        );

        if ($request->has('customer_phone') && $request->input('customer_phone') !== null && $request->input('customer_phone') !== '') {
            $request->merge([
                'customer_phone' => $this->normalizeVnPhone((string) $request->input('customer_phone')),
            ]);
        }

        $data = $request->validate([
            'date' => 'required|date_format:Y-m-d|after_or_equal:today',
            'customer_name' => 'required|string|min:2|max:120',
            'customer_phone' => [
                'required',
                'string',
                'regex:/^0(3|5|7|8|9)\d{8}$/',
                'not_regex:/^0\d(\d)\1{7}$/',
            ],
            'paid' => 'nullable|boolean',
            'slots' => 'required|array|min:1|max:32',
            'slots.*.court_id' => 'required|integer|exists:courts,id',
            'slots.*.slot' => ['required', 'string', 'regex:/^\d{2}:[03]0(-\d{2}:[03]0)?$/'],
        ], [
            'customer_name.required' => 'Vui lòng nhập họ tên khách hàng.',
            'customer_name.min' => 'Tên khách hàng phải có ít nhất 2 ký tự.',
            'customer_phone.required' => 'Vui lòng nhập số điện thoại khách hàng.',
            'customer_phone.regex' => 'Số điện thoại không hợp lệ (phải đủ 10 số, đầu 03, 05, 07, 08 hoặc 09).',
            'customer_phone.not_regex' => 'Số điện thoại không hợp lệ.',
        ]);

        $this->svc->expireHolds();

        $activeCourts = DB::table('courts')->where('status', 'active')->pluck('id')->all();
        $rows = [];
        foreach ($data['slots'] as $item) {
            if (! in_array($item['court_id'], $activeCourts)) {
                return $this->fail('Sân đang bảo trì, vui lòng chọn sân khác.');
            }
            $start = Carbon::parse($data['date'].' '.substr($item['slot'], 0, 5));
            if ($start->lt(now())) {
                return $this->fail('Khung giờ '.$start->format('H:i').' đã qua.');
            }
            $price = $this->svc->slotPriceFor($request->user(), $start);
            if ($price === null) {
                return $this->fail('Chưa có bảng giá cho khung '.$start->format('H:i').'.');
            }
            $key = $item['court_id'].'_'.$start->format('Y-m-d H:i:s');
            $rows[$key] = [
                'court_id' => $item['court_id'],
                'slot_start' => $start->format('Y-m-d H:i:s'),
                'price' => $price,
            ];
        }

        $total = array_sum(array_column($rows, 'price'));
        $isPaid = (bool) ($data['paid'] ?? false);

        try {
            $bookingId = DB::transaction(function () use ($request, $data, $rows, $total, $isPaid) {
                $customerId = null;
                $phone = trim($data['customer_phone']);
                $name = trim($data['customer_name']);

                if (Schema::hasTable('customer_profiles')) {
                    $existingProfile = DB::table('customer_profiles')->where('phone', $phone)->first();
                    if ($existingProfile) {
                        $customerId = $existingProfile->id;
                        if ($existingProfile->full_name !== $name) {
                            DB::table('customer_profiles')
                                ->where('id', $existingProfile->id)
                                ->update(['full_name' => $name, 'updated_at' => now()]);
                        }
                    } else {
                        $customerId = DB::table('customer_profiles')->insertGetId([
                            'user_id' => null,
                            'full_name' => $name,
                            'phone' => $phone,
                            'no_show_count' => 0,
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]);
                    }
                }

                $payload = [
                    'code' => $this->svc->newCode(),
                    'customer_id' => $customerId,
                    'created_by' => $request->user()->id,
                    'source' => 'walk_in',
                    'status' => $isPaid ? 'confirmed' : 'pending',
                    'total_amount' => $total,
                    'hold_expires_at' => $isPaid ? null : now()->addMinutes($this->svc->holdMinutes()),
                    'created_at' => now(),
                    'updated_at' => now(),
                ];

                if (Schema::hasColumn('bookings', 'customer_name')) {
                    $payload['customer_name'] = $name;
                }
                if (Schema::hasColumn('bookings', 'customer_phone')) {
                    $payload['customer_phone'] = $phone;
                }
                if (Schema::hasColumn('bookings', 'paid_at') && $isPaid) {
                    $payload['paid_at'] = now();
                }

                $id = DB::table('bookings')->insertGetId($payload);

                foreach ($rows as $r) {
                    DB::table('booking_slots')->insert($r + [
                        'booking_id' => $id,
                        'active_flag' => 1,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }

                return $id;
            });
        } catch (QueryException $e) {
            $detail = config('app.debug') ? ' ('.$e->getMessage().')' : '';

            return $this->fail('Có khung giờ vừa được người khác đặt hoặc dữ liệu không hợp lệ.'.$detail, 409);
        }

        return response()->json(
            $this->svc->present(DB::table('bookings')->find($bookingId)),
            201,
            [],
            JSON_UNESCAPED_UNICODE
        );
    }

    public function cancel(Request $request, string $code)
    {
        $b = $this->ownBooking($request, $code);
        if ($b->status !== 'pending') {
            return $this->fail('Chỉ hủy được đơn đang chờ thanh toán. Đơn đã thanh toán vui lòng liên hệ quầy.');
        }
        $this->svc->cancel($b->id, 'Khách hủy');

        return response()->json($this->svc->present(DB::table('bookings')->find($b->id)), 200, [], JSON_UNESCAPED_UNICODE);
    }

    public function checkIn(Request $request, string $code)
    {
        abort_unless(in_array($request->user()->role, ['staff', 'owner', 'admin']), 403, 'Bạn không có quyền check-in.');

        $this->svc->expireHolds();
        $b = DB::table('bookings')->where('code', strtoupper(trim($code)))->first();
        abort_if(! $b, 404, 'Không tìm thấy đơn.');

        if ($b->status === 'checked_in') {
            return $this->fail('Đơn đã check-in trước đó.');
        }
        if ($b->status !== 'confirmed') {
            return $this->fail('Chỉ check-in được đơn đã thanh toán.');
        }

        DB::table('bookings')->where('id', $b->id)->update([
            'status' => 'checked_in',
            'checked_in_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json($this->svc->present(DB::table('bookings')->find($b->id)), 200, [], JSON_UNESCAPED_UNICODE);
    }

    public function staffIndex(Request $request)
    {
        abort_unless(in_array($request->user()->role, ['staff', 'owner', 'admin']), 403);
        $this->svc->expireHolds();

        $list = DB::table('bookings')
            ->when($request->filled('status'), fn ($q) => $q->where('status', (string) $request->string('status')))
            ->orderByDesc('id')->limit(200)->get();

        return response()->json($list->map(fn ($b) => $this->svc->present($b))->values(), 200, [], JSON_UNESCAPED_UNICODE);
    }

    private function ownBooking(Request $request, string $code): object
    {
        $b = DB::table('bookings')->where('code', strtoupper(trim($code)))->first();
        abort_if(! $b, 404, 'Không tìm thấy đơn.');
        $user = $request->user();
        $isStaff = in_array($user->role, ['staff', 'owner', 'admin']);
        abort_unless($isStaff || $b->customer_id === $this->svc->profileId($user), 403);

        return $b;
    }

    private function fail(string $message, int $status = 422)
    {
        return response()->json(['message' => $message], $status, [], JSON_UNESCAPED_UNICODE);
    }
}
