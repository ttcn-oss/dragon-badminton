<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    private function normalizeVnPhone(?string $raw): ?string
    {
        if ($raw === null || trim($raw) === '') {
            return null;
        }
        $digits = preg_replace('/[\s.\-]/', '', trim($raw));
        if (str_starts_with($digits, '+84')) {
            $digits = '0'.substr($digits, 3);
        } elseif (str_starts_with($digits, '84') && strlen($digits) === 11) {
            $digits = '0'.substr($digits, 2);
        }

        return $digits;
    }

    private function userPayload(User $u): array
    {
        $phone = null;
        if (Schema::hasTable('customer_profiles')) {
            $p = DB::table('customer_profiles')->where('user_id', $u->id)->value('phone');
            if ($p && ! str_starts_with((string) $p, 'U')) {
                $phone = $p;
            }
        }

        return [
            'id' => $u->id,
            'name' => $u->name,
            'email' => $u->email,
            'phone' => $phone,
            'role' => $u->role,
            'is_active' => (bool) ($u->is_active ?? true),
        ];
    }

    public function register(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:6', 'confirmed'],
        ]);

        $user = User::create([
            'name' => $data['name'],
            'email' => $data['email'],
            'password' => Hash::make($data['password']),
            'role' => 'customer',
            'is_active' => true,
        ]);

        $token = $user->createToken('auth_token')->plainTextToken;

        return response()->json([
            'token' => $token,
            'user' => $this->userPayload($user),
        ], 201);
    }

    public function login(Request $request)
    {
        $data = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        $user = User::where('email', $data['email'])->first();

        if (! $user || ! Hash::check($data['password'], $user->password)) {
            throw ValidationException::withMessages([
                'email' => ['Email hoặc mật khẩu không chính xác.'],
            ]);
        }

        if (isset($user->is_active) && ! $user->is_active) {
            return response()->json([
                'message' => 'Tài khoản của bạn đã bị khóa.',
            ], 403);
        }

        $token = $user->createToken('auth_token')->plainTextToken;

        return response()->json([
            'token' => $token,
            'user' => $this->userPayload($user),
        ]);
    }

    public function me(Request $request)
    {
        return response()->json([
            'user' => $this->userPayload($request->user()),
        ]);
    }

    public function updateMe(Request $request)
    {
        $user = $request->user();
        $normalizedPhone = $this->normalizeVnPhone($request->input('phone'));
        $request->merge(['phone' => $normalizedPhone]);

        $existingProfile = Schema::hasTable('customer_profiles')
            ? DB::table('customer_profiles')->where('user_id', $user->id)->first()
            : null;

        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:255'],
            'phone' => [
                'nullable',
                'string',
                'regex:/^0(3|5|7|8|9)\d{8}$/',
                'not_regex:/^0\d(\d)\1{7}$/',
                Rule::unique('customer_profiles', 'phone')->ignore($existingProfile?->id),
            ],
        ], [
            'phone.regex' => 'Số điện thoại không hợp lệ (phải đủ 10 số, đầu 03, 05, 07, 08 hoặc 09).',
            'phone.not_regex' => 'Số điện thoại không hợp lệ.',
            'phone.unique' => 'Số điện thoại này đã được sử dụng.',
        ]);

        $user->update(['name' => trim($data['name'])]);

        if (Schema::hasTable('customer_profiles')) {
            $phoneToSave = $data['phone'] ?? ('U'.str_pad($user->id, 9, '0', STR_PAD_LEFT));
            if ($existingProfile) {
                DB::table('customer_profiles')->where('id', $existingProfile->id)->update([
                    'full_name' => trim($data['name']),
                    'phone' => $phoneToSave,
                    'updated_at' => now(),
                ]);
            } else {
                DB::table('customer_profiles')->insert([
                    'user_id' => $user->id,
                    'full_name' => trim($data['name']),
                    'phone' => $phoneToSave,
                    'no_show_count' => 0,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }

        return response()->json([
            'message' => 'Đã cập nhật thông tin hồ sơ.',
            'user' => $this->userPayload($user->fresh()),
        ], 200, [], JSON_UNESCAPED_UNICODE);
    }

    public function changePassword(Request $request)
    {
        $data = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', 'string', 'min:8', 'confirmed', 'different:current_password'],
        ], [
            'current_password.required' => 'Vui lòng nhập mật khẩu hiện tại.',
            'password.required' => 'Vui lòng nhập mật khẩu mới.',
            'password.min' => 'Mật khẩu mới phải có ít nhất 8 ký tự.',
            'password.confirmed' => 'Mật khẩu mới và xác nhận mật khẩu không khớp.',
            'password.different' => 'Mật khẩu mới phải khác mật khẩu hiện tại.',
        ]);

        $user = $request->user();

        if (! $user || ! Hash::check($data['current_password'], $user->password)) {
            throw ValidationException::withMessages([
                'current_password' => ['Mật khẩu hiện tại không chính xác.'],
            ]);
        }

        $user->update([
            'password' => Hash::make($data['password']),
        ]);

        return response()->json([
            'message' => 'Đã đổi mật khẩu thành công.',
        ], 200, [], JSON_UNESCAPED_UNICODE);
    }

    public function logout(Request $request)
    {
        $request->user()?->currentAccessToken()?->delete();

        return response()->json(['message' => 'Đã đăng xuất.']);
    }
}