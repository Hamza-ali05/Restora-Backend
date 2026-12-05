<?php

namespace App\Http\Requests\Tenant;

use App\Enums\UserRole;
use App\Models\User;
use App\Policies\StaffPolicy;
use App\Support\StaffName;
use App\Support\TenantContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\Validator;

class UpdateStaffRequest extends FormRequest
{
    public function authorize(): bool
    {
        /** @var User $actor */
        $actor = $this->user();
        /** @var User $staff */
        $staff = $this->route('staff');

        return $actor !== null && $actor->can('update', $staff);
    }

    protected function prepareForValidation(): void
    {
        if ($this->filled('full_name')) {
            $parts = StaffName::split((string) $this->input('full_name'));
            $this->merge($parts);
        }

        if ($this->has('email') && trim((string) $this->input('email')) === '') {
            $this->merge(['email' => null]);
        }

        if ($this->has('other_mobile_number') && trim((string) $this->input('other_mobile_number')) === '') {
            $this->merge(['other_mobile_number' => null]);
        }

        if ($this->has('cnic_number') && trim((string) $this->input('cnic_number')) === '') {
            $this->merge(['cnic_number' => null]);
        }

        if ($this->has('address') && trim((string) $this->input('address')) === '') {
            $this->merge(['address' => null]);
        }

        if ($this->has('floor_id') && trim((string) $this->input('floor_id')) === '') {
            $this->merge(['floor_id' => null]);
        }

        $roleInput = $this->input('role');
        if (is_string($roleInput) && $roleInput !== '' && $roleInput !== UserRole::Manager->value) {
            $this->merge(['floor_id' => null]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        /** @var User $actor */
        $actor = $this->user();
        /** @var User $staff */
        $staff = $this->route('staff');
        $policy = app(StaffPolicy::class);
        $tenantId = TenantContext::id();
        $candidateRoles = [
            UserRole::Admin,
            UserRole::Manager,
            UserRole::Kitchen,
            UserRole::Waiter,
        ];
        $allowed = array_values(array_filter(
            $candidateRoles,
            fn (UserRole $role) => $policy->canAssignRole($actor, $role),
        ));

        return [
            'full_name' => ['sometimes', 'required', 'string', 'max:200'],
            'first_name' => ['sometimes', 'required', 'string', 'max:100'],
            'last_name' => ['sometimes', 'nullable', 'string', 'max:100'],
            'email' => ['sometimes', 'nullable', 'email', 'max:255', Rule::unique('users', 'email')->ignore($staff->id)],
            'mobile_number' => ['sometimes', 'required', 'string', 'max:30', 'regex:/^03\d{2}-?\d{7}$/'],
            'other_mobile_number' => ['sometimes', 'nullable', 'string', 'max:30', 'regex:/^03\d{2}-?\d{7}$/'],
            'address' => ['sometimes', 'required', 'string', 'min:5', 'max:2000'],
            'cnic_number' => ['sometimes', 'required', 'string', 'regex:/^\d{5}-\d{7}-\d$/'],
            'cnic_picture' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
            'profile_picture' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
            'password' => ['nullable', 'confirmed', Password::defaults()],
            'actor_password' => ['required', 'string'],
            'role' => [
                'sometimes',
                'required',
                Rule::in(array_map(fn (UserRole $r) => $r->value, $allowed)),
                Rule::notIn([UserRole::Customer->value]),
            ],
            'floor_id' => [
                'nullable',
                'uuid',
                Rule::exists('floors', 'id')->where(
                    fn ($q) => $q->where('tenant_id', $tenantId)->whereNull('deleted_at'),
                ),
            ],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            /** @var User|null $actor */
            $actor = $this->user();
            $password = $this->input('actor_password');
            if ($actor && is_string($password) && $password !== '' && ! Hash::check($password, $actor->password)) {
                $validator->errors()->add('actor_password', 'Your password is incorrect.');
            }
        });
    }
}
