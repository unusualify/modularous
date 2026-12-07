<?php

namespace Unusualify\Modularous\Repositories\Traits;

use Unusualify\Modularous\Models\Model;

trait AuthorizableTrait
{
    /**
     * @param Model $object
     * @param array $fields
     * @param array $schema
     * @return array
     */
    public function getFormFieldsAuthorizableTrait($object, $fields, $schema = [])
    {
        // set, cast, unset or manipulate the fields by using object, fields and schema
        if (isset($schema['authorized_id']) && $object->authorization_record_exists) {
            $fields['authorized_id'] = $object->authorizationRecord->authorized_id;
            $fields['authorized_type'] = $object->authorizationRecord->authorized_type;
            if (! in_array('Unusualify\Modularous\Entities\Traits\HasUuid', class_uses_recursive($fields['authorized_type']))) {
                $fields['authorized_id'] = intval($fields['authorized_id']);
            }
        }

        return $fields;
    }

    /**
     * Status slug => scopes for the authorization filters (no database access, no role gate).
     *
     * @return array<string, array{scopes: array<int, string>, allowedRoles?: array<int, string>|null}>
     */
    public function getFilterScopeMapAuthorizableTrait(): array
    {
        return [
            'authorized' => ['scopes' => ['hasAnyAuthorization']],
            'unauthorized' => ['scopes' => ['unauthorized']],
            'your-authorizations' => ['scopes' => ['isAuthorizedToYou']],
            // Drill-down slug for the team metrics ("authorized to your role"); not a tab, so it is not in getTableFilters().
            'your-role-authorizations' => ['scopes' => ['isAuthorizedToYourRole']],
            // "Order Messages" drill-downs: press releases whose latest chat message is from the client, per authorization.
            'unanswered-messages' => ['scopes' => ['hasUnansweredChatMessageFromClient', 'isAuthorizedToYou']],
            'your-role-unanswered-messages' => ['scopes' => ['hasUnansweredChatMessageFromClient', 'isAuthorizedToYourRole']],
        ];
    }

    public function getTableFiltersAuthorizableTrait($scope = null): array
    {
        $model = $this->getModel();

        $tableFilters = [];

        if ($model->hasAuthorizationUsage()) {
            $tableFilters[] = [
                'name' => ___('listing.filter.authorized'),
                'slug' => 'authorized',
                'methods' => 'getCountFor',
                'params' => ['hasAnyAuthorization'],
                'scopes' => ['hasAnyAuthorization'],
            ];

            $tableFilters[] = [
                'name' => ___('listing.filter.unauthorized'),
                'slug' => 'unauthorized',
                'methods' => 'getCountFor',
                'params' => ['unauthorized'],
                'scopes' => ['unauthorized'],
            ];
        }

        $tableFilters[] = [
            'name' => ___('listing.filter.your-authorizations'),
            'slug' => 'your-authorizations',
            'methods' => 'getCountFor',
            'params' => ['isAuthorizedToYou'],
            'scopes' => ['isAuthorizedToYou'],
        ];

        return $tableFilters;
    }
}
