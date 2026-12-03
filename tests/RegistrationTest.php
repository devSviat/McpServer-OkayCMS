<?php

namespace Modules\Sviat\McpServer;

use Okay\Core\Modules\EntityField;
use Okay\Core\Settings;
use Okay\Modules\Sviat\McpServer\Controllers\McpController;
use Okay\Modules\Sviat\McpServer\Entities\McpAuditEntity;
use Okay\Modules\Sviat\McpServer\Entities\McpImageSourcesEntity;
use Okay\Modules\Sviat\McpServer\Entities\McpRateEntity;
use Okay\Modules\Sviat\McpServer\Entities\McpReadCountersEntity;
use Okay\Modules\Sviat\McpServer\Entities\McpTokensEntity;
use Okay\Modules\Sviat\McpServer\Init\Init;
use Okay\Modules\Sviat\McpServer\ModuleSettings;
use PHPUnit\Framework\TestCase;

class RegistrationTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $values = [];

    public function testRouteMapsMcpSlugToController(): void
    {
        $routes = require __DIR__ . '/../../../../Okay/Modules/Sviat/McpServer/Init/routes.php';

        $this->assertSame('/mcp', $routes['Sviat_McpServer_endpoint']['slug']);
        $this->assertSame(McpController::class, $routes['Sviat_McpServer_endpoint']['params']['controller']);
        $this->assertSame('handle', $routes['Sviat_McpServer_endpoint']['params']['method']);
        $this->assertTrue($routes['Sviat_McpServer_endpoint']['always_active']);
    }

    public function testEntitiesUseModuleTables(): void
    {
        $tables = [
            McpTokensEntity::class => 'sviat__mcp_tokens',
            McpAuditEntity::class => 'sviat__mcp_audit',
            McpRateEntity::class => 'sviat__mcp_rate',
            McpReadCountersEntity::class => 'sviat__mcp_read_counters',
            McpImageSourcesEntity::class => 'sviat__mcp_image_sources',
        ];
        foreach ($tables as $entity => $table) {
            $this->assertSame($table, new \ReflectionProperty($entity, 'table')->getValue(), $entity);
        }
    }

    public function testInstallCreatesModuleTables(): void
    {
        $init = new RecordingInit();
        $init->install();

        $this->assertSame(
            [McpTokensEntity::class, McpAuditEntity::class, McpReadCountersEntity::class, McpImageSourcesEntity::class, McpRateEntity::class],
            array_keys($init->tables),
        );
        $this->assertSame(['bucket', 'window_start', 'hits'], array_map(static fn(EntityField $f) => $f->getName(), $init->tables[McpRateEntity::class]));
        $this->assertSame(['id', 'image_id', 'product_id', 'url'], array_map(static fn(EntityField $f) => $f->getName(), $init->tables[McpImageSourcesEntity::class]));
    }

    /** The core inserts the module row with enabled = 1 before install(), so old tokens must die first. */
    public function testInstallRevokesLeftoverAccessBeforeTouchingAnyTable(): void
    {
        $init = new RecordingInit();
        $init->install();

        $this->assertSame(0, $init->tablesBeforeReset);
        $this->assertCount(5, $init->tables);
    }

    public function testInitRegistersPermission(): void
    {
        $init = new RecordingInit();
        $init->init();

        $this->assertSame(['McpTokensAdmin' => 'sviat__mcp', 'McpAuditAdmin' => 'sviat__mcp'], $init->controllerPermissions);
        $this->assertSame(['McpTokensAdmin', 'McpAuditAdmin'], $init->registeredControllers);
        $this->assertSame('sviat__mcp', Init::PERMISSION);
        $this->assertSame(
            ['sviat_mcp__menu_tokens' => ['McpTokensAdmin'], 'sviat_mcp__menu_audit' => ['McpAuditAdmin']],
            $init->menu['left_settings'],
        );
    }

    public function testInstallSetsTokensAsMainController(): void
    {
        $init = new RecordingInit();
        $init->install();

        $this->assertSame('McpTokensAdmin', $init->mainController);
    }

    public function testModuleDisabledByDefault(): void
    {
        $settings = new ModuleSettings($this->settingsStub());

        $this->assertFalse($settings->enabled());
        $this->assertSame([], $settings->allowedOrigins());
        $this->assertSame(120, $settings->ratePerToken());
        $this->assertSame(10, $settings->rateFailedPerIp());
        $this->assertFalse($settings->allowHttp());
    }

    public function testSettersRoundTrip(): void
    {
        $settings = new ModuleSettings($this->settingsStub());
        $settings->setEnabled(true);
        $settings->setAllowedOrigins(['https://a.example', 'https://b.example']);
        $settings->setRatePerToken(30);
        $settings->setRateFailedPerIp(5);
        $settings->setAllowHttp(true);

        $this->assertTrue($settings->enabled());
        $this->assertSame(['https://a.example', 'https://b.example'], $settings->allowedOrigins());
        $this->assertSame(30, $settings->ratePerToken());
        $this->assertSame(5, $settings->rateFailedPerIp());
        $this->assertTrue($settings->allowHttp());
    }

    private function settingsStub(): Settings
    {
        $settings = $this->createStub(Settings::class);
        $settings->method('get')->willReturnCallback(fn($name) => $this->values[$name] ?? null);
        $settings->method('set')->willReturnCallback(function ($name, $value) use ($settings) {
            $this->values[$name] = $value;

            return $settings;
        });

        return $settings;
    }

    public function testProtocolReadsServerVersionFromModuleJsonOnlyWhenAsked(): void
    {
        $dir = __DIR__ . '/../../../../Okay/Modules/Sviat/McpServer/Init/';
        $services = require $dir . 'services.php';
        $version = $services[\Okay\Modules\Sviat\McpServer\Mcp\Protocol::class]['arguments'][1];

        $this->assertInstanceOf(\Closure::class, $version);
        $this->assertSame(json_decode((string) file_get_contents($dir . 'module.json'), true)['version'], $version());
    }

    /** AGENTS.md: a helper method a module cannot extend is a dead end for other modules. */
    public function testEveryPublicHelperMethodReturnsThroughExtenderFacade(): void
    {
        $missing = [];
        foreach (glob(__DIR__ . '/../../../../Okay/Modules/Sviat/McpServer/Helpers/*.php') as $file) {
            $class = 'Okay\\Modules\\Sviat\\McpServer\\Helpers\\' . basename($file, '.php');
            $lines = file($file);
            foreach (new \ReflectionClass($class)->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
                if ($method->isConstructor() || $method->getDeclaringClass()->getName() !== $class) {
                    continue;
                }
                $body = implode('', array_slice($lines, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1));
                if (!str_contains($body, 'ExtenderFacade::execute(__METHOD__')) {
                    $missing[] = $class . '::' . $method->getName();
                }
            }
        }

        $this->assertSame([], $missing);
    }
}

final class RecordingInit extends Init
{
    /** @var array<class-string, list<EntityField>> */
    public array $tables = [];
    /** @var array<string, string> */
    public array $controllerPermissions = [];
    /** @var list<string> */
    public array $registeredControllers = [];
    /** @var array<string, array<string, list<string>>> */
    public array $menu = [];
    public ?string $mainController = null;
    public ?int $tablesBeforeReset = null;

    public function __construct()
    {
    }

    protected function revokeLeftoverAccess(): void
    {
        $this->tablesBeforeReset = count($this->tables);
    }

    protected function migrateEntityTable($entityClassName, array $fields)
    {
        $this->tables[$entityClassName] = $fields;
    }

    protected function setBackendMainController($controllerName)
    {
        $this->mainController = $controllerName;
    }

    protected function registerBackendController($controllerClass)
    {
        $this->registeredControllers[] = $controllerClass;
    }

    protected function addBackendControllerPermission($controllerClass, $permission)
    {
        $this->controllerPermissions[$controllerClass] = (string) $permission;
    }

    protected function extendBackendMenu($firstLevelName, array $menuItemsByControllers, $icon = null)
    {
        $this->menu[$firstLevelName] = $menuItemsByControllers;
    }
}
