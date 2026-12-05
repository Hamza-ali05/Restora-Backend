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

class StoreStaffRequest extends FormRequest
{
    public function authorize(): bool
    {
        /** @var User $user */
        $user = $this->user();

        return $user !== null && $user->can('create', User::class);
    }

    protected function prepareForValidation(): void
    {
        if ($this->filled('full_name') && ! $this->filled('first_name')) {
            $this->merge(StaffName::split((string) $this->input('full_name')));
        } elseif ($this->filled('first_name') && ! $this->filled('full_name')) {
            $this->merge([
                'full_name' => trim((string) $this->input('first_name').' '.(string) $this->input('last_name', '')),
            ]);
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

        // Floor assignment only applies to floor managers.
        if ($this->input('role') !== UserRole::Manager->value) {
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
            'full_name' => ['required', 'string', 'max:200'],
            'first_name' => ['required', 'string', 'max:100'],
            'last_name' => ['nullable', 'string', 'max:100'],
            'email' => ['nullable', 'email', 'max:255', 'unique:users,email'],
            'mobile_number' => ['required', 'string', 'max:30', 'regex:/^03\d{2}-?\d{7}$/'],
            'other_mobile_number' => ['nullable', 'string', 'max:30', 'regex:/^03\d{2}-?\d{7}$/'],
            'address' => ['required', 'string', 'min:5', 'max:2000'],
            'cnic_number' => ['required', 'string', 'regex:/^\d{5}-\d{7}-\d$/'],
            'cnic_picture' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
            'profile_picture' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
            'password' => ['nullable', 'confirmed', Password::defaults()],
            'actor_password' => ['required', 'string'],
            'role' => [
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
            'send_invite' => ['sometimes', 'boolean'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($this->input('role') === UserRole::Customer->value) {
                $validator->errors()->add('role', 'The customer role cannot be assigned to staff.');
            }

            $roleValue = $this->input('role');
            if (is_string($roleValue)) {
                try {
                    $role = UserRole::from($roleValue);
                    if (! $role->canSignIn() && $this->boolean('send_invite')) {
                        $validator->errors()->add('send_invite', 'Roster-only roles cannot receive sign-in invites.');
                    }
                } catch (\ValueError) {
                    // Role validation handles invalid values.
                }
            }

            /** @var User|null $actor */
            $actor = $this->user();
            $password = $this->input('actor_password');
            if ($actor && is_string($password) && $password !== '' && ! Hash::check($password, $actor->password)) {
                $validator->errors()->add('actor_password', 'Your password is incorrect.');
            }
        });
    }

}
