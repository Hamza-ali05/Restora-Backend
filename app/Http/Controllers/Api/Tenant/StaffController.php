<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Contracts\ActivityRecorder;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Policies\StaffPolicy;
use App\Http\Requests\Tenant\StoreStaffRequest;
use App\Http\Requests\Tenant\UpdateStaffRequest;
use App\Models\User;
use App\Services\SessionRevoker;
use App\Services\StaffInviteService;
use App\Support\TenantContext;
use App\Support\VerifiesActorPassword;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class StaffController extends Controller
{
    public function __construct(
        protected StaffInviteService $invites,
        protected SessionRevoker $sessions,
        protected ActivityRecorder $activity,
    ) {}

    public function index(): JsonResponse
    {
        $this->authorize('viewAny', User::class);

        /** @var User $actor */
        $actor = request()->user();
        $query = User::query()
            ->where('tenant_id', TenantContext::id())
            // Owner is not staff — never list restaurant super admins on the roster.
            ->where('role', '!=', UserRole::SuperAdmin->value)
            // Never list the signed-in user as a team member.
            ->whereKeyNot($actor->id)
            ->orderBy('role')
            ->orderBy('first_name');

        if ($actor->role === UserRole::Manager) {
            // Managers only see other floor managers (not owner/admin, not self).
            $query->whereIn('role', array_map(
                fn (UserRole $role) => $role->value,
                (new StaffPolicy)->managerManageableRoles(),
            ));
        }

        $users = $query->with('floor:id,name,sort_order')->get()->map(fn (User $user) => $this->payload($user));

        return response()->json(['staff' => $users]);
    }

    public function store(StoreStaffRequest $request): JsonResponse
    {
        $data = $request->safe()->except(['actor_password']);
        $role = UserRole::from($data['role']);
        $sendInvite = (bool) ($data['send_invite'] ?? false);

        if ($role === UserRole::Customer) {
            throw ValidationException::withMessages([
                'role' => ['The customer role cannot be assigned to staff.'],
            ]);
        }

        // Roster-only roles never receive console access or invites.
        if (! $role->canSignIn()) {
            $sendInvite = false;
        }

        $password = $sendInvite || empty($data['password'])
            ? Str::password(32)
            : $data['password'];

        $profilePicture = $this->storeUpload($request->file('profile_picture'), 'staff-profiles');
        $cnicPicture = $this->storeUpload($request->file('cnic_picture'), 'staff-cnics');
        $cnicBackPicture = $this->storeUpload($request->file('cnic_back_picture'), 'staff-cnics');
        $floorIds = $role === UserRole::Manager ? array_values($data['floor_ids'] ?? []) : [];

        $user = User::query()->create([
            'tenant_id' => TenantContext::id(),
            'first_name' => $data['first_name'],
            'last_name' => $data['last_name'] ?? '',
            'email' => $data['email'] ?? null,
            'mobile_number' => $data['mobile_number'],
            'other_mobile_number' => $data['other_mobile_number'] ?? null,
            'address' => $data['address'] ?? null,
            'cnic_number' => $data['cnic_number'] ?? null,
            'cnic_picture' => $cnicPicture,
            'cnic_back_picture' => $cnicBackPicture,
            'profile_picture' => $profilePicture,
            'password' => $password,
            'role' => $role,
            'floor_id' => $floorIds[0] ?? null,
            'floor_ids' => $floorIds ?: null,
            'is_active' => $data['is_active'] ?? true,
            'email_verified_at' => $sendInvite ? null : now(),
            'must_change_password' => $sendInvite,
        ]);

        if ($sendInvite) {
            $this->invites->issueAndSend($user);
        }

        $this->activity->record('staff.created', $user, [
            'role' => $user->role->value,
            'floor_id' => $user->floor_id,
            'send_invite' => $sendInvite,
            'record_only' => ! $role->canSignIn(),
        ]);

        return response()->json(['staff' => $this->payload($user->fresh()->load('floor:id,name,sort_order'))], 201);
    }

    public function update(UpdateStaffRequest $request, User $staff): JsonResponse
    {
        $this->assertTenantStaff($staff);
        $this->authorize('update', $staff);

        $data = $request->safe()->except(['actor_password']);

        if (($data['role'] ?? null) === UserRole::Customer->value) {
            throw ValidationException::withMessages([
                'role' => ['The customer role cannot be assigned to staff.'],
            ]);
        }

        if ($staff->role === UserRole::SuperAdmin && isset($data['role'])) {
            unset($data['role']);
        }

        if (array_key_exists('password', $data)) {
            if (! empty($data['password'])) {
                $staff->password = $data['password'];
            }
            unset($data['password']);
        }

        unset($data['cnic_picture'], $data['cnic_back_picture'], $data['profile_picture'], $data['full_name']);

        if ($request->hasFile('profile_picture')) {
            $path = $this->storeUpload($request->file('profile_picture'), 'staff-profiles');
            if ($staff->profile_picture) {
                Storage::disk('public')->delete($staff->profile_picture);
            }
            $data['profile_picture'] = $path;
        }

        foreach (['cnic_picture', 'cnic_back_picture'] as $field) {
            if ($request->hasFile($field)) {
                $path = $this->storeUpload($request->file($field), 'staff-cnics');
                if ($staff->{$field}) {
                    Storage::disk('public')->delete($staff->{$field});
                }
                $data[$field] = $path;
            }
        }

        $becomingInactive = array_key_exists('is_active', $data) && $data['is_active'] === false && $staff->is_active;
        $becomingRecordOnly = isset($data['role'])
            && UserRole::from($data['role'])->canSignIn() === false
            && $staff->role->canSignIn();

        $effectiveRole = isset($data['role'])
            ? UserRole::from($data['role'])
            : $staff->role;

        if ($effectiveRole !== UserRole::Manager) {
            $data['floor_id'] = null;
            $data['floor_ids'] = null;
        } elseif (array_key_exists('floor_ids', $data)) {
            $data['floor_ids'] = $data['floor_ids'] ?: null;
            $data['floor_id'] = $data['floor_ids'][0] ?? null;
        }

        $before = $this->staffActivitySnapshot($staff);
        $staff->fill($data)->save();
        $after = $this->staffActivitySnapshot($staff->fresh());

        $this->activity->record('staff.updated', $staff, [
            'before' => $before,
            'after' => $after,
        ]);

        if ($becomingInactive || $becomingRecordOnly) {
            $this->sessions->revokeAll($staff);
        }

        return response()->json(['staff' => $this->payload($staff->fresh()->load('floor:id,name,sort_order'))]);
    }

    public function destroy(Request $request, User $staff): JsonResponse
    {
        $this->assertTenantStaff($staff);
        $this->authorize('delete', $staff);

        $data = $request->validate([
            'actor_password' => ['required', 'string'],
        ]);

        /** @var User $actor */
        $actor = $request->user();
        VerifiesActorPassword::assert($actor, $data['actor_password']);

        if ($staff->role === UserRole::SuperAdmin) {
            throw ValidationException::withMessages([
                'staff' => ['Cannot delete the restaurant owner.'],
            ]);
        }

        $snapshot = $this->staffActivitySnapshot($staff);

        $this->sessions->revokeAll($staff);

        if ($staff->profile_picture) {
            Storage::disk('public')->delete($staff->profile_picture);
        }
        if ($staff->cnic_picture) {
            Storage::disk('public')->delete($staff->cnic_picture);
        }
        if ($staff->cnic_back_picture) {
            Storage::disk('public')->delete($staff->cnic_back_picture);
        }

        $staff->delete();

        $this->activity->record('staff.deleted', null, [
            'subject_type' => User::class,
            'subject_id' => $staff->id,
            'subject_label' => $staff->fullName(),
            'properties' => ['deleted' => $snapshot],
        ]);

        return response()->json(['ok' => true]);
    }

    public function resendInvite(User $staff): JsonResponse
    {
        $this->assertTenantStaff($staff);
        $this->authorize('update', $staff);

        $invite = $this->invites->resend($staff);

        return response()->json([
            'ok' => true,
            'expires_at' => $invite->expires_at,
        ]);
    }

    public function revokeInvite(User $staff): JsonResponse
    {
        $this->assertTenantStaff($staff);
        $this->authorize('update', $staff);

        $count = $this->invites->revoke($staff);

        return response()->json([
            'ok' => true,
            'revoked' => $count,
        ]);
    }

    protected function assertTenantStaff(User $staff): void
    {
        if ($staff->tenant_id !== TenantContext::id()) {
            abort(404);
        }
    }

    protected function storeUpload(?UploadedFile $file, string $directory): ?string
    {
        if (! $file) {
            return null;
        }

        return $file->store($directory, 'public');
    }

    /**
     * @return array<string, mixed>
     */
    protected function staffActivitySnapshot(User $user): array
    {
        return [
            'first_name' => $user->first_name,
            'last_name' => $user->last_name,
            'email' => $user->email,
            'mobile_number' => $user->mobile_number,
            'other_mobile_number' => $user->other_mobile_number,
            'address' => $user->address,
            'cnic_number' => $user->cnic_number,
            'role' => $user->role->value,
            'floor_id' => $user->floor_id,
            'floor_ids' => $user->floor_ids ?? [],
            'is_active' => (bool) $user->is_active,
        ];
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
            'other_mobile_number' => $user->other_mobile_number,
            'address' => $user->address,
            'cnic_number' => $user->cnic_number,
            'cnic_picture' => $user->cnic_picture
                ? url('storage/'.$user->cnic_picture)
                : null,
            'cnic_back_picture' => $user->cnic_back_picture
                ? url('storage/'.$user->cnic_back_picture)
                : null,
            'profile_picture' => $user->profile_picture
                ? url('storage/'.$user->profile_picture)
                : null,
            'role' => $user->role->value,
            'role_label' => match ($user->role) {
                UserRole::SuperAdmin => 'Restaurant Owner',
                UserRole::Admin => 'Restaurant Admin',
                UserRole::Manager => 'Floor Manager',
                UserRole::Kitchen => 'Kitchen Staff',
                UserRole::Waiter => 'Waiter',
                default => $user->role->label(),
            },
            'floor_id' => $user->floor_id,
            'floor_ids' => $user->floor_ids ?? ($user->floor_id ? [$user->floor_id] : []),
            'floor' => $user->floor
                ? [
                    'id' => $user->floor->id,
                    'name' => $user->floor->name,
                    'sort_order' => $user->floor->sort_order,
                ]
                : null,
            'is_active' => (bool) $user->is_active,
            'can_sign_in' => $user->role->canSignIn(),
            'must_change_password' => (bool) $user->must_change_password,
        ];
    }
}
