<?php

declare(strict_types=1);

namespace Unusualify\Modularous\Tests\Http\Controllers\Traits;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Mockery;
use Unusualify\Modularous\Tests\Http\Controllers\ControllerUsingTableFilters;
use Unusualify\Modularous\Tests\TestCase;

/**
 * Characterization tests for TableFilters::getCountsList().
 *
 * Pins the ORDERED slug list the tabs are rendered in. Order is part of the UI contract
 * (and of the cache warmup output), so the refactor must keep it identical.
 */
class TableFiltersCharacterizationTest extends TestCase
{
    protected ControllerUsingTableFilters $controller;

    protected function setUp(): void
    {
        parent::setUp();

        $this->controller = new ControllerUsingTableFilters;
        $this->controller->setRequest(Request::create('/'));
    }

    protected function tearDown(): void
    {
        Mockery::close();

        parent::tearDown();
    }

    public function test_counts_list_slug_order_is_general_then_repository_then_config(): void
    {
        // Repository tabs in the order the assignment/authorizable/stateable traits would contribute them
        $repositoryTabs = [
            'my-assignments',
            'your-role-assignments',
            'completed-assignments',
            'pending-assignments',
            'your-completed-assignments',
            'team-completed-assignments',
            'your-pending-assignments',
            'team-pending-assignments',
            'authorized',
            'unauthorized',
            'your-authorizations',
            'isStateableInReview',
            'isStateablePendingPayment',
        ];

        $this->controller->repository = $this->makeRepositoryMock(array_map(
            fn (string $slug) => ['name' => $slug, 'slug' => $slug],
            $repositoryTabs
        ));

        $this->controller->setConfigTableFilters([
            (object) ['name' => 'Starred', 'slug' => 'starred', 'scope' => 'isStarred'],
        ]);

        $slugs = array_column($this->controller->invokeGetCountsList(), 'slug');

        $this->assertSame(
            array_merge(['all', 'published', 'trash'], $repositoryTabs, ['starred']),
            $slugs
        );
    }

    public function test_main_filters_output_does_not_leak_scopes_key_to_the_payload(): void
    {
        $this->controller->repository = $this->makeRepositoryMock([
            ['name' => 'Mine', 'slug' => 'my-assignments', 'scopes' => ['isActiveAssignee']],
        ]);

        $filters = $this->controller->invokeGetTableMainFilters();

        $mine = collect($filters)->firstWhere('slug', 'my-assignments');

        $this->assertNotNull($mine);
        $this->assertArrayNotHasKey('scopes', $mine);
        $this->assertArrayNotHasKey('params', $mine);
        $this->assertArrayNotHasKey('methods', $mine);
    }

    /**
     * @param array<int, array<string, mixed>> $tableFilters
     * @param array<string, int> $counts
     */
    protected function makeRepositoryMock(array $tableFilters = [], array $counts = []): object
    {
        $model = new class extends Model
        {
            protected $table = 'table_filters_characterization_models';
        };

        $repository = Mockery::mock();
        $repository->shouldReceive('getFillable')->andReturn(['published', 'title']);
        $repository->shouldReceive('hasColumn')->andReturn(true);
        $repository->shouldReceive('isSoftDeletable')->andReturn(true);
        $repository->shouldReceive('getTableFilters')->andReturn(array_map(
            fn (array $filter) => array_merge($filter, [
                'methods' => 'getCountFor',
                'params' => [$filter['slug']],
            ]),
            $tableFilters
        ));
        $repository->shouldReceive('getModel')->andReturn($model);
        $repository->shouldReceive('getCountByStatusSlug')->andReturnUsing(fn (string $slug) => $counts[$slug] ?? 1);
        $repository->shouldReceive('getCountFor')->andReturn(1);

        return $repository;
    }
}
