<?php

namespace App\Http\Controllers;

use App\Models\Booking;
use App\Models\Court;
use App\Services\BookingService;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class BookingController extends Controller
{
    public function __construct(private BookingService $svc) {}

    private function parseMinutes(string $hhmm, int $fallback): int
    {
        if (preg_match('/^(\d{1,2}):(\d{2})$/', trim($hhmm), $m)) {
            return ((int) $m[1]) * 60 + (int) $m[2];
        }

        return $fallback;
    }

    public function index(Request $request)
    {
        $this->svc->expireHolds();

        $cid = $this->svc->profileId($request->user());
        $bookings = Booking::where('customer_id', $cid)->orderByDesc('id')->get();

        foreach ($bookings as $b) {
            $slots = DB::table('booking_slots')->where('booking_id', $b->id)->orderBy('slot_start')->get();
            $first = $slots->first();
            $last = $slots->last();

            $court = $first ? Court::find($first->court_id) : null;
            if (! $court) {
                $court = new Court;
                $court->name = '-';
            }
            $b->setRelation('court', $court);

            if ($first) {
                $b->booking_date = Carbon::parse($first->slot_start)->startOfDay();
                $b->start_time = Carbon::parse($first->slot_start)->format('H:i:s');
                $b->end_time = Carbon::parse($last->slot_start)->addMinutes(30)->format('H:i:s');
            }
            $b->total_price = $b->total_amount;
        }

        return view('bookings.index', compact('bookings'));
    }

    public function create(Court $court)
    {
        abort_if($court->status !== 'active', 404);
        $this->svc->expireHolds();

        return view('bookings.create', compact('court'));
    }

    public function store(Request $request, Court $court)
    {
        abort_if($court->status !== 'active', 404);
        $this->svc->expireHolds();

        $openMin = $this->parseMinutes((string) $this->svc->setting('open_time', '06:00'), 6 * 60);
        $closeMin = $this->parseMinutes((string) $this->svc->setting('close_time', '22:00'), 22 * 60);
        $openHour = intdiv($openMin, 60);
        $closeHour = intdiv($closeMin, 60);

        $data = $request->validate([
            'booking_date' => ['required', 'date', 'after_or_equal:today'],
            'start_hour' => ['required', 'integer', "between:{$openHour},{$closeHour}"],
            'hours' => ['required', 'integer', 'between:1,4'],
        ]);

        $startHour = (int) $data['start_hour'];
        $hours = (int) $data['hours'];
        $startMins = $startHour * 60;
        $endMins = $startMins + ($hours * 60);

        if ($endMins > $closeMin) {
            $closeFormatted = sprintf('%02d:%02d', intdiv($closeMin, 60), $closeMin % 60);

            return back()->withInput()->withErrors([
                'hours' => "Giờ kết thúc không được quá {$closeFormatted}.",
            ]);
        }

        $first = Carbon::parse($data['booking_date'])->setTime($startHour, 0);
        if ($first->lt(now())) {
            return back()->withInput()->withErrors([
                'start_hour' => 'Khung giờ '.$first->format('H:i').' đã qua.',
            ]);
        }

        $slots = [];
        $total = 0;
        for ($i = 0; $i < $hours * 2; $i++) {
            $slotStart = $first->copy()->addMinutes(30 * $i);
            $price = $this->svc->slotPriceFor($request->user(), $slotStart);
            if ($price === null) {
                return back()->withInput()->withErrors([
                    'start_hour' => 'Chưa có bảng giá cho khung giờ '.$slotStart->format('H:i').'.',
                ]);
            }
            $slots[] = ['slot_start' => $slotStart->format('Y-m-d H:i:s'), 'price' => $price];
            $total += $price;
        }

        $conflict = DB::table('booking_slots')
            ->where('court_id', $court->id)
            ->where('active_flag', 1)
            ->whereIn('slot_start', array_column($slots, 'slot_start'))
            ->exists();

        if ($conflict) {
            return back()->withInput()->withErrors([
                'start_hour' => 'Khung giờ này đã có người đặt, vui lòng chọn giờ khác.',
            ]);
        }

        try {
            DB::transaction(function () use ($request, $court, $slots, $total) {
                $bookingId = DB::table('bookings')->insertGetId([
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

                foreach ($slots as $s) {
                    DB::table('booking_slots')->insert([
                        'booking_id' => $bookingId,
                        'court_id' => $court->id,
                        'slot_start' => $s['slot_start'],
                        'price' => $s['price'],
                        'active_flag' => 1,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            });
        } catch (QueryException $e) {
            return back()->withInput()->withErrors([
                'start_hour' => 'Khung giờ này vừa có người đặt, vui lòng chọn giờ khác.',
            ]);
        }

        return redirect()->route('user.bookings')->with('ok', 'Đặt sân thành công, vui lòng chờ thanh toán/xác nhận.');
    }

    public function cancel(Request $request, Booking $booking)
    {
        abort_unless($booking->customer_id === $this->svc->profileId($request->user()), 403);

        if ($booking->status === 'cancelled') {
            return redirect()->route('user.bookings')->with('ok', 'Đơn đặt sân đã được hủy trước đó.');
        }

        if ($booking->status !== 'pending') {
            return back()->withErrors([
                'cancel' => 'Chỉ hủy được đơn đang chờ thanh toán. Đơn đã thanh toán vui lòng liên hệ quầy.',
            ]);
        }

        $this->svc->cancel((int) $booking->id, 'Khách hủy');

        return redirect()->route('user.bookings')->with('ok', 'Đã hủy đơn đặt sân.');
    }
}