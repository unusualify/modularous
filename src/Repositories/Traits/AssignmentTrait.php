<?php

namespace Unusualify\Modularous\Repositories\Traits;

use Illuminate\Database\Query\Builder;
use Unusualify\Modularous\Entities\Assignment;
use Unusualify\Modularous\Models\Model;
use Unusualify\Modularous\Traits\Allowable;

trait AssignmentTrait
{
    use Allowable;

    protected bool $hasUserAwareCacheAssignmentTrait = true;

    /**
     * @param array $columns
     * @param array $inputs
     * @return array
     */
    public function setColumnsAssignmentTrait($columns, $inputs)
    {
        $traitName = get_class_short_name(__TRAIT__);

        $_columns = collect($inputs)->reduce(function ($acc, $curr) {
            if (preg_match('/assignment/', $curr['type'])) {
                $acc[] = $curr['name'];
            }

            return $acc;
        }, []);

        $columns[$traitName] = array_unique(array_merge($this->traitColumns[$traitName] ?? [], $_columns));

        return $columns;
    }

    /**
     * @param Model $object
     * @param array $fields
     * @param array $schema
     * @return array
     */
    public function getFormFieldsAssignmentTrait($object, $fields, $schema = [])
    {
        // set, cast, unset or manipulate the fields by using object, fields and schema

        $columns = $this->getColumns(__TRAIT__);

        foreach ($columns as $column) {
            $fields[$column] = $object->getKey();
        }

        return $fields;
    }

    /**
     * @param Builder $query
     * @param array $scopes
     * @return void
     */
    public function filterAssignmentTrait($query, &$scopes)
    {
        // set, cast, unset or manipulate the scopes by using query and scopes
        $scopes['everAssignedToYourRoleOrHasAuthorization'] = true;
    }

    /**
     * Status slug => scope names for the assignment filters (no role gating, no database access).
     *
     * @return array<string, array<int, string>>
     */
    public function getFilterScopeMapAssignmentTrait(): array
    {
        return [
            'my-assignments' => ['isActiveAssignee'],
            'your-role-assignments' => ['isActiveAssigneeForYourRole'],
            'completed-assignments' => ['completedAssignments'],
            'pending-assignments' => ['pendingAssignments'],
            'your-completed-assignments' => ['yourCompletedAssignments'],
            'team-completed-assignments' => ['teamCompletedAssignments'],
            'your-pending-assignments' => ['yourPendingAssignments'],
            'team-pending-assignments' => ['teamPendingAssignments'],
        ];
    }

    public function getTableFiltersAssignmentTrait($scope = null): array
    {
        $tableFilters = [];

        $tableFilters[] = [
            'name' => ___('listing.filter.my-assignments'),
            'slug' => 'my-assignments',
            'methods' => 'getCountFor',
            'params' => ['isActiveAssignee'],
            'scopes' => ['isActiveAssignee'],
        ];
        $tableFilters[] = [
            'name' => ___('listing.filter.your-role-assignments'),
            'slug' => 'your-role-assignments',
            'methods' => 'getCountFor',
            'params' => ['isActiveAssigneeForYourRole'],
            'scopes' => ['isActiveAssigneeForYourRole'],
        ];

        $assignableTotalDataPermission = $this->isAllowedItem(
            item: ['allowedRoles' => ['superadmin', 'admin', 'manager']],
            searchKey: 'allowedRoles',
            disallowIfUnauthenticated: true
        );

        if ($assignableTotalDataPermission) {
            $tableFilters[] = [
                'name' => ___('listing.filter.completed-assignments'),
                'slug' => 'completed-assignments',
                'methods' => 'getCountFor',
                'params' => ['completedAssignments'],
                'scopes' => ['completedAssignments'],
            ];
            $tableFilters[] = [
                'name' => ___('listing.filter.pending-assignments'),
                'slug' => 'pending-assignments',
                'methods' => 'getCountFor',
                'params' => ['pendingAssignments'],
                'scopes' => ['pendingAssignments'],
            ];
        }

        $tableFilters[] = [
            'name' => ___('listing.filter.your-completed-assignments'),
            'slug' => 'your-completed-assignments',
            'methods' => 'getCountFor',
            'params' => ['yourCompletedAssignments'],
            'scopes' => ['yourCompletedAssignments'],
        ];
        $tableFilters[] = [
            'name' => ___('listing.filter.team-completed-assignments'),
            'slug' => 'team-completed-assignments',
            'methods' => 'getCountFor',
            'params' => ['teamCompletedAssignments'],
            'scopes' => ['teamCompletedAssignments'],
        ];
        $tableFilters[] = [
            'name' => ___('listing.filter.your-pending-assignments'),
            'slug' => 'your-pending-assignments',
            'methods' => 'getCountFor',
            'params' => ['yourPendingAssignments'],
            'scopes' => ['yourPendingAssignments'],
        ];
        $tableFilters[] = [
            'name' => ___('listing.filter.team-pending-assignments'),
            'slug' => 'team-pending-assignments',
            'methods' => 'getCountFor',
            'params' => ['teamPendingAssignments'],
            'scopes' => ['teamPendingAssignments'],
        ];

        return $tableFilters;
    }

    public function getAssignments($id)
    {
        $assignments = Assignment::where('assignable_id', $id)
            ->where('assignable_type', get_class($this->model))
            ->orderBy('created_at', 'desc')
            ->get();

        return $assignments;
    }
}
