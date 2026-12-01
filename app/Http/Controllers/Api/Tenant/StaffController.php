<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class StaffController extends Controller
{
    /**
     * @return list<string>
     */
    protected function staffRoles(): array
    {
        return [
            UserRole::Admin->value,
            UserRole::Manager->value,
            UserRole::Kitchen->value,
            UserRole::Waiter->value,
        ];
    }

    public function index(): JsonResponse
    {
        $users = User::query()
            ->where('tenant_id', TenantContext::id())
            ->orderBy('role')
            ->orderBy('first_name')
            ->get()
            ->map(fn (User $user) => $this->payload($user));

        return response()->json(['staff' => $users]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'first_name' => ['required', 'string', 'max:100'],
            'last_name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'mobile_number' => ['required', 'string', 'max:30'],
            'password' => ['required', 'confirmed', Password::defaults()],
            'role' => ['required', Rule::in($this->staffRoles())],
        ]);

        $user = User::query()->create([
            'tenant_id' => TenantContext::id(),
            'first_name' => $data['first_name'],
            'last_name' => $data['last_name'],
            'email' => $data['email'],
            'mobile_number' => $data['mobile_number'],
            'password' => $data['password'],
            'role' => UserRole::from($data['role']),
            'email_verified_at' => now(),
        ]);

        return response()->json(['staff' => $this->payload($user)], 201);
    }

    public function update(Request $request, User $staff): JsonResponse
    {
        $this->assertTenantStaff($staff);

        $data = $request->validate([
            'first_name' => ['sometimes', 'required', 'string', 'max:100'],
            'last_name' => ['sometimes', 'required', 'string', 'max:100'],
            'email' => ['sometimes', 'required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($staff->id)],
            'mobile_number' => ['sometimes', 'required', 'string', 'max:30'],
            'password' => ['nullable', 'confirmed', Password::defaults()],
            'role' => ['sometimes', 'required', Rule::in($this->staffRoles())],
        ]);

        if ($staff->role === UserRole::TenantOwner && isset($data['role'])) {
            unset($data['role']);
        }

        if (! empty($data['password'])) {
            $staff->password = $data['password'];
        }
        unset($data['password']);

        $staff->fill($data)->save();

        return response()->json(['staff' => $this->payload($staff->fresh())]);
    }

    public function destroy(User $staff): JsonResponse
    {
        $this->assertTenantStaff($staff);

        if ($staff->role === UserRole::TenantOwner) {
            abort(422, 'Cannot delete the restaurant owner.');
        }

        $staff->delete();

        return response()->json(['ok' => true]);
    }

    protected function assertTenantStaff(User $staff): void
    {
        if ($staff->tenant_id !== TenantContext::id()) {
            abort(404);
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function payload(User $user): array
    {
        return [
            'id' => $user->id,
            'first_name' => $user->first_name,
            'last_name' => $user->last_name,
            'full_name' => $user->fullName(),
            'email' => $user->email,
            'mobile_number' => $user->mobile_number,
            'role' => $user->role->value,
            'role_label' => match ($user->role) {
                UserRole::TenantOwner => 'Restaurant Owner',
                UserRole::Admin => 'Restaurant Admin',
                UserRole::Manager => 'Floor Manager',
                UserRole::Kitchen => 'Kitchen',
                UserRole::Waiter => 'Waiter',
                default => $user->role->value,
            },
        ];
    }
}
