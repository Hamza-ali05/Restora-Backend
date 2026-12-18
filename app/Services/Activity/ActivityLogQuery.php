<?php

namespace App\Services\Activity;

use App\Enums\UserRole;
use App\Models\ActivityLog;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

class ActivityLogQuery
{
    /**
     * @return Builder<ActivityLog>
     */
    public function base(?string $tenantId = null): Builder
    {
        $query = ActivityLog::query()->orderByDesc('created_at')->orderByDesc('id');

        if ($tenantId !== null && $tenantId !== '') {
            $query->where('tenant_id', $tenantId);
        }

        return $query;
    }

    /**
     * @param  Builder<ActivityLog>  $query
     * @return Builder<ActivityLog>
     */
    public function applyFilters(Builder $query, Request $request): Builder
    {
        if ($request->filled('actor_id')) {
            $query->where('actor_id', $request->string('actor_id')->toString());
        }
        if ($request->filled('actor_role')) {
            $query->where('actor_role', $request->string('actor_role')->toString());
        }
        if ($request->filled('action')) {
            $query->where('action', $request->string('action')->toString());
        }
        if ($request->filled('action_group')) {
            $group = $request->string('action_group')->toString();
            $query->where('action', 'like', $group.'.%');
        }
        if ($request->filled('severity')) {
            $query->where('severity', $request->string('severity')->toString());
        }
        if ($request->filled('from')) {
            $query->where('created_at', '>=', $request->date('from')->startOfDay());
        }
        if ($request->filled('to')) {
            $query->where('created_at', '<=', $request->date('to')->endOfDay());
        }
        if ($request->filled('subject_type') && $request->filled('subject_id')) {
            $type = $request->string('subject_type')->toString();
            $query->where('subject_id', $request->string('subject_id')->toString())
                ->where(function (Builder $q) use ($type) {
                    $q->where('subject_type', $type)
                        ->orWhere('subject_type', 'like', '%\\'.class_basename($type));
                });
        }
        if ($request->filled('q')) {
            $q = '%'.addcslashes(trim($request->string('q')->toString()), '%_\\').'%';
            $query->where(function (Builder $inner) use ($q) {
                $inner->whereLike('subject_label', $q)
                    ->orWhereLike('actor_name', $q)
                    ->orWhereLike('action', $q);
            });
        }

        return $query;
    }

    /**
     * @param  Builder<ActivityLog>  $query
     * @return Builder<ActivityLog>
     */
    public function applyRoleVisibility(Builder $query, User $user): Builder
    {
        if ($user->role === UserRole::Admin) {
            $query->where('action', 'not like', 'auth.%')
                ->where('action', 'not like', 'staff.invite_%');
        }

        return $query;
    }

    /**
     * @return array<string, mixed>
     */
    public function serialize(ActivityLog $log): array
    {
        return [
            'id' => $log->id,
            'tenant_id' => $log->tenant_id,
            'actor_id' => $log->actor_id,
            'actor_role' => $log->actor_role,
            'actor_name' => $log->actor_name,
            'action' => $log->action,
            'action_group' => str_contains($log->action, '.')
                ? explode('.', $log->action, 2)[0]
                : $log->action,
            'subject_type' => $log->subject_type,
            'subject_id' => $log->subject_id,
            'subject_label' => $log->subject_label,
            'severity' => $log->severity,
            'ip' => $log->ip,
            'properties' => $log->properties,
            'created_at' => $log->created_at,
        ];
    }
}
