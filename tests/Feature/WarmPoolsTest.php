<?php

namespace Tests\Feature;

use App\Enums\PoolOs;
use App\Enums\RunnerState;
use App\Jobs\ProvisionRunnerJob;
use App\Models\GitHub\GitHubAccount;
use App\Models\Infrastructure\Environment;
use App\Models\Infrastructure\ProxmoxTarget;
use App\Models\Pools\Pool;
use App\Models\Runners\Runner;
use App\Models\Templates\RunnerTemplate;
use App\Models\User;
use App\Services\Provisioning\EnvironmentServices;
use App\Services\Provisioning\Provisioner;
use App\Services\SettingsRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class WarmPoolsTest extends TestCase
{
    use RefreshDatabase;

    private GitHubAccount $account;

    private Environment $environment;

    private ProxmoxTarget $target;

    private RunnerTemplate $template;

    protected function setUp(): void
    {
        parent::setUp();

        app(SettingsRepository::class)->set('installed_at', now()->toIso8601String());
        $this->actingAs(User::factory()->create());

        $this->account = GitHubAccount::create([
            'account_type' => 'organization',
            'login' => 'otghcloud',
            'github_token' => 'ghp_example',
            'github_webhook_secret' => 'webhook-secret',
        ]);

        $this->environment = Environment::create([
            'name' => 'Production',
            'slug' => 'production',
            'proxmox_url' => 'https://pve.example.com:8006/api2/json',
            'proxmox_node' => 'pve',
            'proxmox_token_id' => 'user@pve!token',
            'proxmox_token_secret' => 'proxmox-secret',
            'github_account_id' => $this->account->id,
        ]);

        $this->template = RunnerTemplate::create([
            'environment_id' => $this->environment->id,
            'name' => 'ubuntu2404',
            'vmid' => 100,
            'os' => PoolOs::Linux,
        ]);

        $this->target = $this->makeTarget('PVE 01', 'pve-01', 801);
    }

    public function test_pool_stores_limits_per_node(): void
    {
        $this->post(route('pools.store'), $this->formPayload('ubuntu2404-warm', [
            $this->target->id => ['enabled' => '1', 'min_idle_runners' => 2, 'max_concurrent' => 4],
        ]))->assertRedirect();

        $pool = Pool::where('name', 'ubuntu2404-warm')->firstOrFail();

        $this->assertSame(2, $pool->minIdleRunnersOn($this->target));
        $this->assertSame(4, $pool->maxConcurrentOn($this->target));

        $this->put(route('pools.update', $pool), $this->formPayload('ubuntu2404-warm', [
            $this->target->id => ['enabled' => '1', 'min_idle_runners' => 3, 'max_concurrent' => 4],
        ]))->assertRedirect();

        $this->assertSame(3, $pool->fresh()->minIdleRunnersOn($this->target));
    }

    public function test_shared_pool_and_template_are_visible_in_both_environments(): void
    {
        $account = GitHubAccount::create([
            'account_type' => 'organization', 'login' => 'second',
            'github_token' => 'token', 'github_webhook_secret' => 'secret',
        ]);
        $second = Environment::create(['name' => 'Second', 'slug' => 'second', 'github_account_id' => $account->id]);
        $this->template->environments()->attach($second);
        $payload = $this->formPayload('shared-pool', [
            $this->target->id => ['enabled' => '1', 'min_idle_runners' => 1, 'max_concurrent' => 4],
        ]);
        $payload['environment_ids'] = [$this->environment->id];

        $this->post(route('pools.store'), $payload)->assertSessionHasNoErrors();
        $pool = Pool::where('name', 'shared-pool')->firstOrFail();
        $payload['environment_ids'] = [$this->environment->id, $second->id];
        $this->put(route('pools.update', $pool), $payload)->assertSessionHasNoErrors();
        $pool->refresh();
        $this->assertTrue($second->poolForLabels(['self-hosted', 'linux'])->is($pool));
        $this->assertCount(2, $pool->environments);

        foreach ([$this->environment, $second] as $environment) {
            $this->get(route('environments.show', $environment))->assertOk()->assertSee('shared-pool')->assertSee('ubuntu2404');
        }
        $this->get(route('templates.index'))->assertOk()->assertSee('Production, Second');
        $this->get(route('templates.show', $this->template))->assertOk()->assertSee('Production')->assertSee('Second');
        $this->get(route('pools.show', $pool))->assertOk()->assertSee('Production')->assertSee('Second');

        $this->getJson(route('pools.index').'?draw=1&start=0&length=10', ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertOk()->assertJsonPath('data.0.environment', 'Production, Second');
        $response = $this->getJson(route('environments.index').'?draw=1&start=0&length=10', ['X-Requested-With' => 'XMLHttpRequest'])->assertOk();
        $rows = collect($response->json('data'))->keyBy('id');
        $this->assertEquals(1, $rows[$second->id]['pools_count']);
        $this->assertEquals(1, $rows[$second->id]['runner_templates_count']);
        $dashboard = $this->get(route('dashboard'))->assertOk()->viewData('environments')->keyBy('id');
        $this->assertEquals(1, $dashboard[$second->id]->pools_count);
        $this->assertEquals(1, $dashboard[$second->id]->runner_templates_count);
        $this->assertEquals(1, $dashboard[$second->id]->proxmox_targets_count);

        $this->delete(route('environments.destroy', $this->environment))->assertSessionHas('error');
        $this->assertDatabaseHas('runner_templates', ['id' => $this->template->id]);
        $this->assertDatabaseHas('pools', ['id' => $pool->id]);
    }

    public function test_shared_warm_pool_respects_environment_filter_and_global_capacity(): void
    {
        Queue::fake();
        $account = GitHubAccount::create([
            'account_type' => 'organization', 'login' => 'second',
            'github_token' => 'token', 'github_webhook_secret' => 'secret',
        ]);
        $second = Environment::create(['name' => 'Second', 'slug' => 'second', 'github_account_id' => $account->id]);
        $pool = $this->makePool('shared-warm', [
            $this->target->id => ['min_idle_runners' => 1, 'max_concurrent' => 2],
        ]);
        $pool->environments()->attach($second);
        $this->makeRunner($pool, 901, RunnerState::Idle);

        $this->artisan('runners:warm-pools', ['--environment' => 'second'])->assertExitCode(0);
        Queue::assertPushed(ProvisionRunnerJob::class, 1);
        Queue::assertPushed(ProvisionRunnerJob::class, fn (ProvisionRunnerJob $job): bool => $job->environmentId === $second->id);

        $this->environment->update(['enabled' => false]);
        $this->artisan('runners:warm-pools', ['--environment' => 'second'])->assertExitCode(0);
        Queue::assertPushed(ProvisionRunnerJob::class, 2);
    }

    public function test_shared_warm_pool_does_not_dispatch_beyond_its_total_capacity(): void
    {
        Queue::fake();
        $account = GitHubAccount::create([
            'account_type' => 'organization', 'login' => 'second',
            'github_token' => 'token', 'github_webhook_secret' => 'secret',
        ]);
        $second = Environment::create(['name' => 'Second', 'slug' => 'second', 'github_account_id' => $account->id]);
        $pool = $this->makePool('shared-warm', [
            $this->target->id => ['min_idle_runners' => 2, 'max_concurrent' => 2],
        ]);
        $pool->environments()->attach($second);

        $this->artisan('runners:warm-pools')->assertExitCode(0);
        Queue::assertPushed(ProvisionRunnerJob::class, 2);
    }

    public function test_pool_name_cannot_collide_in_a_secondary_environment(): void
    {
        $account = GitHubAccount::create([
            'account_type' => 'organization', 'login' => 'second',
            'github_token' => 'token', 'github_webhook_secret' => 'secret',
        ]);
        $second = Environment::create(['name' => 'Second', 'slug' => 'second', 'github_account_id' => $account->id]);
        $this->makePool('duplicate', [$this->target->id => ['min_idle_runners' => 0, 'max_concurrent' => 2]]);
        $payload = $this->formPayload('duplicate', [
            $this->target->id => ['enabled' => '1', 'min_idle_runners' => 0, 'max_concurrent' => 2],
        ]);
        $payload['environment_ids'] = [$second->id, $this->environment->id];

        $this->post(route('pools.store'), $payload)->assertSessionHasErrors('name');
    }

    public function test_manual_spawn_requires_and_uses_the_selected_environment_for_a_shared_pool(): void
    {
        $account = GitHubAccount::create([
            'account_type' => 'organization', 'login' => 'second',
            'github_token' => 'token', 'github_webhook_secret' => 'secret',
        ]);
        $second = Environment::create(['name' => 'Second', 'slug' => 'second', 'github_account_id' => $account->id]);
        $pool = $this->makePool('shared-manual', [
            $this->target->id => ['min_idle_runners' => 0, 'max_concurrent' => 2],
        ]);
        $pool->environments()->attach($second);

        $this->artisan('runners:spawn', ['pool' => 'shared-manual'])->assertExitCode(1);
        $provisioner = $this->mock(Provisioner::class);
        $provisioner->shouldReceive('spawn')->once()->andReturn(new Runner(['vmid' => 901, 'runner_name' => 'gha-test']));
        $services = $this->mock(EnvironmentServices::class);
        $services->shouldReceive('provisioner')->once()
            ->with(\Mockery::on(fn (Environment $environment): bool => $environment->is($second)))
            ->andReturn($provisioner);

        $this->artisan('runners:spawn', ['pool' => 'shared-manual', '--environment' => 'second'])->assertExitCode(0);
    }

    public function test_pool_forms_use_os_slugs_to_look_up_template_label_presets(): void
    {
        $pool = $this->makePool('label-presets', [
            $this->target->id => ['min_idle_runners' => 0, 'max_concurrent' => 4],
        ]);

        foreach (PoolOs::cases() as $os) {
            $this->template->update(['os' => $os]);
            $templateOs = json_encode([$this->template->id => $os->slug()]);

            foreach ([route('pools.create'), route('pools.edit', $pool)] as $url) {
                $this->get($url)->assertOk()->assertSee("data-template-os='{$templateOs}'", false);
            }
        }
    }

    public function test_pool_totals_are_the_sum_of_its_nodes(): void
    {
        $other = $this->makeTarget('PVE 02', 'pve-02', 802);

        $pool = $this->makePool('totals', [
            $this->target->id => ['min_idle_runners' => 2, 'max_concurrent' => 6],
            $other->id => ['min_idle_runners' => 4, 'max_concurrent' => 6],
        ]);

        $this->assertSame(6, $pool->totalMinIdleRunners());
        $this->assertSame(12, $pool->totalMaxConcurrent());
    }

    public function test_min_idle_runners_cannot_exceed_max_concurrent_on_a_node(): void
    {
        $this->post(route('pools.store'), $this->formPayload('invalid-warm', [
            $this->target->id => ['enabled' => '1', 'min_idle_runners' => 4, 'max_concurrent' => 2],
        ]))->assertSessionHasErrors(["nodes.{$this->target->id}.min_idle_runners"]);
    }

    public function test_a_pool_must_have_at_least_one_node(): void
    {
        $this->post(route('pools.store'), $this->formPayload('no-nodes', [
            $this->target->id => ['min_idle_runners' => 2, 'max_concurrent' => 4],
        ]))->assertSessionHasErrors(['nodes']);
    }

    public function test_warm_pools_command_dispatches_provision_runner_jobs(): void
    {
        Queue::fake();

        $pool = $this->makePool('warm-pool', [
            $this->target->id => ['min_idle_runners' => 2, 'max_concurrent' => 4],
        ]);

        $this->artisan('runners:warm-pools')->assertExitCode(0);

        Queue::assertPushed(ProvisionRunnerJob::class, 2);
        Queue::assertPushed(ProvisionRunnerJob::class, function (ProvisionRunnerJob $job) use ($pool) {
            return $job->environmentId === $this->environment->id && $job->poolId === $pool->id;
        });
    }

    public function test_each_node_is_topped_up_to_its_own_minimum(): void
    {
        Queue::fake();

        $other = $this->makeTarget('PVE 02', 'pve-02', 802);

        $this->makePool('warm-pool-per-node', [
            $this->target->id => ['min_idle_runners' => 2, 'max_concurrent' => 6],
            $other->id => ['min_idle_runners' => 3, 'max_concurrent' => 6],
        ]);

        $this->artisan('runners:warm-pools')->assertExitCode(0);

        Queue::assertPushed(ProvisionRunnerJob::class, 5);
        Queue::assertPushed(ProvisionRunnerJob::class, fn (ProvisionRunnerJob $job): bool => $job->proxmoxTargetId === $this->target->id);
        Queue::assertPushed(ProvisionRunnerJob::class, fn (ProvisionRunnerJob $job): bool => $job->proxmoxTargetId === $other->id);
    }

    public function test_a_node_is_never_topped_up_past_its_own_max_concurrent(): void
    {
        Queue::fake();

        $this->makePool('warm-pool-node-cap', [
            $this->target->id => ['min_idle_runners' => 4, 'max_concurrent' => 1],
        ]);

        $this->artisan('runners:warm-pools')->assertExitCode(0);

        Queue::assertPushed(ProvisionRunnerJob::class, 1);
    }

    public function test_a_node_the_pool_does_not_run_on_is_never_used(): void
    {
        Queue::fake();

        $other = $this->makeTarget('PVE 02', 'pve-02', 802);

        $this->makePool('warm-pool-single-node', [
            $this->target->id => ['min_idle_runners' => 2, 'max_concurrent' => 4],
        ]);

        $this->artisan('runners:warm-pools')->assertExitCode(0);

        Queue::assertPushed(ProvisionRunnerJob::class, 2);
        Queue::assertNotPushed(ProvisionRunnerJob::class, fn (ProvisionRunnerJob $job): bool => $job->proxmoxTargetId === $other->id);
    }

    public function test_warm_pools_command_does_nothing_when_auto_spawning_is_disabled(): void
    {
        Queue::fake();

        $this->makePool('warm-pool-disabled', [
            $this->target->id => ['min_idle_runners' => 2, 'max_concurrent' => 4],
        ]);

        app(SettingsRepository::class)->set(SettingsRepository::AUTO_SPAWN_ENABLED, '0');

        $this->artisan('runners:warm-pools')->assertExitCode(0);

        Queue::assertNothingPushed();
    }

    public function test_warm_pools_command_accounts_for_existing_idle_and_spawning_runners(): void
    {
        Queue::fake();

        $pool = $this->makePool('warm-pool-existing', [
            $this->target->id => ['min_idle_runners' => 3, 'max_concurrent' => 4],
        ]);

        $this->makeRunner($pool, 901, RunnerState::Idle);

        $this->artisan('runners:warm-pools')->assertExitCode(0);

        // Needed 3, 1 existing idle -> dispatches 2 jobs
        Queue::assertPushed(ProvisionRunnerJob::class, 2);
    }

    public function test_warm_pools_command_respects_max_concurrent_capacity_limit(): void
    {
        Queue::fake();

        $pool = $this->makePool('warm-pool-constrained', [
            $this->target->id => ['min_idle_runners' => 3, 'max_concurrent' => 3],
        ]);

        $this->makeRunner($pool, 901, RunnerState::Busy);
        $this->makeRunner($pool, 902, RunnerState::Busy);

        $this->artisan('runners:warm-pools')->assertExitCode(0);

        // Max 3 on this node, 2 busy -> only 1 job despite needing 3
        Queue::assertPushed(ProvisionRunnerJob::class, 1);
    }

    public function test_running_the_command_twice_does_not_over_dispatch(): void
    {
        Queue::fake();

        $pool = $this->makePool('warm-pool-idempotent', [
            $this->target->id => ['min_idle_runners' => 2, 'max_concurrent' => 4],
        ]);

        $this->artisan('runners:warm-pools')->assertExitCode(0);

        // The first pass' jobs have not run yet; once their runners exist a second pass must be a no-op.
        $this->makeRunner($pool, 901, RunnerState::Spawning);
        $this->makeRunner($pool, 902, RunnerState::Spawning);

        $this->artisan('runners:warm-pools')->assertExitCode(0);

        Queue::assertPushed(ProvisionRunnerJob::class, 2);
    }

    public function test_warm_pools_command_skips_when_target_is_unhealthy(): void
    {
        Queue::fake();

        $this->target->update(['health_status' => 'unhealthy']);

        $this->makePool('warm-pool-unhealthy', [
            $this->target->id => ['min_idle_runners' => 2, 'max_concurrent' => 4],
        ]);

        $this->artisan('runners:warm-pools')->assertExitCode(0);

        Queue::assertNothingPushed();
    }

    private function makeTarget(string $name, string $slug, int $templateVmid): ProxmoxTarget
    {
        $target = ProxmoxTarget::create([
            'name' => $name,
            'slug' => $slug,
            'proxmox_url' => "https://{$slug}.example.com:8006/api2/json",
            'proxmox_node' => $slug,
            'proxmox_token_id' => 'root@pam!token',
            'proxmox_token_secret' => 'token-secret',
            'health_status' => 'healthy',
            'enabled' => true,
            'max_total_vms' => 12,
            'current_vm_count' => 0,
        ]);

        $target->runnerTemplates()->attach($this->template->id, [
            'template_vmid' => $templateVmid,
            'availability_status' => 'available',
        ]);

        return $target;
    }

    /**
     * @param  array<int, array<string, int>>  $nodes
     */
    private function makePool(string $name, array $nodes): Pool
    {
        $pool = Pool::create([
            'environment_id' => $this->environment->id,
            'runner_template_id' => $this->template->id,
            'name' => $name,
            'enabled' => true,
            'labels' => ['self-hosted', 'linux', 'x64'],
            'cores' => 4,
            'memory' => 8192,
            'boot_timeout_seconds' => 300,
        ]);

        $pool->proxmoxTargets()->sync($nodes);

        return $pool->fresh();
    }

    private function makeRunner(Pool $pool, int $vmid, RunnerState $state, ?ProxmoxTarget $target = null): Runner
    {
        return Runner::create([
            'environment_id' => $this->environment->id,
            'proxmox_target_id' => ($target ?? $this->target)->id,
            'pool_id' => $pool->id,
            'vmid' => $vmid,
            'runner_name' => "gha-{$pool->name}-{$vmid}-abc",
            'state' => $state,
            'state_changed_at' => now(),
        ]);
    }

    /**
     * @param  array<int, array<string, mixed>>  $nodes
     * @return array<string, mixed>
     */
    private function formPayload(string $name, array $nodes): array
    {
        return [
            'environment_id' => $this->environment->id,
            'runner_template_id' => $this->template->id,
            'name' => $name,
            'enabled' => true,
            'labels' => ['self-hosted', 'linux', 'x64', 'ubuntu-24.04'],
            'cores' => 4,
            'memory' => 8192,
            'boot_timeout_seconds' => 300,
            'nodes' => $nodes,
        ];
    }
}
