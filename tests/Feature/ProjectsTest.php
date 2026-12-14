<?php

namespace Lookout\Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Lookout\Lookout;
use Lookout\Models\Issue;
use Lookout\Models\McpToken;
use Lookout\Services\Settings;
use Lookout\Services\Sources;
use Lookout\Tests\TestCase;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Two projects with a NightOwl database each: "fair" is the host's own (the 'testing' connection), "top100" has its
 * own SQLite database. The host holds projects, services and spans.
 */
final class ProjectsTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set([
            'cache.default' => 'array',
            'database.connections.proj_top100' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'lookout.connection' => 'testing',
            'lookout.sources.enabled' => true,
            'lookout.sources.connection' => 'testing',
            'lookout.sources.nightowl_project' => 'fair',
            'lookout.sources.nightowl_project_label' => 'The Fair',
            'lookout.projects' => ['top100' => ['label' => 'Top 100', 'connection' => 'proj_top100']],
        ]);
    }

    protected function defineDatabaseMigrations(): void
    {
        parent::defineDatabaseMigrations();
        $this->loadMigrationsFrom(__DIR__.'/../../database/sources');
    }

    protected function setUp(): void
    {
        parent::setUp();

        nightowlTables();
        config(['lookout.connection' => 'testing', 'lookout.projects' => ['top100' => ['label' => 'Top 100', 'connection' => 'proj_top100']]]);
        nightowlTables('proj_top100');
        Lookout::useProject(null);
    }

    protected function tearDown(): void
    {
        Lookout::useProject(null);

        parent::tearDown();
    }

    public function test_the_connection_follows_the_selected_project(): void
    {
        $this->assertSame('testing', Lookout::connection());
        $this->assertSame('testing', Lookout::hostConnection());

        Lookout::useProject('fair');
        $this->assertSame('testing', Lookout::connection());

        $this->assertSame('proj_top100', Lookout::usingProject('top100', fn (): string => Lookout::connection()));
        $this->assertSame('fair', Lookout::project());

        Lookout::useProject(null);
        $this->assertSame('testing', Lookout::connection());
        $this->assertSame(['fair', 'top100'], Lookout::nightowlProjects());
    }

    public function test_a_project_without_a_nightowl_database_is_not_found(): void
    {
        $this->expectException(NotFoundHttpException::class);

        Lookout::usingProject('shared', fn (): string => Lookout::connection());
    }

    public function test_models_read_and_write_the_database_of_their_project(): void
    {
        $this->issue('testing', 'FairError');
        $this->issue('proj_top100', 'TopError');

        $this->assertSame(['FairError'], Issue::query()->pluck('exception_class')->all());
        $this->assertSame(['TopError'], Lookout::usingProject('top100', fn (): array => Issue::query()->pluck('exception_class')->all()));
    }

    public function test_the_api_reads_the_project_named_in_the_query_and_resets_it_afterwards(): void
    {
        $admin = $this->admin();
        // The telemetry endpoints need a real NightOwl (PostgreSQL) schema; settings read the same connection.
        $this->actingAs($admin)->putJson('/lookout/api/settings/auto-resolve?project=top100', ['days' => 7])->assertOk();
        $this->assertNull(Lookout::project());

        $days = fn (string $query): ?int => $this->actingAs($admin)->getJson('/lookout/api/settings'.$query)->assertOk()->json('auto_resolve_days');

        $this->assertNull($days(''));
        $this->assertSame(7, $days('?project=top100'));
        $this->assertNull($days('?project=fair'));
        $this->assertNull(Lookout::project());

        $this->actingAs($admin)->getJson('/lookout/api/settings?project=shared')->assertNotFound();
        $this->assertNull(Lookout::project());
        // The catalog is the host's whichever project is asked for.
        $this->actingAs($admin)->getJson('/lookout/api/sources?project=shared')->assertOk();
    }

    public function test_settings_are_kept_per_project(): void
    {
        $this->assertNull(Lookout::usingProject('fair', fn () => Settings::autoResolveDays()));
        Lookout::usingProject('top100', fn () => app(Settings::class)->saveAutoResolveDays(14));

        $this->assertNull(Lookout::usingProject('fair', fn () => Settings::autoResolveDays()));
        $this->assertSame(14, Lookout::usingProject('top100', fn () => Settings::autoResolveDays()));
    }

    public function test_auto_resolve_runs_in_every_project(): void
    {
        $old = now('UTC')->subDays(40)->format('Y-m-d H:i:s');
        $this->issue('testing', 'FairError', ['last_seen_at' => $old]);
        $this->issue('proj_top100', 'TopError', ['last_seen_at' => $old]);
        foreach (['fair' => 7, 'top100' => 14] as $project => $days) {
            Lookout::usingProject($project, fn () => app(Settings::class)->saveAutoResolveDays($days));
        }

        $this->assertSame(0, Artisan::call('lookout:auto-resolve'));

        $this->assertSame('resolved', DB::connection('testing')->table('nightowl_issues')->value('status'));
        $this->assertSame('resolved', DB::connection('proj_top100')->table('nightowl_issues')->value('status'));
        $this->assertNull(Lookout::project());
    }

    public function test_the_project_command_registers_the_project_and_its_nightowl_service_once(): void
    {
        $this->assertSame(1, Artisan::call('lookout:project', ['project' => 'unknown']));

        $this->assertSame(0, Artisan::call('lookout:project', ['project' => 'fair', '--label' => 'The Fair', '--service-label' => 'Laravel']));
        $this->assertSame(0, Artisan::call('lookout:project', ['project' => 'top100', '--label' => 'Top 100', '--service-label' => 'Laravel']));
        $this->assertSame(0, Artisan::call('lookout:project', ['project' => 'top100', '--label' => 'Top 100']));

        $catalog = app(Sources::class)->catalog();
        $this->assertSame(['fair', 'top100'], collect($catalog['projects'])->pluck('slug')->sort()->values()->all());
        $this->assertTrue(collect($catalog['projects'])->every(fn (array $p): bool => $p['telemetry']));
        $this->assertSame(['fair/laravel', 'top100/laravel'], collect($catalog['services'])->pluck('key')->sort()->values()->all());

        $this->assertSame('fair/laravel', Sources::key(Sources::nightowl(app(Sources::class)->scoped())));
        $this->assertSame('top100/laravel', Lookout::usingProject('top100', fn (): string => Sources::key(Sources::nightowl(app(Sources::class)->scoped()))));
    }

    public function test_the_mcp_tools_take_a_project(): void
    {
        $this->issue('testing', 'FairError');
        $this->issue('proj_top100', 'TopError');
        $token = McpToken::issue($this->admin(), 'reader')['plain_token'];

        $call = fn (array $arguments): array => $this->postJson('/mcp/lookout', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'list_issues', 'arguments' => (object) $arguments],
        ], ['Authorization' => "Bearer {$token}"])->assertOk()->json('result.structuredContent.issues');

        $this->assertSame(['FairError'], collect($call([]))->pluck('class')->all());
        $this->assertSame(['TopError'], collect($call(['project' => 'top100']))->pluck('class')->all());
        $this->assertSame(['FairError'], collect($call([]))->pluck('class')->all());

        $tools = collect($this->postJson('/mcp/lookout', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => (object) ['per_page' => 50]],
            ['Authorization' => "Bearer {$token}"])->json('result.tools'))->keyBy('name');
        $this->assertArrayHasKey('project', (array) $tools['list_issues']['inputSchema']['properties']);
    }

    private function issue(string $connection, string $class, array $overrides = []): int
    {
        $now = now('UTC')->format('Y-m-d H:i:s');

        return DB::connection($connection)->table('nightowl_issues')->insertGetId([
            'type' => 'exception', 'environment' => 'production', 'status' => 'open', 'exception_class' => $class,
            'group_hash' => md5($class), 'first_seen_at' => $now, 'last_seen_at' => $now, 'created_at' => $now, 'updated_at' => $now, ...$overrides,
        ]);
    }
}
