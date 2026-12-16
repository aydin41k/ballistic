<?php

declare(strict_types=1);

namespace Tests\Unit;

use Illuminate\Filesystem\Filesystem;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

final class BackendDeploymentWorkflowTest extends TestCase
{
    private string $temporaryDirectory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->temporaryDirectory = sys_get_temp_dir().'/ballistic-workflow-'.bin2hex(random_bytes(8));
        mkdir($this->temporaryDirectory, 0700, true);
    }

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->temporaryDirectory);

        parent::tearDown();
    }

    public function test_deployment_is_manual_and_preflight_only_by_default(): void
    {
        $workflow = $this->workflow();

        $this->assertSame(['workflow_dispatch'], array_keys($workflow['on']));
        $this->assertFalse($workflow['on']['workflow_dispatch']['inputs']['deploy']['default']);
        $this->assertSame('boolean', $workflow['on']['workflow_dispatch']['inputs']['deploy']['type']);
        $this->assertSame(['contents' => 'read'], $workflow['permissions']);
        $this->assertFalse($workflow['concurrency']['cancel-in-progress']);
        $this->assertSame(['preflight', 'build', 'deploy'], array_keys($workflow['jobs']));
        $this->assertStringContainsString("needs.preflight.result == 'success' && inputs.deploy", $workflow['jobs']['build']['if']);
        $this->assertStringContainsString("needs.build.result == 'success' && inputs.deploy", $workflow['jobs']['deploy']['if']);
        $this->assertSame(['preflight', 'build'], $workflow['jobs']['deploy']['needs']);
        foreach ($workflow['jobs'] as $name => $job) {
            $this->assertLessThanOrEqual(20, $job['timeout-minutes']);
            $this->assertArrayNotHasKey('environment', $job);
            $this->assertSame($name === 'build' ? null : 'write', $job['permissions']['id-token'] ?? null);
            foreach ($job['steps'] as $step) {
                if (($step['uses'] ?? '') === 'actions/checkout@v4') {
                    $this->assertSame('${{ github.sha }}', $step['with']['ref']);
                }
                if (($step['uses'] ?? '') === 'azure/login@v2') {
                    $this->assertSame([
                        'client-id' => '${{ secrets.AZUREAPPSERVICE_CLIENTID_DD75B817A0A64D69A81226352FBAA5C6 }}',
                        'tenant-id' => '${{ secrets.AZUREAPPSERVICE_TENANTID_19E926FB270A4504A4C11FAC738FDC94 }}',
                        'subscription-id' => '${{ secrets.AZUREAPPSERVICE_SUBSCRIPTIONID_4E33C29952DD42CB96A3C949003B9C76 }}',
                    ], $step['with']);
                }
            }
        }
        $preflight = $workflow['jobs']['preflight']['steps'];
        $this->assertSame('Require master', $preflight[0]['name']);
        $deploy = $workflow['jobs']['deploy']['steps'];
        $this->assertSame('Require master', $deploy[0]['name']);
        $this->assertSame($this->step('preflight', 'Verify production target and incremental deployment mode')['run'], $this->step('deploy', 'Verify production target and incremental deployment mode')['run']);
        $action = $deploy[array_key_last($deploy)];
        $this->assertSame('azure/webapps-deploy@v3', $action['uses']);
        $this->assertSame('ballisticserver', $action['with']['app-name']);
        $this->assertSame('Production', $action['with']['slot-name']);
        $this->assertSame('false', $action['with']['clean']);
        $this->assertSame('package/backend-${{ github.sha }}.zip', $action['with']['package']);
        $this->assertSame('backend-${{ github.sha }}', $this->step('build', 'actions/upload-artifact@v4')['with']['name']);
    }

    public function test_master_and_exact_source_guards_fail_closed(): void
    {
        $guard = $this->step('preflight', 'Require master')['run'];
        $this->assertFalse($this->runScript($guard, ['GITHUB_REF' => 'refs/heads/feature'])->isSuccessful());
        $this->assertFalse($this->runScript($guard, ['GITHUB_SHA' => 'master'])->isSuccessful());
        $this->assertTrue($this->runScript($guard)->isSuccessful());
        $source = $this->step('preflight', 'Verify exact source')['run'];
        $this->assertFalse($this->runScript('git() { echo wrong; }'.PHP_EOL.$source)->isSuccessful());
        $this->assertTrue($this->runScript('git() { echo "$GITHUB_SHA"; }'.PHP_EOL.$source)->isSuccessful());
    }

    public function test_preflight_accepts_only_the_verified_running_production_target(): void
    {
        $this->writeAzureFixtures();
        $process = $this->preflight();

        $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
        $this->assertSame('resource_group=ballistic-production'.PHP_EOL, file_get_contents($this->temporaryDirectory.'/output'));
        $this->assertStringContainsString(str_repeat('a', 40), file_get_contents($this->temporaryDirectory.'/summary'));
        $this->assertSame('', $process->getOutput());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unsafeTargets(): array
    {
        return array_combine($cases = [
            'missing', 'ambiguous', 'stopped', 'wrong-hostname', 'wrong-subscription', 'wrong-runtime',
            'wrong-startup', 'malformed-resources', 'malformed-site', 'malformed-config', 'malformed-settings',
            'remote-build', 'oryx-build', 'run-from-package', 'run-from-zip', 'custom-command', 'custom-generator', 'inspection-failed',
            'post-deployment-actions', 'lowercase-command', 'mixed-case-remote-build', 'duplicate-normalised-settings',
            'missing-site-id', 'wrong-site-subscription', 'wrong-site-resource', 'site-slot-id',
            'missing-config-id', 'wrong-config-subscription', 'wrong-config-resource', 'config-slot-id',
        ], array_map(fn (string $case): array => [$case], $cases));
    }

    #[DataProvider('unsafeTargets')]
    public function test_preflight_rejects_unsafe_or_unverifiable_targets(string $case): void
    {
        $this->writeAzureFixtures($case);
        $process = $this->preflight($case === 'inspection-failed');

        $this->assertFalse($process->isSuccessful(), $case);
        $this->assertFileDoesNotExist($this->temporaryDirectory.'/output');
        $this->assertStringNotContainsString('private-fixture-value', $process->getOutput().$process->getErrorOutput());
    }

    public function test_archive_contains_runtime_files_but_no_environment_database_or_storage_payloads(): void
    {
        $source = $this->temporaryDirectory.'/repository/apps/backend';
        $filesystem = new Filesystem;
        foreach (['app', 'bootstrap/cache', 'config', 'database/migrations', 'public/build', 'resources', 'routes', 'vendor', 'storage/logs', 'node_modules', 'tests'] as $directory) {
            $filesystem->makeDirectory($source.'/'.$directory, 0755, true);
        }
        foreach (['app/Example.php', 'bootstrap/app.php', 'database/migrations/example.php', 'public/build/manifest.json', 'public/.htaccess', 'vendor/autoload.php', 'artisan', 'startup.sh', 'nginx-default', 'user.ini', 'composer.json', 'composer.lock'] as $file) {
            file_put_contents($source.'/'.$file, 'runtime');
        }
        foreach (['.env', '.env.production', 'auth.json', 'database/database.sqlite', 'database/database.sqlite-wal', 'storage/logs/laravel.log', 'bootstrap/cache/config.php', 'bootstrap/cache/packages.php', 'public/hot', 'public/.env', 'app/credentials-secret.json', 'app/private.pem', 'node_modules/private.js', 'tests/PrivateTest.php'] as $file) {
            file_put_contents($source.'/'.$file, 'private-fixture-value');
        }
        $process = $this->runScript($this->step('build', 'Stage and verify backend-only ZIP')['run'], ['GITHUB_WORKSPACE' => $this->temporaryDirectory.'/repository']);
        $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
        $archive = $this->temporaryDirectory.'/backend-'.str_repeat('a', 40).'.zip';
        $manifest = new Process(['unzip', '-Z1', $archive]);
        $manifest->mustRun();
        $this->assertStringContainsString('database/migrations/example.php', $manifest->getOutput());
        $this->assertStringContainsString('public/.htaccess', $manifest->getOutput());
        $this->assertStringContainsString('storage/framework/sessions/', $manifest->getOutput());
        $this->assertDoesNotMatchRegularExpression('/\.env|auth\.json|\.sqlite|laravel\.log|bootstrap\/cache\/.*\.php|public\/hot|node_modules|tests\/|credentials|private\.pem/', $manifest->getOutput());
        $contents = new Process(['unzip', '-p', $archive]);
        $contents->mustRun();
        $this->assertStringNotContainsString('private-fixture-value', $contents->getOutput());
        $permissions = new Process(['zipinfo', '-l', $archive]);
        $permissions->mustRun();
        $this->assertMatchesRegularExpression('/-rwx[^\n]*startup\.sh/', $permissions->getOutput());
    }

    public function test_python_environment_cannot_disable_target_validation(): void
    {
        $this->writeAzureFixtures('stopped');

        $this->assertFalse($this->preflight(false, ['PYTHONOPTIMIZE' => '2'])->isSuccessful());
    }

    public function test_preflight_accepts_case_variants_only_when_their_values_are_safe(): void
    {
        $this->writeAzureFixtures('safe-case-variants');

        $this->assertTrue($this->preflight()->isSuccessful());
    }

    /**
     * @return array<string, mixed>
     */
    private function workflow(): array
    {
        $path = dirname(base_path(), 2).'/.github/workflows/backend-deploy.yml';
        $this->assertFileExists($path);

        return Yaml::parseFile($path);
    }

    /**
     * @return array<string, mixed>
     */
    private function step(string $job, string $name): array
    {
        return collect($this->workflow()['jobs'][$job]['steps'])->first(fn (array $step): bool => ($step['name'] ?? $step['uses'] ?? '') === $name);
    }

    /**
     * @param  array<string, string>  $environment
     */
    private function runScript(string $script, array $environment = []): Process
    {
        $process = new Process(['bash', '-c', $script], $this->temporaryDirectory, array_merge([
            'GITHUB_REF' => 'refs/heads/master',
            'GITHUB_SHA' => str_repeat('a', 40),
            'GITHUB_OUTPUT' => $this->temporaryDirectory.'/output',
            'GITHUB_STEP_SUMMARY' => $this->temporaryDirectory.'/summary',
            'RUNNER_TEMP' => $this->temporaryDirectory,
            'AZ_FIXTURE_DIR' => $this->temporaryDirectory,
        ], $environment));
        $process->setTimeout(30);
        $process->run();

        return $process;
    }

    /**
     * @param  array<string, string>  $environment
     */
    private function preflight(bool $failInspection = false, array $environment = []): Process
    {
        $stub = <<<'BASH'
            az() {
              case "$1 $2 $3" in
                'account show --query') printf '11111111-1111-1111-1111-111111111111\n' ;;
                'resource list --resource-type') cat "$AZ_FIXTURE_DIR/resources.json" ;;
                'webapp show --ids') cat "$AZ_FIXTURE_DIR/site.json" ;;
                'webapp config show') cat "$AZ_FIXTURE_DIR/config.json" ;;
                'webapp config appsettings')
                  shift 3
                  query=''
                  while [[ $# -gt 0 ]]; do
                    if [[ "$1" == '--query' ]]; then query="$2"; shift 2; else shift; fi
                  done
                  AZ_SETTINGS_FIXTURE=$(cat "$AZ_FIXTURE_DIR/settings.json") AZ_SETTINGS_QUERY="$query" python3 -I - <<'PY'
            import json, os
            settings = json.loads(os.environ['AZ_SETTINGS_FIXTURE'])
            query = os.environ['AZ_SETTINGS_QUERY']
            if query == '[].name':
                print(json.dumps([setting['name'] for setting in settings]))
            else:
                assert query.startswith('[?contains(`') and query.endswith('`, name)]')
                selected = json.loads(query[len('[?contains(`'):-len('`, name)]')])
                print(json.dumps([setting for setting in settings if setting['name'] in selected]))
            PY
                  ;;
                *) return 97 ;;
              esac
            }
            BASH;
        if ($failInspection) {
            $stub = 'az() { return 1; }';
        }

        return $this->runScript($stub.PHP_EOL.$this->step('preflight', 'Verify production target and incremental deployment mode')['run'], $environment);
    }

    private function writeAzureFixtures(string $case = 'valid'): void
    {
        $resources = [[
            'id' => '/subscriptions/11111111-1111-1111-1111-111111111111/resourceGroups/ballistic-production/providers/Microsoft.Web/sites/ballisticserver',
            'name' => 'ballisticserver', 'type' => 'Microsoft.Web/sites', 'resourceGroup' => 'ballistic-production',
        ]];
        $site = ['id' => $resources[0]['id'], 'name' => 'ballisticserver', 'state' => 'Running', 'reserved' => true, 'hostNames' => ['api.ballistic.im']];
        $configuration = ['id' => $resources[0]['id'].'/config/web', 'linuxFxVersion' => 'PHP|8.4', 'appCommandLine' => 'bash /home/site/wwwroot/startup.sh'];
        $settings = [];
        if ($case === 'missing') {
            $resources = [];
        } elseif ($case === 'ambiguous') {
            $resources[] = $resources[0];
        } elseif ($case === 'stopped') {
            $site['state'] = 'Stopped';
        } elseif ($case === 'wrong-hostname') {
            $site['hostNames'] = ['other.example'];
        } elseif ($case === 'wrong-subscription') {
            $resources[0]['id'] = str_replace('11111111', '22222222', $resources[0]['id']);
        } elseif ($case === 'wrong-runtime') {
            $configuration['linuxFxVersion'] = 'PHP|8.3';
        } elseif ($case === 'wrong-startup') {
            $configuration['appCommandLine'] = 'other-command';
        } elseif ($case === 'missing-site-id') {
            unset($site['id']);
        } elseif ($case === 'missing-config-id') {
            unset($configuration['id']);
        } elseif (in_array($case, ['wrong-site-subscription', 'wrong-site-resource', 'site-slot-id'], true)) {
            $site['id'] = match ($case) {
                'wrong-site-subscription' => str_replace('11111111', '22222222', $site['id']),
                'wrong-site-resource' => str_replace('ballisticserver', 'other-server', $site['id']),
                'site-slot-id' => $site['id'].'/slots/staging',
            };
        } elseif (in_array($case, ['wrong-config-subscription', 'wrong-config-resource', 'config-slot-id'], true)) {
            $configuration['id'] = match ($case) {
                'wrong-config-subscription' => str_replace('11111111', '22222222', $configuration['id']),
                'wrong-config-resource' => str_replace('ballisticserver', 'other-server', $configuration['id']),
                'config-slot-id' => str_replace('/config/web', '/slots/staging/config/web', $configuration['id']),
            };
        } elseif (in_array($case, ['post-deployment-actions', 'lowercase-command', 'mixed-case-remote-build'], true)) {
            $settings = [['name' => match ($case) {
                'post-deployment-actions' => 'SCM_POST_DEPLOYMENT_ACTIONS_PATH',
                'lowercase-command' => 'command',
                'mixed-case-remote-build' => 'Scm_Do_Build_During_Deployment',
            }, 'value' => 'private-fixture-value']];
        } elseif ($case === 'duplicate-normalised-settings') {
            $settings = [['name' => 'COMMAND', 'value' => ''], ['name' => 'command', 'value' => '']];
        } elseif ($case === 'safe-case-variants') {
            $settings = [['name' => 'command', 'value' => ''], ['name' => 'Scm_Do_Build_During_Deployment', 'value' => 'false']];
            $site['id'] = strtoupper($site['id']);
            $configuration['id'] = strtoupper($configuration['id']);
        } elseif (in_array($case, ['remote-build', 'oryx-build', 'run-from-package', 'run-from-zip', 'custom-command', 'custom-generator'], true)) {
            $settings = [['name' => match ($case) {
                'remote-build' => 'SCM_DO_BUILD_DURING_DEPLOYMENT',
                'oryx-build' => 'ENABLE_ORYX_BUILD',
                'run-from-package' => 'WEBSITE_RUN_FROM_PACKAGE',
                'run-from-zip' => 'WEBSITE_RUN_FROM_ZIP',
                'custom-command' => 'COMMAND',
                'custom-generator' => 'SCM_SCRIPT_GENERATOR_ARGS',
            }, 'value' => 'private-fixture-value']];
        }
        foreach (['resources' => $resources, 'site' => $site, 'config' => $configuration, 'settings' => $settings] as $name => $fixture) {
            file_put_contents($this->temporaryDirectory.'/'.$name.'.json', $case === 'malformed-'.$name ? 'malformed private-fixture-value' : json_encode($fixture, JSON_THROW_ON_ERROR));
        }
    }
}
