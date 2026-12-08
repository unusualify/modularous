<?php

namespace Unusualify\Modularous\Entities\Scopes;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Spatie\Permission\PermissionRegistrar;
use Unusualify\Modularous\Entities\Assignment;
use Unusualify\Modularous\Entities\Enums\AssignmentStatus;

trait AssignableScopes
{
    public function getUserForAssignable($user = null)
    {
        if (! Auth::check() && ! $user) {
            return null;
        }

        $user = $user ?? Auth::user();

        if (! $user) {
            return null;
        }

        return $user;
    }

    /**
     * Scope to check if the current user is the assignee
     *
     * @param Builder $query
     * @return Builder
     */
    public function scopeIsActiveAssignee($query, $user = null)
    {
        if (! ($user = $this->getUserForAssignable($user))) {
            return $query;
        }

        $assignmentTable = (new Assignment)->getTable();
        $modelTable = $this->getTable();
        $modelClass = get_class($this);
        $userClass = get_class($user);

        return $query->whereExists(function ($subQuery) use ($assignmentTable, $modelTable, $modelClass, $user, $userClass) {
            // Create a SQL string for the subquery
            $latestAssignmentSql = \DB::table($assignmentTable)
                ->select(\DB::raw('MAX(created_at)'))
                ->whereColumn("{$assignmentTable}.assignable_id", "{$modelTable}.id")
                ->where("{$assignmentTable}.assignable_type", $modelClass)
                ->toSql();

            $subQuery->select(\DB::raw(1))
                ->from($assignmentTable)
                ->whereColumn("{$assignmentTable}.assignable_id", "{$modelTable}.id")
                ->where("{$assignmentTable}.assignable_type", $modelClass)
                ->where("{$assignmentTable}.assignee_id", $user->id)
                ->where("{$assignmentTable}.assignee_type", $userClass)
                ->whereRaw("{$assignmentTable}.created_at = ({$latestAssignmentSql})", [$modelClass]);
        });
    }

    /**
     * Scope to check if the current user is the assignee for their role
     *
     * @param Builder $query
     * @return Builder
     */
    public function scopeIsActiveAssigneeForYourRole($query, $user = null)
    {
        if (! ($user = $this->getUserForAssignable($user))) {
            return $query;
        }

        // Ensure the user model uses roles and retrieve role IDs
        if (! method_exists($user, 'roles')) {
            return $query->whereRaw('1 = 0'); // Return no results if roles aren't available
        }

        $userRoles = $user->roles;
        $userRoleIds = $userRoles->pluck('id')->toArray();
        $userClass = get_class($user);

        if (empty($userRoleIds)) {
            // User has no roles, so cannot match any assignments by role
            return $query->whereRaw('1 = 0'); // Return no results
        }

        $assignmentTable = (new Assignment)->getTable();
        $modelTable = $this->getTable();
        $modelClass = get_class($this);
        $modelHasRolesTable = config('permission.table_names.model_has_roles');
        $modelMorphKey = config('permission.column_names.model_morph_key');
        $rolePivotKey = app(PermissionRegistrar::class)->pivotRole;

        $query->whereExists(function ($subQuery) use ($assignmentTable, $modelTable, $modelClass, $userClass, $userRoleIds, $modelHasRolesTable, $modelMorphKey, $rolePivotKey) {
            $subQuery->select(\DB::raw(1))
                ->from($assignmentTable)
                ->whereColumn("{$assignmentTable}.assignable_id", "{$modelTable}.id")
                ->where("{$assignmentTable}.assignable_type", $modelClass)
                ->where("{$assignmentTable}.assignee_type", $userClass)
                ->whereIn("{$assignmentTable}.assignee_id", function ($roleSubQuery) use ($modelHasRolesTable, $modelMorphKey, $rolePivotKey, $userClass, $userRoleIds) {
                    $roleSubQuery->select($modelMorphKey)
                        ->from($modelHasRolesTable)
                        ->where('model_type', $userClass)
                        ->whereIn($rolePivotKey, $userRoleIds);
                })
                ->whereRaw("{$assignmentTable}.created_at = (
                    SELECT MAX(created_at)
                    FROM {$assignmentTable} AS latest
                    WHERE latest.assignable_id = {$assignmentTable}.assignable_id
                    AND latest.assignable_type = ?
                )", [$modelClass]);
        });

        return $query;
    }

