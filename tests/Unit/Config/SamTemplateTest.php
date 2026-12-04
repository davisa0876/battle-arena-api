<?php

namespace Tests\Unit\Config;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Tag\TaggedValue;
use Symfony\Component\Yaml\Yaml;

/**
 * Guards the security-relevant properties of the deployment definition (template.yaml).
 * Pure unit test (no Laravel boot) so it runs on checkout-only / host PHP runners.
 */
class SamTemplateTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $template;

    protected function setUp(): void
    {
        parent::setUp();
        $this->template = Yaml::parseFile($this->repoPath('template.yaml'), Yaml::PARSE_CUSTOM_TAGS);
    }

    public function test_it_defines_exactly_the_http_console_and_migration_functions(): void
    {
        $this->assertSame(['ApiFunction', 'ConsoleFunction', 'MigrateFunction'], array_keys($this->functions()));
        $this->assertSame('fpm', $this->env('ApiFunction')['BREF_RUNTIME']);
        $this->assertSame('console', $this->env('ConsoleFunction')['BREF_RUNTIME']);
        $this->assertSame('console', $this->env('MigrateFunction')['BREF_RUNTIME']);
        $this->assertLessThan(30, $this->functions()['ApiFunction']['Properties']['Timeout']);
    }

    public function test_migrator_credentials_reach_the_migration_function_only(): void
    {
        foreach (['ApiFunction', 'ConsoleFunction', 'ApiRole', 'ConsoleRole'] as $resource) {
            $this->assertStringNotContainsString('DatabaseMigrator', $this->flatten($this->template['Resources'][$resource]), $resource);
        }

        $migrate = $this->flatten($this->template['Resources']['MigrateFunction'])
            .$this->flatten($this->template['Resources']['MigrateRole']);
        $this->assertStringContainsString('DatabaseMigratorUrlParameterName', $migrate);

        foreach (['DatabaseAppUrl', 'RedisApiUrl', 'AppKeyParameterName', 'ResendApiKey', 's3:', 'lambda:InvokeFunction'] as $other) {
            $this->assertStringNotContainsString($other, $migrate);
        }
    }

    public function test_administration_is_closed_by_default_and_its_secret_is_a_runtime_reference(): void
    {
        $this->assertSame('false', $this->template['Parameters']['AdminEnabled']['Default']);
        $this->assertSame('', $this->template['Parameters']['AdminOriginSecretParameterName']['Default']);
        $this->assertStringContainsString('bref-ssm:${AdminOriginSecretParameterName}', $this->flatten($this->env('ApiFunction')['ADMIN_ORIGIN_SECRET']));
        $this->assertArrayNotHasKey('ADMIN_ENABLED', $this->env('ConsoleFunction'));
    }

    public function test_secrets_are_runtime_references_only(): void
    {
        foreach (array_keys($this->functions()) as $name) {
            foreach (['APP_KEY', 'DB_URL', 'REDIS_URL', 'RESEND_API_KEY'] as $key) {
                if (isset($this->env($name)[$key])) {
                    $this->assertStringContainsString('bref-ssm:${', $this->flatten($this->env($name)[$key]), "$name $key");
                }
            }
        }

        foreach ($this->template['Parameters'] as $name => $parameter) {
            if (str_ends_with($name, 'ParameterName') && $name !== 'AdminOriginSecretParameterName') {
                $this->assertArrayNotHasKey('Default', $parameter, $name);
            }
        }
    }

    public function test_production_defaults_are_closed_and_nothing_is_scheduled(): void
    {
        $env = $this->template['Globals']['Function']['Environment']['Variables'];
        $this->assertSame('production', $env['APP_ENV']);
        $this->assertSame('false', $env['APP_DEBUG']);
        $this->assertSame('false', $env['GAME_FEATURE_PVP']);
        $this->assertSame('false', $env['PVP_TURN_TIMEOUT_ENABLED']);
        $this->assertSame('true', $env['API_DOCS_ENABLED']);
        $this->assertSame('false', $env['L5_SWAGGER_GENERATE_ALWAYS']);
        $this->assertSame('predis', $env['REDIS_CLIENT']);
        $this->assertSame('0', $env['REDIS_DB']);
        $this->assertSame('0', $env['REDIS_CACHE_DB']);
        $this->assertSame('battle-arena:laravel:', $env['REDIS_PREFIX']);
        $this->assertSame('cache:', $env['CACHE_PREFIX']);
        $this->assertSame('redis', $env['CACHE_STORE']);
        $this->assertSame('redis', $env['SESSION_DRIVER']);
        $this->assertSame('sync', $env['QUEUE_CONNECTION']);
        $this->assertSame('lambda', $env['PVP_REALTIME_DRIVER']);
        $this->assertSame('profiles', $env['PROFILES_DISK']);
        $this->assertSame('resend', $env['MAIL_MAILER']);
        $this->assertSame('require', $env['DB_SSLMODE']);

        $api = $this->env('ApiFunction');
        $this->assertSame('true', $api['DB_OMIT_SEARCH_PATH']);
        $this->assertSame('!Ref PublicWebSocketUrl', $this->flatten($api['PUBLIC_WS_URL']));
        $this->assertSame('!Ref RealtimeFunctionName', $this->flatten($api['PVP_REALTIME_LAMBDA_FUNCTION']));
        $this->assertSame('!Ref AssetsBucketName', $this->flatten($api['AWS_BUCKET']));
        $this->assertSame('!Ref OpenApiServerUrl', $this->flatten($api['OPENAPI_SERVER_URL']));
        $this->assertSame('!Ref OpenApiServerUrl', $this->flatten($api['L5_SWAGGER_CONST_HOST']));
        $this->assertArrayHasKey('OpenApiServerUrl', $this->template['Parameters']);
        $this->assertArrayNotHasKey('AWS_ACCESS_KEY_ID', $api);
        $this->assertArrayNotHasKey('AWS_SECRET_ACCESS_KEY', $api);
        $this->assertArrayNotHasKey('AWS_ENDPOINT', $api);

        $migrate = $this->env('MigrateFunction');
        $this->assertSame('migrate', $migrate['BATTLE_ARENA_RUNTIME']);
        $this->assertSame('array', $migrate['CACHE_STORE']);
        $this->assertSame('array', $migrate['SESSION_DRIVER']);
        $this->assertArrayNotHasKey('REDIS_URL', $migrate);
        $this->assertArrayNotHasKey('RESEND_API_KEY', $migrate);

        $events = [];
        foreach ($this->functions() as $function) {
            foreach ($function['Properties']['Events'] ?? [] as $event) {
                $events[] = $event['Type'];
            }
        }
        $this->assertSame(['HttpApi'], $events);
        $this->assertStringNotContainsString('AWS::Events', $this->flatten($this->template['Resources']));
        $this->assertStringNotContainsString('AWS::Scheduler', $this->flatten($this->template['Resources']));
    }

    public function test_every_function_logs_to_a_seven_day_group_with_its_own_role(): void
    {
        foreach (['Api', 'Console', 'Migrate'] as $prefix) {
            $this->assertSame(7, $this->template['Resources'][$prefix.'LogGroup']['Properties']['RetentionInDays']);
            $properties = $this->functions()[$prefix.'Function']['Properties'];
            $this->assertStringContainsString($prefix.'LogGroup', $this->flatten($properties['LoggingConfig']));
            $this->assertStringContainsString($prefix.'Role', $this->flatten($properties['Role']));
        }
    }

    public function test_no_role_uses_a_wildcard_action_or_resource(): void
    {
        foreach (['ApiRole', 'ConsoleRole', 'MigrateRole'] as $role) {
            $properties = $this->template['Resources'][$role]['Properties'];
            $this->assertArrayNotHasKey('ManagedPolicyArns', $properties);

            foreach ($properties['Policies'][0]['PolicyDocument']['Statement'] as $statement) {
                foreach ((array) $statement['Action'] as $action) {
                    $this->assertStringNotContainsString('*', $action);
                }
                $this->assertNotSame('*', $statement['Resource']);
            }
        }
    }

    public function test_the_php_layer_matches_the_locked_bref_version(): void
    {
        $versions = json_decode((string) file_get_contents($this->repoPath('vendor/bref/bref/layers.json')), true);

        $this->assertSame(
            'arn:aws:lambda:us-east-1:873528684822:layer:php-84:'.$versions['php-84']['us-east-1'],
            $this->template['Parameters']['BrefPhpLayerArn']['Default'],
        );
    }

    public function test_it_packages_the_prebuilt_zip_directory_and_cookie_session_env(): void
    {
        $this->assertSame('.aws-build/app', $this->template['Globals']['Function']['CodeUri']);
        $api = $this->env('ApiFunction');
        $this->assertArrayHasKey('SANCTUM_STATEFUL_DOMAINS', $api);
        $this->assertSame('true', $api['SESSION_SECURE_COOKIE']);
        $this->assertSame('lax', $api['SESSION_SAME_SITE']);
        $this->assertArrayHasKey('SanctumStatefulDomains', $this->template['Parameters']);
    }

    public function test_effective_env_satisfies_production_runtime_guard_for_each_lambda(): void
    {
        $api = $this->effectiveEnv('ApiFunction');
        $console = $this->effectiveEnv('ConsoleFunction');
        $migrate = $this->effectiveEnv('MigrateFunction');

        foreach (['ApiFunction' => $api, 'ConsoleFunction' => $console] as $name => $env) {
            $this->assertApplicationRuntimeGuardEnv($env, $name);
        }

        // Console must receive the same realtime/public-ws refs as Api (catalog init boots full app).
        $this->assertSame('!Ref PublicWebSocketUrl', $this->flatten($console['PUBLIC_WS_URL']));
        $this->assertSame('!Ref RealtimeFunctionName', $this->flatten($console['PVP_REALTIME_LAMBDA_FUNCTION']));
        $this->assertSame(
            $this->flatten($api['PUBLIC_WS_URL']),
            $this->flatten($console['PUBLIC_WS_URL']),
        );
        $this->assertSame(
            $this->flatten($api['PVP_REALTIME_LAMBDA_FUNCTION']),
            $this->flatten($console['PVP_REALTIME_LAMBDA_FUNCTION']),
        );

        // Dedicated migrate runtime stays lean and must not inherit app-only secrets.
        $this->assertSame('migrate', $migrate['BATTLE_ARENA_RUNTIME']);
        $this->assertSame('array', $migrate['CACHE_STORE']);
        $this->assertSame('array', $migrate['SESSION_DRIVER']);
        $this->assertSame('log', $migrate['MAIL_MAILER']);
        $this->assertSame('profiles_local', $migrate['PROFILES_DISK']);
        $this->assertSame('false', $migrate['DB_OMIT_SEARCH_PATH']);
        $this->assertArrayNotHasKey('PUBLIC_WS_URL', $migrate);
        $this->assertArrayNotHasKey('PVP_REALTIME_LAMBDA_FUNCTION', $migrate);
        $this->assertArrayNotHasKey('REDIS_URL', $migrate);
        $this->assertArrayNotHasKey('RESEND_API_KEY', $migrate);
        $this->assertArrayNotHasKey('APP_KEY', $migrate);
        $this->assertStringContainsString('bref-ssm:${', $this->flatten($migrate['DB_URL']));
        $this->assertStringContainsString('DatabaseMigratorUrlParameterName', $this->flatten($migrate['DB_URL']));
    }

    public function test_console_catalog_runtime_keeps_app_db_redis_and_guard_inputs(): void
    {
        $console = $this->effectiveEnv('ConsoleFunction');

        $this->assertSame('true', $console['DB_OMIT_SEARCH_PATH']);
        $this->assertStringContainsString('DatabaseAppUrlParameterName', $this->flatten($console['DB_URL']));
        $this->assertStringContainsString('RedisApiUrlParameterName', $this->flatten($console['REDIS_URL']));
        $this->assertStringContainsString('AppKeyParameterName', $this->flatten($console['APP_KEY']));
        $this->assertStringContainsString('ResendApiKeyParameterName', $this->flatten($console['RESEND_API_KEY']));

        // Catalog init does not upload avatars or invoke realtime; no S3/lambda invoke IAM needed.
        $consoleRole = $this->flatten($this->template['Resources']['ConsoleRole']);
        $this->assertStringNotContainsString('s3:', $consoleRole);
        $this->assertStringNotContainsString('lambda:InvokeFunction', $consoleRole);
    }

    /**
     * @param  array<string, mixed>  $env
     */
    private function assertApplicationRuntimeGuardEnv(array $env, string $label): void
    {
        $this->assertSame('production', $env['APP_ENV'], $label);
        $this->assertSame('false', $env['APP_DEBUG'], $label);
        $this->assertSame('pgsql', $env['DB_CONNECTION'], $label);
        $this->assertSame('require', $env['DB_SSLMODE'], $label);
        $this->assertSame('true', $env['DB_OMIT_SEARCH_PATH'], $label);
        $this->assertSame('predis', $env['REDIS_CLIENT'], $label);
        $this->assertSame('0', $env['REDIS_DB'], $label);
        $this->assertSame('0', $env['REDIS_CACHE_DB'], $label);
        $this->assertSame('battle-arena:laravel:', $env['REDIS_PREFIX'], $label);
        $this->assertSame('cache:', $env['CACHE_PREFIX'], $label);
        $this->assertSame('redis', $env['CACHE_STORE'], $label);
        $this->assertSame('redis', $env['SESSION_DRIVER'], $label);
        $this->assertSame('sync', $env['QUEUE_CONNECTION'], $label);
        $this->assertSame('lambda', $env['PVP_REALTIME_DRIVER'], $label);
        $this->assertSame('profiles', $env['PROFILES_DISK'], $label);
        $this->assertSame('resend', $env['MAIL_MAILER'], $label);
        $this->assertSame('!Ref PublicWebSocketUrl', $this->flatten($env['PUBLIC_WS_URL']), $label);
        $this->assertSame('!Ref RealtimeFunctionName', $this->flatten($env['PVP_REALTIME_LAMBDA_FUNCTION']), $label);
        $this->assertArrayNotHasKey('AWS_ACCESS_KEY_ID', $env, $label);
        $this->assertArrayNotHasKey('AWS_SECRET_ACCESS_KEY', $env, $label);
        $this->assertArrayNotHasKey('AWS_ENDPOINT', $env, $label);
        $this->assertArrayNotHasKey('BATTLE_ARENA_RUNTIME', $env, $label);

        foreach (['APP_KEY', 'DB_URL', 'REDIS_URL', 'RESEND_API_KEY'] as $secret) {
            $this->assertArrayHasKey($secret, $env, "{$label} {$secret}");
            $this->assertStringContainsString('bref-ssm:${', $this->flatten($env[$secret]), "{$label} {$secret}");
        }
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function functions(): array
    {
        return array_filter(
            $this->template['Resources'],
            fn (array $resource): bool => $resource['Type'] === 'AWS::Serverless::Function',
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function env(string $function): array
    {
        return $this->functions()[$function]['Properties']['Environment']['Variables'];
    }

    /**
     * SAM merges Globals.Function.Environment.Variables under each function (function wins).
     *
     * @return array<string, mixed>
     */
    private function effectiveEnv(string $function): array
    {
        /** @var array<string, mixed> $globals */
        $globals = $this->template['Globals']['Function']['Environment']['Variables'];

        return array_merge($globals, $this->env($function));
    }

    private function flatten(mixed $value): string
    {
        if ($value instanceof TaggedValue) {
            return '!'.$value->getTag().' '.$this->flatten($value->getValue());
        }

        if (is_array($value)) {
            return implode(' ', array_map(fn (mixed $item): string => $this->flatten($item), $value));
        }

        return (string) $value;
    }

    private function repoPath(string $relative): string
    {
        return dirname(__DIR__, 3).DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relative);
    }
}
