<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\BookingService;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class SeriesBookingController extends Controller
{
    public function __construct(private BookingService $svc) {}

    private function ensureStaffOrOwner(Request $request): void
    {
        abort_unless(
            $request->user() && in_array($request->user()->role, ['staff', 'owner', 'admin'], true),
            403,
            'Bạn không có quyền thao tác lịch cố định.'
        );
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

    private function timeToMinutes(string $hhmm): int
    {
        [$h, $m] = array_map('intval', explode(':', substr($hhmm, 0, 5)));

        return $h * 60 + $m;
    }

    private function parseWeekdays(object $r): array
    {
        if (Schema::hasColumn('booking_series', 'weekdays') && ! empty($r->weekdays)) {
            $decoded = is_array($r->weekdays) ? $r->weekdays : json_decode((string) $r->weekdays, true);
            if (is_array($decoded) && count($decoded) > 0) {
                $vals = array_values(array_unique(array_map('intval', $decoded)));
                sort($vals);

                return $vals;
            }
        }

        return [(int) $r->weekday];
    }

    /**
     * Sinh danh sách các slot 30 phút cho toàn bộ chuỗi tuần.
     * $weekdays: mảng 0..6 (0 = CN, 1 = T2 ... 6 = T7)
     */
    private function buildSeriesSlots(
        $user,
        int $courtId,
        Carbon $startDate,
        int $weeks,
        array $weekdays,
        string $startTime,
        string $endTime
    ): array {
        $startMin = $this->timeToMinutes($startTime);
        $endMin = $this->timeToMinutes($endTime);
        if ($endMin <= $startMin || ($endMin - $startMin) % 30 !== 0) {
            return ['error' => 'Khung giờ phải chia hết cho 30 phút và giờ kết thúc lớn hơn giờ bắt đầu.'];
        }

        $totalDays = $weeks * 7;
        $slots = [];
        $seen = [];

        for ($d = 0; $d < $totalDays; $d++) {
            $day = $startDate->copy()->addDays($d);
            if (! in_array((int) $day->dayOfWeek, $weekdays, true)) {
                continue;
            }

            for ($mins = $startMin; $mins < $endMin; $mins += 30) {
                $slotStart = $day->copy()->startOfDay()->addMinutes($mins);
                if ($slotStart->lt(now())) {
                    continue;
                }

                $price = $this->svc->slotPriceFor($user, $slotStart);
                if ($price === null) {
                    return [
                        'error' => 'Chưa có bảng giá cho khung '.$slotStart->format('Y-m-d H:i').'.',
                    ];
                }

                $dtStr = $slotStart->format('Y-m-d H:i:s');
                if (! isset($seen[$dtStr])) {
                    $seen[$dtStr] = true;
                    $slots[] = [
                        'date' => $day->toDateString(),
                        'slot_start' => $dtStr,
                        'slot_label' => $slotStart->format('H:i').'-'.$slotStart->copy()->addMinutes(30)->format('H:i'),
                        'price' => $price,
                    ];
                }
            }
        }

        if (empty($slots)) {
            return ['error' => 'Không có buổi chơi hợp lệ nào trong khoảng thời gian đã chọn.'];
        }

        return ['slots' => $slots];
    }

    public function index(Request $request)
    {
        $cid = $this->svc->profileId($request->user());

        $rows = DB::table('booking_series as bs')
            ->join('courts as c', 'c.id', '=', 'bs.court_id')
            ->where('bs.customer_id', $cid)
            ->orderByDesc('bs.id')
            ->get([
                'bs.*',
                'c.name as court_name',
            ]);

        return response()->json($rows->map(fn ($r) => $this->presentSeries($r))->values(), 200, [], JSON_UNESCAPED_UNICODE);
    }

    public function staffIndex(Request $request)
    {
        $this->ensureStaffOrOwner($request);

        $rows = DB::table('booking_series as bs')
            ->join('courts as c', 'c.id', '=', 'bs.court_id')
            ->leftJoin('customer_profiles as cp', 'cp.id', '=', 'bs.customer_id')
            ->when($request->filled('status'), fn ($q) => $q->where('bs.status', (string) $request->string('status')))
            ->orderByDesc('bs.id')
            ->get([
                'bs.*',
                'c.name as court_name',
                'cp.full_name as customer_name',
                'cp.phone as customer_phone',
            ]);

        return response()->json($rows->map(fn ($r) => $this->presentSeries($r))->values(), 200, [], JSON_UNESCAPED_UNICODE);
    }

    /** Khách hàng đặt sân cố định: không trùng lịch -> khóa slot, tạo đơn chờ thanh toán & trả QR */
    public function store(Request $request)
    {
        $data = $request->validate([
            'court_id' => 'required|integer|exists:courts,id',
            'start_date' => 'required|date_format:Y-m-d|after_or_equal:today',
            'weeks' => 'required|integer|min:1|max:24',
            'weekdays' => 'required|array|min:1|max:7',
            'weekdays.*' => 'integer|between:0,6',
            'start_time' => ['required', 'string', 'regex:/^\d{2}:[03]0$/'],
            'end_time' => ['required', 'string', 'regex:/^\d{2}:[03]0$/'],
        ]);

        $court = DB::table('courts')->where('id', $data['court_id'])->first();
        if (! $court || $court->status !== 'active') {
            return response()->json(['message' => 'Sân đang bảo trì hoặc không khả dụng.'], 422, [], JSON_UNESCAPED_UNICODE);
        }

        $weekdaysSorted = array_values(array_unique(array_map('intval', $data['weekdays'])));
        sort($weekdaysSorted);

        $built = $this->buildSeriesSlots(
            $request->user(),
            (int) $data['court_id'],
            Carbon::parse($data['start_date']),
            (int) $data['weeks'],
            $weekdaysSorted,
            $data['start_time'],
            $data['end_time']
        );

        if (isset($built['error'])) {
            return response()->json(['message' => $built['error']], 422, [], JSON_UNESCAPED_UNICODE);
        }

        $slotTimes = array_column($built['slots'], 'slot_start');
        $conflict = DB::table('booking_slots')
            ->where('court_id', (int) $data['court_id'])
            ->where('active_flag', 1)
            ->whereIn('slot_start', $slotTimes)
            ->exists();

        if ($conflict) {
            return response()->json([
                'message' => 'Một số khung giờ trong lịch cố định đã có người đặt. Vui lòng chọn khung giờ hoặc sân khác.',
            ], 409, [], JSON_UNESCAPED_UNICODE);
        }

        $rawTotal = array_sum(array_column($built['slots'], 'price'));
        $discountPercent = (int) $this->svc->setting('series_discount_percent', 0);
        $discountPercent = max(0, min(50, $discountPercent));
        $finalTotal = (int) round($rawTotal * (100 - $discountPercent) / 100);

        $cid = $this->svc->profileId($request->user());

        try {
            $seriesId = DB::transaction(function () use ($request, $data, $built, $cid, $discountPercent, $finalTotal, $weekdaysSorted) {
                $insertData = [
                    'customer_id' => $cid,
                    'court_id' => (int) $data['court_id'],
                    'weekday' => $weekdaysSorted[0],
                    'start_time' => $data['start_time'].':00',
                    'end_time' => $data['end_time'].':00',
                    'start_date' => $data['start_date'],
                    'weeks' => (int) $data['weeks'],
                    'discount_percent' => $discountPercent,
                    'status' => 'awaiting_payment',
                    'total_amount' => $finalTotal,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];

                if (Schema::hasColumn('booking_series', 'weekdays')) {
                    $insertData['weekdays'] = json_encode($weekdaysSorted);
                }

                $sId = DB::table('booking_series')->insertGetId($insertData);

                $this->materializeBookingForSeries(
                    $sId,
                    $cid,
                    (int) $request->user()->id,
                    (int) $data['court_id'],
                    $built['slots'],
                    $finalTotal,
                    false
                );

                return $sId;
            });
        } catch (QueryException $e) {
            return response()->json([
                'message' => 'Một số khung giờ trong lịch cố định vừa có người đặt trùng, vui lòng kiểm tra lại.',
            ], 409, [], JSON_UNESCAPED_UNICODE);
        }

        $series = DB::table('booking_series as bs')
            ->join('courts as c', 'c.id', '=', 'bs.court_id')
            ->where('bs.id', $seriesId)
            ->first(['bs.*', 'c.name as court_name']);

        $payload = $this->presentSeries($series);
        $payload['weekdays'] = $weekdaysSorted;
        $payload['session_count'] = count($built['slots']);

        return response()->json($payload, 201, [], JSON_UNESCAPED_UNICODE);
    }

    /** Staff hoặc Chủ sân tạo trực tiếp lịch cố định cho khách */
    public function staffStore(Request $request)
    {
        $this->ensureStaffOrOwner($request);

        if ($request->filled('customer_phone')) {
            $request->merge([
                'customer_phone' => $this->normalizeVnPhone((string) $request->input('customer_phone')),
            ]);
        }

        $data = $request->validate([
            'customer_name' => 'required|string|min:2|max:120',
            'customer_phone' => [
                'required',
                'string',
                'regex:/^0(3|5|7|8|9)\d{8}$/',
                'not_regex:/^0\d(\d)\1{7}$/',
            ],
            'court_id' => 'required|integer|exists:courts,id',
            'start_date' => 'required|date_format:Y-m-d|after_or_equal:today',
            'weeks' => 'required|integer|min:1|max:24',
            'weekdays' => 'required|array|min:1|max:7',
            'weekdays.*' => 'integer|between:0,6',
            'start_time' => ['required', 'string', 'regex:/^\d{2}:[03]0$/'],
            'end_time' => ['required', 'string', 'regex:/^\d{2}:[03]0$/'],
            'paid' => 'nullable|boolean',
        ], [
            'customer_name.required' => 'Vui lòng nhập tên khách hàng.',
            'customer_phone.required' => 'Vui lòng nhập số điện thoại khách hàng.',
            'customer_phone.regex' => 'Số điện thoại không hợp lệ (10 số, đầu 03, 05, 07, 08 hoặc 09).',
        ]);

        $court = DB::table('courts')->where('id', $data['court_id'])->first();
        if (! $court || $court->status !== 'active') {
            return response()->json(['message' => 'Sân đang bảo trì.'], 422, [], JSON_UNESCAPED_UNICODE);
        }

        $weekdaysSorted = array_values(array_unique(array_map('intval', $data['weekdays'])));
        sort($weekdaysSorted);

        $built = $this->buildSeriesSlots(
            $request->user(),
            (int) $data['court_id'],
            Carbon::parse($data['start_date']),
            (int) $data['weeks'],
            $weekdaysSorted,
            $data['start_time'],
            $data['end_time']
        );

        if (isset($built['error'])) {
            return response()->json(['message' => $built['error']], 422, [], JSON_UNESCAPED_UNICODE);
        }

        $slotTimes = array_column($built['slots'], 'slot_start');
        $conflict = DB::table('booking_slots')
            ->where('court_id', (int) $data['court_id'])
            ->where('active_flag', 1)
            ->whereIn('slot_start', $slotTimes)
            ->exists();

        if ($conflict) {
            return response()->json([
                'message' => 'Một số khung giờ trong chuỗi lịch cố định đã có người đặt, vui lòng kiểm tra lại.',
            ], 409, [], JSON_UNESCAPED_UNICODE);
        }

        $rawTotal = array_sum(array_column($built['slots'], 'price'));
        $discountPercent = (int) $this->svc->setting('series_discount_percent', 0);
        $finalTotal = (int) round($rawTotal * (100 - $discountPercent) / 100);
        $isPaid = (bool) ($data['paid'] ?? false);

        try {
            $seriesId = DB::transaction(function () use ($request, $data, $built, $discountPercent, $finalTotal, $isPaid, $weekdaysSorted) {
                $phone = trim($data['customer_phone']);
                $name = trim($data['customer_name']);

                $profile = DB::table('customer_profiles')->where('phone', $phone)->first();
                if ($profile) {
                    $customerId = $profile->id;
                    if ($profile->full_name !== $name) {
                        DB::table('customer_profiles')->where('id', $profile->id)->update([
                            'full_name' => $name,
                            'updated_at' => now(),
                        ]);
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

                $insertData = [
                    'customer_id' => $customerId,
                    'court_id' => (int) $data['court_id'],
                    'weekday' => $weekdaysSorted[0],
                    'start_time' => $data['start_time'].':00',
                    'end_time' => $data['end_time'].':00',
                    'start_date' => $data['start_date'],
                    'weeks' => (int) $data['weeks'],
                    'discount_percent' => $discountPercent,
                    'status' => $isPaid ? 'confirmed' : 'awaiting_payment',
                    'total_amount' => $finalTotal,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];

                if (Schema::hasColumn('booking_series', 'weekdays')) {
                    $insertData['weekdays'] = json_encode($weekdaysSorted);
                }

                $sId = DB::table('booking_series')->insertGetId($insertData);

                $this->materializeBookingForSeries(
                    $sId,
                    $customerId,
                    $request->user()->id,
                    (int) $data['court_id'],
                    $built['slots'],
                    $finalTotal,
                    $isPaid
                );

                return $sId;
            });
        } catch (QueryException $e) {
            return response()->json([
                'message' => 'Có khung giờ trong chuỗi lịch cố định đã bị trùng, vui lòng kiểm tra lại.',
            ], 409, [], JSON_UNESCAPED_UNICODE);
        }

        $series = DB::table('booking_series as bs')
            ->join('courts as c', 'c.id', '=', 'bs.court_id')
            ->leftJoin('customer_profiles as cp', 'cp.id', '=', 'bs.customer_id')
            ->where('bs.id', $seriesId)
            ->first(['bs.*', 'c.name as court_name', 'cp.full_name as customer_name', 'cp.phone as customer_phone']);

        return response()->json($this->presentSeries($series), 201, [], JSON_UNESCAPED_UNICODE);
    }

    /** Staff hoặc Chủ sân duyệt lịch cố định của khách (khóa slot và tạo đơn để thanh toán) */
    public function approve(Request $request, int $id)
    {
        $this->ensureStaffOrOwner($request);

        $series = DB::table('booking_series')->where('id', $id)->first();
        abort_if(! $series, 404, 'Không tìm thấy lịch cố định.');

        if ($series->status !== 'pending') {
            return response()->json(['message' => 'Chỉ duyệt được lịch cố định đang chờ duyệt.'], 422, [], JSON_UNESCAPED_UNICODE);
        }

        $weekdays = $this->parseWeekdays($series);

        $built = $this->buildSeriesSlots(
            $request->user(),
            (int) $series->court_id,
            Carbon::parse($series->start_date),
            (int) $series->weeks,
            $weekdays,
            substr((string) $series->start_time, 0, 5),
            substr((string) $series->end_time, 0, 5)
        );

        if (isset($built['error'])) {
            return response()->json(['message' => $built['error']], 422, [], JSON_UNESCAPED_UNICODE);
        }

        $slotTimes = array_column($built['slots'], 'slot_start');
        $conflict = DB::table('booking_slots')
            ->where('court_id', (int) $series->court_id)
            ->where('active_flag', 1)
            ->whereIn('slot_start', $slotTimes)
            ->exists();

        if ($conflict) {
            return response()->json([
                'message' => 'Một số buổi trong lịch cố định đã có người đặt trùng. Vui lòng đổi sân hoặc khung giờ.',
            ], 409, [], JSON_UNESCAPED_UNICODE);
        }

        try {
            DB::transaction(function () use ($request, $series, $built) {
                $this->materializeBookingForSeries(
                    (int) $series->id,
                    (int) $series->customer_id,
                    (int) $request->user()->id,
                    (int) $series->court_id,
                    $built['slots'],
                    (int) $series->total_amount,
                    false
                );

                DB::table('booking_series')->where('id', $series->id)->update([
                    'status' => 'awaiting_payment',
                    'updated_at' => now(),
                ]);
            });
        } catch (QueryException $e) {
            return response()->json([
                'message' => 'Xung đột khung giờ khi duyệt lịch cố định.',
            ], 409, [], JSON_UNESCAPED_UNICODE);
        }

        $updated = DB::table('booking_series as bs')
            ->join('courts as c', 'c.id', '=', 'bs.court_id')
            ->leftJoin('customer_profiles as cp', 'cp.id', '=', 'bs.customer_id')
            ->where('bs.id', $series->id)
            ->first(['bs.*', 'c.name as court_name', 'cp.full_name as customer_name', 'cp.phone as customer_phone']);

        $payload = $this->presentSeries($updated);
        $payload['dates'] = array_values(array_unique(array_column($built['slots'], 'date')));
        $payload['booked_slots_count'] = count($built['slots']);

        return response()->json($payload, 200, [], JSON_UNESCAPED_UNICODE);
    }

    /** Staff hoặc Chủ sân xác nhận đã thanh toán tiền cho lịch cố định */
    public function markPaid(Request $request, int $id)
    {
        $this->ensureStaffOrOwner($request);

        $data = $request->validate([
            'method' => 'nullable|string|in:cash,qr',
        ]);

        $series = DB::table('booking_series')->where('id', $id)->first();
        abort_if(! $series, 404, 'Không tìm thấy lịch cố định.');

        if ($series->status === 'cancelled') {
            return response()->json(['message' => 'Lịch cố định đã bị hủy.'], 422, [], JSON_UNESCAPED_UNICODE);
        }

        $method = $data['method'] ?? 'cash';

        DB::transaction(function () use ($request, $series, $method) {
            DB::table('booking_series')->where('id', $series->id)->update([
                'status' => 'confirmed',
                'updated_at' => now(),
            ]);

            $bookings = DB::table('bookings')->where('series_id', $series->id)->get();
            foreach ($bookings as $b) {
                DB::table('bookings')->where('id', $b->id)->update([
                    'status' => 'confirmed',
                    'confirmed_at' => now(),
                    'hold_expires_at' => null,
                    'updated_at' => now(),
                ]);

                if (Schema::hasTable('payments')) {
                    DB::table('payments')->insert([
                        'booking_id' => $b->id,
                        'amount' => (int) $b->total_amount,
                        'method' => $method,
                        'status' => 'paid',
                        'confirmed_by' => $request->user()->id,
                        'confirmed_at' => now(),
                        'note' => "Xác nhận thanh toán lịch cố định #{$series->id}",
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            }
        });

        $updated = DB::table('booking_series as bs')
            ->join('courts as c', 'c.id', '=', 'bs.court_id')
            ->leftJoin('customer_profiles as cp', 'cp.id', '=', 'bs.customer_id')
            ->where('bs.id', $series->id)
            ->first(['bs.*', 'c.name as court_name', 'cp.full_name as customer_name', 'cp.phone as customer_phone']);

        return response()->json($this->presentSeries($updated), 200, [], JSON_UNESCAPED_UNICODE);
    }

    /** Hủy / từ chối lịch cố định và giải phóng các slot liên quan */
    public function cancel(Request $request, int $id)
    {
        $series = DB::table('booking_series')->where('id', $id)->first();
        abort_if(! $series, 404, 'Không tìm thấy lịch cố định.');

        $isStaffOrOwner = in_array($request->user()->role, ['staff', 'owner', 'admin'], true);
        $isOwnerOfSeries = (int) $series->customer_id === $this->svc->profileId($request->user());
        abort_unless($isStaffOrOwner || $isOwnerOfSeries, 403);

        DB::transaction(function () use ($series, $isStaffOrOwner) {
            DB::table('booking_series')->where('id', $series->id)->update([
                'status' => 'cancelled',
                'updated_at' => now(),
            ]);

            $bookingIds = DB::table('bookings')->where('series_id', $series->id)->pluck('id');
            if ($bookingIds->isNotEmpty()) {
                DB::table('bookings')->whereIn('id', $bookingIds)->update([
                    'status' => 'cancelled',
                    'cancelled_at' => now(),
                    'cancel_reason' => $isStaffOrOwner ? 'Hủy bởi quầy/chủ sân' : 'Khách hủy lịch cố định',
                    'updated_at' => now(),
                ]);
                DB::table('booking_slots')->whereIn('booking_id', $bookingIds)->update([
                    'active_flag' => null,
                    'updated_at' => now(),
                ]);
            }
        });

        return response()->json(['message' => 'Đã hủy lịch cố định.'], 200, [], JSON_UNESCAPED_UNICODE);
    }

    private function materializeBookingForSeries(
        int $seriesId,
        int $customerId,
        int $createdBy,
        int $courtId,
        array $slots,
        int $totalAmount,
        bool $isPaid
    ): void {
        $holdMinutes = (int) $this->svc->setting('hold_minutes', 5);
        $holdExpiresAt = $isPaid ? null : now()->addMinutes(max(1, $holdMinutes));

        $bookingId = DB::table('bookings')->insertGetId([
            'code' => $this->svc->newCode(),
            'customer_id' => $customerId,
            'series_id' => $seriesId,
            'created_by' => $createdBy,
            'source' => 'online',
            'status' => $isPaid ? 'confirmed' : 'pending',
            'total_amount' => $totalAmount,
            'hold_expires_at' => $holdExpiresAt,
            'confirmed_at' => $isPaid ? now() : null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        foreach ($slots as $s) {
            DB::table('booking_slots')->insert([
                'booking_id' => $bookingId,
                'court_id' => $courtId,
                'slot_start' => $s['slot_start'],
                'price' => $s['price'],
                'active_flag' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        if ($isPaid && Schema::hasTable('payments')) {
            DB::table('payments')->insert([
                'booking_id' => $bookingId,
                'amount' => $totalAmount,
                'method' => 'cash',
                'status' => 'paid',
                'confirmed_by' => $createdBy,
                'confirmed_at' => now(),
                'note' => "Thanh toán khi lập lịch cố định #{$seriesId}",
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    private function buildPaymentPayload(?object $booking): ?array
    {
        if (! $booking || $booking->status !== 'pending') {
            return null;
        }

        $qrUrl = method_exists($this->svc, 'qrUrl')
            ? $this->svc->qrUrl($booking->code, (int) $booking->total_amount)
            : null;

        return [
            'qr_url' => $qrUrl,
            'bank' => (string) $this->svc->setting('bank_name', 'BIDV'),
            'account' => (string) $this->svc->setting('bank_account', '96247K218B'),
            'account_name' => (string) $this->svc->setting('bank_account_name', 'CU TRUONG NHAT HOANG'),
        ];
    }

    private function presentSeries(object $r): array
    {
        $booking = DB::table('bookings')->where('series_id', $r->id)->orderByDesc('id')->first();
        $weekdays = $this->parseWeekdays($r);
        $payment = $this->buildPaymentPayload($booking);

        return [
            'id' => $r->id,
            'court_id' => $r->court_id,
            'court_name' => $r->court_name,
            'customer_name' => $r->customer_name ?? 'Khách hàng',
            'customer_phone' => $r->customer_phone ?? null,
            'weekday' => (int) $r->weekday,
            'weekdays' => $weekdays,
            'start_time' => substr((string) $r->start_time, 0, 5),
            'end_time' => substr((string) $r->end_time, 0, 5),
            'start_date' => $r->start_date,
            'weeks' => (int) $r->weeks,
            'discount_percent' => (int) $r->discount_percent,
            'total_amount' => (int) $r->total_amount,
            'status' => $r->status,
            'booking_code' => $booking->code ?? null,
            'hold_expires_at' => $booking->hold_expires_at ?? null,
            'qr_url' => $payment['qr_url'] ?? null,
            'payment' => $payment,
        ];
    }
}