    /**
     * Scope to get the last status assignment
     *
     * @param Builder $query
     * @return Builder
     */
    public function scopeLastStatusAssignment($query, $status, $dateColumn = null, $dateRange = null)
    {
        $assignmentTable = (new Assignment)->getTable();
        $modelTable = $this->getTable();
        $modelClass = get_class($this);

        $userTimezone = session('modularous_timezone') ?? session('timezone') ?? 'Europe/London';

        return $query->whereExists(function ($subQuery) use ($assignmentTable, $modelTable, $modelClass, $status, $dateColumn, $dateRange, $userTimezone) {
            // The date column name is part of the SQL, so it is whitelisted; the dates are bound parameters.
            $dateConstraint = $this->resolveLastAssignmentDateConstraint($dateColumn, $dateRange, $userTimezone);

            $latestSql = "SELECT MAX(latest.created_at) FROM {$assignmentTable} AS latest"
                . " WHERE latest.assignable_id = {$modelTable}.id AND latest.assignable_type = ?";
            $bindings = [$modelClass];

            if ($dateConstraint) {
                $latestSql .= " AND {$dateConstraint['sql']}";
                $bindings = [...$bindings, ...$dateConstraint['bindings']];
            }

            $subQuery->select(\DB::raw(1))
                ->from($assignmentTable)
                ->whereColumn("{$assignmentTable}.assignable_id", "{$modelTable}.id")
                ->where("{$assignmentTable}.assignable_type", $modelClass)
                ->where("{$assignmentTable}.status", $status)
                ->whereRaw("{$assignmentTable}.created_at = ({$latestSql})", $bindings);
        });
    }

    /**
     * Columns allowed as the date filter of scopeLastStatusAssignment.
     *
     * @return string[]
     */
    protected function assignmentDateColumns(): array
    {
        return ['created_at', 'updated_at', 'due_at'];
    }

    /**
     * Turn the date filter of scopeLastStatusAssignment into a parameterized SQL fragment on the `latest` alias.
     *
     * @param mixed $dateRange [start], [start, end], 'today', 'this_week' or 'this_month'
     * @return array{sql: string, bindings: array<int, string>}|null
     *
     * @throws \InvalidArgumentException when the column is not whitelisted or a date is not parseable
     */
    protected function resolveLastAssignmentDateConstraint($dateColumn, $dateRange, string $userTimezone): ?array
    {
        if (! $dateColumn || ! $dateRange) {
            return null;
        }

        if (! is_string($dateColumn) || ! in_array($dateColumn, $this->assignmentDateColumns(), true)) {
            throw new \InvalidArgumentException('Invalid assignment date column.');
        }

        $column = "latest.{$dateColumn}";

        if (is_array($dateRange)) {
            $dates = array_values($dateRange);

            if (count($dates) === 1) {
                return [
                    'sql' => "{$column} >= ?",
                    'bindings' => [$this->normalizeAssignmentDate($dates[0])],
                ];
            }

            if (count($dates) === 2) {
                return [
                    'sql' => "{$column} BETWEEN ? AND ?",
                    'bindings' => [$this->normalizeAssignmentDate($dates[0]), $this->normalizeAssignmentDate($dates[1])],
                ];
            }

            return null;
        }

        if (! is_string($dateRange)) {
            return null;
        }

        // Local day/week/month boundaries of the user, converted to UTC for the database comparison
        $now = now($userTimezone);

        [$start, $end] = match ($dateRange) {
            'today' => [$now->copy()->startOfDay(), $now->copy()->endOfDay()],
            'this_week' => [$now->copy()->startOfWeek(), $now->copy()->endOfWeek()],
            'this_month' => [$now->copy()->startOfMonth(), $now->copy()->endOfMonth()],
            default => [null, null],
        };

        if (! $start || ! $end) {
            return null;
        }

        return [
            'sql' => "{$column} BETWEEN ? AND ?",
            'bindings' => [$start->utc()->format('Y-m-d H:i:s'), $end->utc()->format('Y-m-d H:i:s')],
        ];
    }

    /**
     * @throws \InvalidArgumentException
     */
    protected function normalizeAssignmentDate(mixed $value): string
    {
        if (! is_string($value) || trim($value) === '') {
            throw new \InvalidArgumentException('Invalid assignment date value.');
        }

        try {
            return Carbon::parse($value)->format('Y-m-d H:i:s');
        } catch (\Throwable $e) {
            throw new \InvalidArgumentException('Invalid assignment date value.', previous: $e);
        }
    }

    /**
     * Scope to get the completed assignments
     *
     * @param Builder $query
     * @return Builder
     */
    public function scopeCompletedAssignments($query)
    {
        return $query->lastStatusAssignment(AssignmentStatus::COMPLETED);
    }

    /**
     * Scope to get the completed assignments for the current user
     *
     * @param Builder $query
     * @return Builder
     */
    public function scopeYourCompletedAssignments($query)
    {
        return $query->lastStatusAssignment(AssignmentStatus::COMPLETED)->isActiveAssignee();
    }

