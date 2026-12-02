<?php

namespace Tests\Unit\Config;

use Symfony\Component\Yaml\Tag\TaggedValue;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

/**
 * Guards the security-relevant properties of the deployment definition (template.yaml).
 */
class SamTemplateTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $template;

    protected function setUp(): void
    {
        parent::setUp();
        $this->template = Yaml::parseFile(base_path('template.yaml'), Yaml::PARSE_CUSTOM_TAGS);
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
            if (str_ends_with($name, 'ParameterName')) {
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
        $versions = json_decode((string) file_get_contents(base_path('vendor/bref/bref/layers.json')), true);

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
}
