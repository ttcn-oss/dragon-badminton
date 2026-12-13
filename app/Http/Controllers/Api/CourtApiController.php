<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Court;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CourtApiController extends Controller
{
    private function ensureManager(Request $request): void
    {
        abort_unless(
            $request->user() && in_array($request->user()->role, ['owner', 'admin'], true),
            403,
            'Chỉ chủ sân hoặc quản trị viên mới có quyền quản lý sân.'
        );
    }

    private function rules(): array
    {
        return [
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'image_url' => 'nullable|string|max:255',
            'status' => 'required|in:active,maintenance',
        ];
    }

    public function index()
    {
        return response()->json(
            Court::orderBy('id')->get(),
            200,
            [],
            JSON_UNESCAPED_UNICODE
        );
    }

    public function store(Request $request)
    {
        $this->ensureManager($request);
        $court = Court::create($request->validate($this->rules()));

        return response()->json($court, 201, [], JSON_UNESCAPED_UNICODE);
    }

    public function show(Court $court)
    {
        return response()->json($court, 200, [], JSON_UNESCAPED_UNICODE);
    }

    public function update(Request $request, Court $court)
    {
        $this->ensureManager($request);
        $court->update($request->validate($this->rules()));

        return response()->json($court, 200, [], JSON_UNESCAPED_UNICODE);
    }

    public function destroy(Request $request, Court $court)
    {
        $this->ensureManager($request);

        $hasSlots = DB::table('booking_slots')->where('court_id', $court->id)->exists();
        if ($hasSlots) {
            return response()->json([
                'message' => 'Sân đã có lịch sử đặt sân, hãy chuyển sang trạng thái bảo trì thay vì xóa.',
            ], 422, [], JSON_UNESCAPED_UNICODE);
        }

        $court->delete();

        return response()->noContent();
    }
}