    /**
     * Scope to get the completed assignments for the current user's role
     *
     * @param Builder $query
     * @return Builder
     */
    public function scopeTeamCompletedAssignments($query)
    {
        return $query->lastStatusAssignment(AssignmentStatus::COMPLETED)->isActiveAssigneeForYourRole();
    }

    /**
     * Scope to get the pending assignments
     *
     * @param Builder $query
     * @return Builder
     */
    public function scopePendingAssignments($query)
    {
        return $query->lastStatusAssignment(AssignmentStatus::PENDING);
    }

    /**
     * Scope to get the pending assignments for the current user
     *
     * @param Builder $query
     * @return Builder
     */
    public function scopeYourPendingAssignments($query)
    {
        return $query->lastStatusAssignment(AssignmentStatus::PENDING)->isActiveAssignee();
    }

    /**
     * Scope to get the pending assignments for the current user's role
     *
     * @param Builder $query
     * @return Builder
     */
    public function scopeTeamPendingAssignments($query)
    {
        return $query->lastStatusAssignment(AssignmentStatus::PENDING)->isActiveAssigneeForYourRole();
    }

    /**
     * Scope to get the cancelled assignments
     *
     * @param Builder $query
     * @return Builder
     */
    public function scopeCancelledAssignments($query)
    {
        return $query->lastStatusAssignment(AssignmentStatus::CANCELLED);
    }

    /**
     * Check if the current user has ever been assigned to the model
     *
     * @return bool
     */
    public function scopeEverAssignedToYou($query)
    {
        if (! ($user = $this->getUserForAssignable())) {
            return $query;
        }

        return $query->whereHas('assignments', function ($query) use ($user) {
            $query->isAssignee($user);
        });
    }

    /**
     * Scope to find models that have ever been assigned to users with the same roles as the current user
     *
     * @param Builder $query
     * @return Builder
     */
    public function scopeEverAssignedToYourRole($query)
    {
        if (! ($user = $this->getUserForAssignable())) {
            return $query;
        }

        $userModel = get_class($user);
        $userRoles = $user->roles;

        // Find models that have been assigned to any user with the same role
        return $query->whereHas('assignments', function ($assignmentQuery) use ($userModel, $userRoles) {
            $assignmentQuery->isAssigneeType($userModel)
                ->isAssigneeRole($userRoles);
        });
    }

    /**
     * Scope to check if the current user has ever been assigned to the model or has authorization
     *
     * @param Builder $query
     * @return Builder
     */
    public function scopeEverAssignedToYouOrHasAuthorization($query)
    {
        if (! ($user = $this->getUserForAssignable())) {
            return $query;
        }

        if (in_array('Spatie\Permission\Traits\HasRoles', class_uses_recursive($user))) {
            // Get roles to check from model's static property if defined
            $rolesToCheck = static::$assignableRolesToCheck ?? null;

            // If no specific roles defined, get all roles from the user
            if (! (is_null($rolesToCheck) || empty($rolesToCheck))) {
                // Check for specific roles
                // $roleModel = config('permission.models.role');
                // $existingRoles = $roleModel::whereIn('name', $rolesToCheck)->get();

                // if (! $user->hasRole($existingRoles->map(fn ($role) => $role->name)->toArray())) {
                if (! $user->roles_meta->contains(fn ($role) => in_array($role->name, $rolesToCheck))) {
                    return $query;
                }
            }
        }

        return $query->everAssignedToYou($user);
    }

    /**
     * Scope to check if the current user has ever been assigned to the model or has authorization
     *
     * @param Builder $query
     * @return Builder
     */
    public function scopeEverAssignedToYourRoleOrHasAuthorization($query)
    {
        if (! ($user = $this->getUserForAssignable())) {
            return $query;
        }

        if (in_array('Spatie\Permission\Traits\HasRoles', class_uses_recursive($user))) {
            // Get roles to check from model's static property if defined
            $rolesToCheck = static::$assignableRolesToCheck ?? null;

            // If no specific roles defined, get all roles from the user
            if (! (is_null($rolesToCheck) || empty($rolesToCheck))) {
                // Check for specific roles
                // $roleModel = config('permission.models.role');
                // $existingRoles = $roleModel::whereIn('name', $rolesToCheck)->get();
                // if (! $user->hasRole($existingRoles->map(fn ($role) => $role->name)->toArray())) {
                if (! $user->roles_meta->contains(fn ($role) => in_array($role->name, $rolesToCheck))) {
                    return $query;
                }
            }
        }

        return $query->everAssignedToYourRole($user);
    }
}
