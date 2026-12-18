<?php

namespace App\Http\Requests\Tenant;

use App\Enums\UserRole;
use App\Models\User;
use App\Policies\StaffPolicy;
use App\Support\InputRules;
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

        // Managers may cover several floors; keep floor_id as the primary (first) floor.
        if ($this->has('floor_ids')) {
            $ids = array_values(array_unique(array_filter(
                (array) $this->input('floor_ids'),
                fn ($id) => is_string($id) && trim($id) !== '',
            )));
            $this->merge(['floor_ids' => $ids, 'floor_id' => $ids[0] ?? null]);
        } elseif ($this->filled('floor_id')) {
            $this->merge(['floor_ids' => [(string) $this->input('floor_id')]]);
        }

        $roleInput = $this->input('role');
        if (is_string($roleInput) && $roleInput !== '' && $roleInput !== UserRole::Manager->value) {
            $this->merge(['floor_id' => null, 'floor_ids' => []]);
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
            // Keeping a member's existing role is always allowed; only changes are restricted.
            fn (UserRole $role) => $policy->canAssignRole($actor, $role) || $role === $staff->role,
        ));

        return [
            'full_name' => ['sometimes', 'required', ...InputRules::name(), 'max:200'],
            'first_name' => ['sometimes', 'required', 'string', 'max:100'],
            'last_name' => ['sometimes', 'nullable', 'string', 'max:100'],
            'email' => ['sometimes', 'nullable', ...InputRules::email(), Rule::unique('users', 'email')->ignore($staff->id)],
            'mobile_number' => ['sometimes', 'required', 'string', 'max:30', 'regex:/^03\d{2}-?\d{7}$/'],
            'other_mobile_number' => ['sometimes', 'nullable', 'string', 'max:30', 'regex:/^03\d{2}-?\d{7}$/'],
            'address' => ['sometimes', 'required', 'string', 'min:5', 'max:2000'],
            'cnic_number' => ['sometimes', 'required', 'string', 'regex:/^\d{5}-\d{7}-\d$/'],
            'cnic_picture' => ['nullable', ...self::pngOrSvg()],
            'cnic_back_picture' => ['nullable', ...self::pngOrSvg()],
            'profile_picture' => ['nullable', ...self::pngOrSvg()],
            'password' => ['nullable', 'confirmed', Password::defaults()],
            'actor_password' => ['required', 'string'],
            'role' => [
                'sometimes',
                'required',
                Rule::in(array_map(fn (UserRole $r) => $r->value, $allowed)),
                Rule::notIn([UserRole::Customer->value]),
            ],
            'floor_ids' => ['nullable', 'array'],
            'floor_ids.*' => [
                'uuid',
                Rule::exists('floors', 'id')->where(
                    fn ($q) => $q->where('tenant_id', $tenantId)->whereNull('deleted_at'),
                ),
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

    /** CNIC and profile images: PNG or SVG only, max 250 KB. @return list<string> */
    protected static function pngOrSvg(): array
    {
        return ['file', 'mimetypes:image/png,image/svg+xml', 'max:250'];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'full_name.regex' => InputRules::NAME_MESSAGE,
            'email.regex' => InputRules::EMAIL_MESSAGE,
            'cnic_picture.mimetypes' => 'The CNIC front picture must be a PNG or SVG image.',
            'cnic_back_picture.mimetypes' => 'The CNIC back picture must be a PNG or SVG image.',
            'profile_picture.mimetypes' => 'The staff member picture must be a PNG or SVG image.',
            'cnic_picture.max' => 'The CNIC front picture may not be larger than 250 KB.',
            'cnic_back_picture.max' => 'The CNIC back picture may not be larger than 250 KB.',
            'profile_picture.max' => 'The staff member picture may not be larger than 250 KB.',
        ];
    }
}
