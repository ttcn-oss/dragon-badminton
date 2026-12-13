<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;

class AdminUserController extends Controller
{
    private function ensureAdmin(Request $request)
    {
        if (!$request->user() || $request->user()->role !== 'admin') {
            abort(403, 'Chỉ quản trị viên mới có quyền truy cập.');
        }
    }

    public function index(Request $request)
    {
        $this->ensureAdmin($request);

        $query = User::query()->orderBy('id');

        if ($request->filled('role')) {
            $query->where('role', (string) $request->string('role'));
        }

        if ($request->filled('q')) {
            $keyword = '%' . trim((string) $request->string('q')) . '%';
            $query->where(function ($sub) use ($keyword) {
                $sub->where('name', 'like', $keyword)
                    ->orWhere('email', 'like', $keyword);
            });
        }

        $users = $query->get(['id', 'name', 'email', 'role', 'is_active', 'created_at']);

        return response()->json($users, 200, [], JSON_UNESCAPED_UNICODE);
    }

    public function store(Request $request)
    {
        $this->ensureAdmin($request);

        $data = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|email|max:255|unique:users,email',
            'password' => 'required|string|min:6',
            'role' => ['required', Rule::in(['customer', 'staff', 'owner', 'admin'])],
            'is_active' => 'sometimes|boolean',
        ]);

        $user = User::create([
            'name' => $data['name'],
            'email' => $data['email'],
            'password' => Hash::make($data['password']),
            'role' => $data['role'],
            'is_active' => $data['is_active'] ?? true,
        ]);

        return response()->json(
            $user->only(['id', 'name', 'email', 'role', 'is_active', 'created_at']),
            201,
            [],
            JSON_UNESCAPED_UNICODE
        );
    }

    public function update(Request $request, User $user)
    {
        $this->ensureAdmin($request);

        $data = $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'role' => ['sometimes', 'required', Rule::in(['customer', 'staff', 'owner', 'admin'])],
            'is_active' => 'sometimes|boolean',
            'password' => 'nullable|string|min:6',
        ]);

        // Tránh admin tự khóa hoặc tự hạ quyền chính mình
        if ($request->user()->id === $user->id) {
            if (isset($data['is_active']) && !$data['is_active']) {
                return response()->json(['message' => 'Không thể tự khóa tài khoản đang đăng nhập.'], 422, [], JSON_UNESCAPED_UNICODE);
            }
            if (isset($data['role']) && $data['role'] !== 'admin') {
                return response()->json(['message' => 'Không thể tự đổi vai trò của chính mình.'], 422, [], JSON_UNESCAPED_UNICODE);
            }
        }

        if (!empty($data['password'])) {
            $data['password'] = Hash::make($data['password']);
        } else {
            unset($data['password']);
        }

        $user->update($data);

        return response()->json(
            $user->fresh()->only(['id', 'name', 'email', 'role', 'is_active', 'created_at']),
            200,
            [],
            JSON_UNESCAPED_UNICODE
        );
    }
}