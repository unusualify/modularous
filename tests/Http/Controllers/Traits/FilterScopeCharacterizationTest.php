<?php

declare(strict_types=1);

namespace Unusualify\Modularous\Tests\Http\Controllers\Traits;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Unusualify\Modularous\Entities\User;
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

        // Assignment and authorization slugs are resolved by the repository registry (the status switch no longer
        // handles them). Ungated here; the role gate has its own tests below.
        $this->controllerWithRegistry([
            'my-assignments' => ['scopes' => ['isActiveAssignee']],
            'your-role-assignments' => ['scopes' => ['isActiveAssigneeForYourRole']],
            'completed-assignments' => ['scopes' => ['completedAssignments']],
            'pending-assignments' => ['scopes' => ['pendingAssignments']],
            'your-completed-assignments' => ['scopes' => ['yourCompletedAssignments']],
            'team-completed-assignments' => ['scopes' => ['teamCompletedAssignments']],
            'your-pending-assignments' => ['scopes' => ['yourPendingAssignments']],
            'team-pending-assignments' => ['scopes' => ['teamPendingAssignments']],
            'authorized' => ['scopes' => ['hasAnyAuthorization']],
            'unauthorized' => ['scopes' => ['unauthorized']],
            'your-authorizations' => ['scopes' => ['isAuthorizedToYou']],
        ]);
    }

    protected function tearDown(): void
    {
        Mockery::close();

        parent::tearDown();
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

    public function test_registry_resolves_composite_slug_to_multiple_scopes(): void
    {
        $this->controllerWithRegistry(['team-open' => ['scopes' => ['teamPendingAssignments', 'isAuthorizedToYou']]]);

        $this->assertSame(
            ['teamPendingAssignments' => true, 'isAuthorizedToYou' => true],
            $this->scopeFor('team-open')
        );
    }

    public function test_registry_denies_gated_slug_when_user_lacks_the_role(): void
    {
        $this->controllerWithRegistry([
            'completed-assignments' => ['scopes' => ['completedAssignments'], 'allowedRoles' => ['manager']],
        ]);

        // No authenticated user: the filter must match no rows, not the unfiltered list.
        $this->assertSame(['id' => []], $this->scopeFor('completed-assignments'));
    }

    public function test_registry_applies_gated_slug_when_user_has_the_role(): void
    {
        $user = Mockery::mock(User::class);
        $user->shouldReceive('hasRole')->andReturn(true);
        Auth::setUser($user);

        $this->controllerWithRegistry([
            'completed-assignments' => ['scopes' => ['completedAssignments'], 'allowedRoles' => ['manager']],
        ]);

        $this->assertSame(['completedAssignments' => true], $this->scopeFor('completed-assignments'));
    }

    public function test_registry_does_not_claim_stateable_slugs(): void
    {
        $this->controllerWithRegistry(['my-assignments' => ['scopes' => ['isActiveAssignee']]]);

        $this->assertSame(['isStateable' => 'in-review'], $this->scopeFor('isStateableInReview'));
    }

    private function scopeForFilters(array $filters): array
    {
        $this->controller->setRequest(Request::create('/', 'GET', [
            'filter' => json_encode($filters),
        ]));

        return $this->controller->invokeFilterScope();
    }

    public function test_combined_status_and_registry_slug_narrow_the_same_query(): void
    {
        $this->assertEqualsCanonicalizing(
            ['isStateable' => 'in-review', 'isActiveAssignee' => true],
            $this->scopeForFilters(['status' => 'isStateableInReview', 'scopes' => ['my-assignments']])
        );
    }

    public function test_combined_filter_ignores_unknown_slugs(): void
    {
        $this->assertSame(
            ['isStateable' => 'in-review'],
            $this->scopeForFilters(['status' => 'isStateableInReview', 'scopes' => ['not-a-registry-slug']])
        );
    }

    public function test_combined_filter_cannot_name_a_raw_scope(): void
    {
        // Only registry slugs are accepted, so a raw scope name never becomes a scope call.
        $this->assertSame([], $this->scopeForFilters(['scopes' => ['isActiveAssignee']]));
    }

    public function test_combined_filter_denies_a_gated_slug_the_user_cannot_see(): void
    {
        $this->controllerWithRegistry([
            'my-assignments' => ['scopes' => ['isActiveAssignee'], 'allowedRoles' => ['manager']],
        ]);

        $this->assertEqualsCanonicalizing(
            ['isStateable' => 'in-review', 'id' => []],
            $this->scopeForFilters(['status' => 'isStateableInReview', 'scopes' => ['my-assignments']])
        );
    }

    /**
     * Without a repository the registry is empty, so an assignment slug is no longer a known status.
     * Only controllers with a repository call filterScope() with these slugs today.
     */
    public function test_assignment_slug_is_unknown_without_a_repository(): void
    {
        $this->controller->repository = null;

        $this->assertSame([], $this->scopeFor('completed-assignments'));
    }
}
