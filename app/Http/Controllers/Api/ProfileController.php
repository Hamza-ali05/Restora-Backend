<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\SessionRevoker;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

class ProfileController extends Controller
{
    public function __construct(
        protected SessionRevoker $sessions,
    ) {}

    public function update(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $data = $request->validate([
            'first_name' => ['sometimes', 'string', 'max:100'],
            'last_name' => ['sometimes', 'string', 'max:100'],
            'mobile_number' => ['sometimes', 'nullable', 'string', 'max:30'],
            'current_password' => ['required_with:password', 'nullable', 'string'],
            'password' => ['sometimes', 'nullable', 'confirmed', Password::defaults()],
            'profile_picture' => ['sometimes', 'file', 'mimes:png', 'max:2048'],
        ]);

        // Email is identity-locked for all roles; ignore any client attempt to change it.
        unset($data['email']);

        if (! empty($data['password'])) {
            if (! Hash::check((string) ($data['current_password'] ?? ''), $user->password)) {
                throw ValidationException::withMessages([
                    'current_password' => ['The current password is incorrect.'],
                ]);
            }

            $user->password = $data['password'];
            $user->must_change_password = false;
            $user->save();

            $this->sessions->revokeOthers($user, $request->session()->getId());
        }

        unset($data['password'], $data['current_password'], $data['password_confirmation']);

        if ($request->hasFile('profile_picture')) {
            if ($user->profile_picture) {
                Storage::disk('public')->delete($user->profile_picture);
            }

            $data['profile_picture'] = $request->file('profile_picture')
                ->store('profile-pictures', 'public');
        }

        if ($data !== []) {
            $user->update($data);
        }

        $user->refresh();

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
                'must_change_password' => (bool) $user->must_change_password,
            ],
        ]);
    }
}
