<?php

namespace Modules\Sviat\McpServer;

use Okay\Modules\Sviat\McpServer\Backend\Controllers\McpAuditAdmin;
use Okay\Modules\Sviat\McpServer\Backend\Controllers\McpTokensAdmin;
use Okay\Modules\Sviat\McpServer\Mcp\Auth\Scope;
use PHPUnit\Framework\TestCase;

/**
 * Шаблони збирають частину ключів динамічно (scope, строк, інструмент, результат), тож
 * пропущений ключ видно лише на сторінці. Тест ловить це раніше.
 */
class AdminLangTest extends TestCase
{
    private const string MODULE = __DIR__ . '/../../../../Okay/Modules/Sviat/McpServer/';
    private const array LANGS = ['ua', 'en', 'ru'];

    /** @return array<string, string> */
    private static function load(string $lang): array
    {
        $lang_file = self::MODULE . 'Backend/lang/' . $lang . '.php';
        $lang = [];
        require $lang_file;

        return $lang;
    }

    public function testAllLanguagesHaveTheSameKeys(): void
    {
        $reference = array_keys(self::load('ua'));
        sort($reference);
        foreach (['en', 'ru'] as $code) {
            $keys = array_keys(self::load($code));
            sort($keys);
            $this->assertSame($reference, $keys, $code . '.php розходиться з ua.php');
        }
    }

    public function testNoEmptyValues(): void
    {
        foreach (self::LANGS as $code) {
            foreach (self::load($code) as $key => $value) {
                $this->assertNotSame('', trim($value), $code . ': ' . $key);
            }
        }
    }

    public function testEveryStaticKeyInTemplatesExists(): void
    {
        $keys = self::load('ua');
        foreach (glob(self::MODULE . 'Backend/design/html/*.tpl') ?: [] as $file) {
            preg_match_all('/\$btr->(sviat_mcp__\w+)/', (string) file_get_contents($file), $found);
            foreach (array_unique($found[1]) as $key) {
                $this->assertArrayHasKey($key, $keys, basename($file));
            }
        }
    }

    public function testBlogScopesHaveTextsAndPublishWarning(): void
    {
        foreach (self::LANGS as $code) {
            $keys = self::load($code);
            foreach (['read', 'write', 'publish'] as $level) {
                $this->assertArrayHasKey('sviat_mcp__scope_blog_' . $level, $keys, $code);
                $this->assertArrayHasKey('sviat_mcp__scope_blog_' . $level . '_hint', $keys, $code);
            }
            $this->assertArrayHasKey('sviat_mcp__scope_blog_publish_warning', $keys, $code);
        }
    }

    public function testEveryDynamicKeyExists(): void
    {
        $expected = [];
        foreach (Scope::ALL as $scope) {
            $suffix = str_replace(':', '_', $scope);
            $expected[] = 'sviat_mcp__scope_' . $suffix;
            $expected[] = 'sviat_mcp__scope_' . $suffix . '_hint';
        }
        foreach ([...array_keys(McpTokensAdmin::EXPIRY_DAYS), McpTokensAdmin::EXPIRY_NEVER] as $option) {
            $expected[] = 'sviat_mcp__expiry_' . $option;
        }
        foreach (McpAuditAdmin::STATUSES as $status) {
            $expected[] = 'sviat_mcp__result_' . $status;
        }
        foreach (McpAuditAdmin::ENTITY_TYPES as $type) {
            $expected[] = 'sviat_mcp__entity_' . $type;
        }
        foreach (glob(self::MODULE . 'Mcp/Tools/*/*Tool.php') ?: [] as $file) {
            if (preg_match("/function name\(\): string\s*\{\s*return '(okay_\w+)'/", (string) file_get_contents($file), $match) === 1) {
                $expected[] = 'sviat_mcp__tool_' . $match[1];
            }
        }
        $this->assertGreaterThan(10, count($expected));

        foreach (self::LANGS as $code) {
            $keys = self::load($code);
            foreach ($expected as $key) {
                $this->assertArrayHasKey($key, $keys, $code . '.php');
            }
        }
    }
}
