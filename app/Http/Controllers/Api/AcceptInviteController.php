<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\StaffInviteService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rules\Password;

class AcceptInviteController extends Controller
{
    public function __invoke(Request $request, StaffInviteService $invites): JsonResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string'],
            'password' => ['required', 'confirmed', Password::defaults()],
        ]);

        $user = $invites->accept($data['token'], $data['password']);

        return response()->json([
            'user' => [
                'id' => $user->id,
                'tenant_id' => $user->tenant_id,
                'first_name' => $user->first_name,
                'last_name' => $user->last_name,
                'full_name' => $user->fullName(),
                'email' => $user->email,
                'mobile_number' => $user->mobile_number,
                'profile_picture' => $user->profile_picture
                    ? url('storage/'.$user->profile_picture)
                    : null,
                'role' => $user->role->value,
                'is_active' => (bool) $user->is_active,
                'must_change_password' => (bool) $user->must_change_password,
            ],
            'message' => 'Invite accepted. You are signed in.',
        ]);
    }
}
