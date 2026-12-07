<?php

declare(strict_types=1);

namespace Unusualify\Modularous\Tests\Http\Controllers\Traits;

use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use Unusualify\Modularous\Tests\Http\Controllers\ControllerUsingManageScopes;
use Unusualify\Modularous\Tests\TestCase;

/**
 * Characterization tests for ManageScopes::filterScope().
 *
 * These lock the CURRENT output for every status slug handled by the switch so that
 * the planned refactor (data-driven filter registry) can be verified to be behavior-preserving.
 * When a behavior is intentionally changed, update the expectation here in the same commit.
 */
class FilterScopeCharacterizationTest extends TestCase
{
    protected ControllerUsingManageScopes $controller;

    protected function setUp(): void
    {
        parent::setUp();

        $this->controller = new ControllerUsingManageScopes;
    }

    private function scopeFor(string $status, array $prepend = []): array
    {
        $this->controller->setRequest(Request::create('/', 'GET', [
            'filter' => json_encode(['status' => $status]),
        ]));

        return $this->controller->invokeFilterScope($prepend);
    }

    /**
     * @return array<string, array{0: string, 1: array<string, mixed>}>
     */
    public static function statusSlugProvider(): array
    {
        return [
            // General
            'published' => ['published', ['published' => true]],
            'draft' => ['draft', ['draft' => true]],
            'trash' => ['trash', ['onlyTrashed' => true]],
            'mine' => ['mine', ['mine' => true]],

            // Authorizable
            'authorized' => ['authorized', ['hasAnyAuthorization' => true]],
            'unauthorized' => ['unauthorized', ['unauthorized' => true]],
            'your-authorizations' => ['your-authorizations', ['isAuthorizedToYou' => true]],

            // Assignable
            'my-assignments' => ['my-assignments', ['isActiveAssignee' => true]],
            'your-role-assignments' => ['your-role-assignments', ['isActiveAssigneeForYourRole' => true]],
            'completed-assignments' => ['completed-assignments', ['completedAssignments' => true]],
            'pending-assignments' => ['pending-assignments', ['pendingAssignments' => true]],
            'your-completed-assignments' => ['your-completed-assignments', ['yourCompletedAssignments' => true]],
            'your-pending-assignments' => ['your-pending-assignments', ['yourPendingAssignments' => true]],
            'team-completed-assignments' => ['team-completed-assignments', ['teamCompletedAssignments' => true]],
            'team-pending-assignments' => ['team-pending-assignments', ['teamPendingAssignments' => true]],

            // Stateable (prefix-based, code is kebab-cased from the studly suffix)
            'stateable in-review' => ['isStateableInReview', ['isStateable' => 'in-review']],
            'stateable pending-payment' => ['isStateablePendingPayment', ['isStateable' => 'pending-payment']],

            // Unknown slug: nothing mapped, status dropped
            'unknown slug' => ['does-not-exist', []],
        ];
    }

    #[DataProvider('statusSlugProvider')]
    public function test_status_slug_maps_to_current_scope(string $status, array $expected): void
    {
        $this->assertSame($expected, $this->scopeFor($status));
    }

    public function test_custom_config_table_filter_maps_slug_to_its_scope(): void
    {
        $this->controller->setConfigTableFilters([
            (object) ['name' => 'Custom', 'slug' => 'custom-slug', 'scope' => 'customScope'],
        ]);

        $this->assertSame(['customScope' => true], $this->scopeFor('custom-slug'));
    }

    public function test_custom_config_table_filter_without_scope_uses_slug(): void
    {
        $this->controller->setConfigTableFilters([
            (object) ['name' => 'Plain', 'slug' => 'plain-slug'],
        ]);

        $this->assertSame(['plain-slug' => true], $this->scopeFor('plain-slug'));
    }

    public function test_prepend_scopes_are_kept_first_and_not_overridden(): void
    {
        $result = $this->scopeFor('published', ['parent_id' => 7]);

        $this->assertSame(['parent_id' => 7, 'published' => true], $result);
    }

    public function test_exact_scope_is_merged_under_request_scope(): void
    {
        $this->controller->setFixedFilters(['locale' => 'en']);
        $this->controller->setConfigScopes(['published' => false]);

        // Request-derived scope wins over config scope with the same key
        $this->assertSame(
            ['locale' => 'en', 'published' => true],
            $this->scopeFor('published')
        );
    }

    /**
     * Registry-backed controller: slugs from the repository map resolve through the registry.
     */
    private function controllerWithRegistry(array $map): void
    {
        $this->controller->repository = new class($map)
        {
            public function __construct(private array $map) {}

            public function getFilterScopeMap(): array
            {
                return $this->map;
            }
        };
    }

    /**
     * The registry must produce exactly what the switch produces for every slug it covers.
     */
    public function test_registry_and_switch_agree_for_mapped_slugs(): void
    {
        $map = [
            'my-assignments' => ['isActiveAssignee'],
            'your-role-assignments' => ['isActiveAssigneeForYourRole'],
            'completed-assignments' => ['completedAssignments'],
            'pending-assignments' => ['pendingAssignments'],
            'your-completed-assignments' => ['yourCompletedAssignments'],
            'team-completed-assignments' => ['teamCompletedAssignments'],
            'your-pending-assignments' => ['yourPendingAssignments'],
            'team-pending-assignments' => ['teamPendingAssignments'],
            'authorized' => ['hasAnyAuthorization'],
            'unauthorized' => ['unauthorized'],
            'your-authorizations' => ['isAuthorizedToYou'],
        ];

        foreach (array_keys($map) as $slug) {
            $this->controller->repository = null;
            $fromSwitch = $this->scopeFor($slug);

            $this->controllerWithRegistry($map);
            $fromRegistry = $this->scopeFor($slug);

            $this->assertSame($fromSwitch, $fromRegistry, "registry and switch differ for {$slug}");
        }
    }

    public function test_registry_resolves_composite_slug_to_multiple_scopes(): void
    {
        $this->controllerWithRegistry(['team-open' => ['teamPendingAssignments', 'isAuthorizedToYou']]);

        $this->assertSame(
            ['teamPendingAssignments' => true, 'isAuthorizedToYou' => true],
            $this->scopeFor('team-open')
        );
    }

    public function test_registry_does_not_claim_stateable_slugs(): void
    {
        $this->controllerWithRegistry(['my-assignments' => ['isActiveAssignee']]);

        $this->assertSame(['isStateable' => 'in-review'], $this->scopeFor('isStateableInReview'));
    }

    /**
     * CURRENT behavior: filterScope() does not check allowedRoles for assignment slugs.
     * Role gating only happens when counts are rendered (AssignmentTrait::getTableFiltersAssignmentTrait).
     * This test pins the current (ungated) output on purpose; flip it when the refactor adds the gate.
     */
    public function test_completed_assignments_slug_is_not_role_gated_in_filter_scope_today(): void
    {
        $this->assertSame(['completedAssignments' => true], $this->scopeFor('completed-assignments'));
    }
}
