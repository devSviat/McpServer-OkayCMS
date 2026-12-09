<?php

namespace Okay\Modules\Sviat\McpServer\Mcp\Tools\Read;

use Okay\Modules\Sviat\McpServer\Helpers\McpAuditHelper;
use Okay\Modules\Sviat\McpServer\Helpers\McpCatalogReader;
use Okay\Modules\Sviat\McpServer\Mcp\AuditEntry;
use Okay\Modules\Sviat\McpServer\Mcp\Auth\Principal;
use Okay\Modules\Sviat\McpServer\Mcp\Auth\Scope;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\CallContext;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\ToolInterface;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\ToolResult;
use Psr\Log\LoggerInterface;

abstract class AbstractReadTool implements ToolInterface
{
    public const int DEFAULT_LIMIT = 20;
    public const int MAX_LIMIT = 100;
    private const int MAX_TEXT_LENGTH = 200;

    public function __construct(
        protected McpCatalogReader $reader,
        private McpAuditHelper $audit,
        private LoggerInterface $logger,
    ) {}

    /**
     * @param array<string, mixed> $args already checked against inputSchema() keys
     * @return array<string, mixed>
     */
    abstract protected function read(array $args): array;

    final public function annotations(): array
    {
        return ['readOnlyHint' => true, 'idempotentHint' => true];
    }

    public function requiredScope(): string
    {
        return Scope::CATALOG_READ;
    }

    final public function call(array $args, Principal $principal, CallContext $ctx): ToolResult
    {
        try {
            $this->rejectUnknownArguments($args);
            $missing = array_diff($this->argumentPermissions($args), $principal->managerPermissions);
            if ($missing !== []) {
                throw new \InvalidArgumentException('Permission denied: the manager lacks "' . implode('", "', $missing) . '"');
            }
            $structured = $this->read($args);
        } catch (\InvalidArgumentException $e) {
            $this->writeAudit(fn() => $this->audit->record(
                $principal,
                $ctx->ip,
                $ctx->requestId,
                new AuditEntry($this->name(), AuditEntry::STATUS_ERROR),
            ));

            return new ToolResult(true, [], $e->getMessage());
        }

        $this->writeAudit(fn() => $this->audit->countRead($principal, $this->name()));

        return new ToolResult(
            false,
            $structured,
            (string) json_encode($structured, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE),
        );
    }

    /** Збій журналу не повинен ламати читання. */
    private function writeAudit(\Closure $write): void
    {
        try {
            $write();
        } catch (\Throwable $e) {
            $this->logger->error('McpServer: audit write failed for ' . $this->name() . ': ' . $e->getMessage());
        }
    }

    /**
     * Manager permissions that depend on the arguments, checked on top of requiredPermissions().
     *
     * @param array<string, mixed> $args
     * @return list<string>
     */
    protected function argumentPermissions(array $args): array
    {
        return [];
    }

    /** @return array<string, mixed> */
    protected static function langProperty(): array
    {
        return [
            'type' => 'string',
            'description' => 'Language code from okay_shop_info (e.g. "ua"). Defaults to the shop main language.',
        ];
    }

    /** @param array<string, mixed> $properties */
    protected static function schema(array $properties, array $required = []): array
    {
        $schema = [
            'type' => 'object',
            'properties' => $properties === [] ? new \stdClass() : $properties,
            'additionalProperties' => false,
        ];
        if ($required !== []) {
            $schema['required'] = $required;
        }

        return $schema;
    }

    /** @param array<string, mixed> $args */
    protected function languageId(array $args): ?int
    {
        return $this->reader->languageId(self::optionalString($args, 'lang'));
    }

    /** @param array<string, mixed> $args */
    protected static function optionalInt(array $args, string $key, int $min, ?int $max = null): ?int
    {
        if (!array_key_exists($key, $args) || $args[$key] === null) {
            return null;
        }
        $value = $args[$key];
        if (!is_int($value) || $value < $min || ($max !== null && $value > $max)) {
            throw new \InvalidArgumentException(
                '"' . $key . '" must be an integer' . ($max === null ? ' >= ' . $min : ' between ' . $min . ' and ' . $max),
            );
        }

        return $value;
    }

    /** @param array<string, mixed> $args */
    protected static function optionalString(array $args, string $key): ?string
    {
        if (!array_key_exists($key, $args) || $args[$key] === null) {
            return null;
        }
        $value = $args[$key];
        if (!is_string($value) || trim($value) === '' || mb_strlen($value) > self::MAX_TEXT_LENGTH) {
            throw new \InvalidArgumentException('"' . $key . '" must be a non-empty string up to ' . self::MAX_TEXT_LENGTH . ' characters');
        }

        return trim($value);
    }

    /** @param array<string, mixed> $args */
    protected static function optionalBool(array $args, string $key): ?bool
    {
        if (!array_key_exists($key, $args) || $args[$key] === null) {
            return null;
        }
        if (!is_bool($args[$key])) {
            throw new \InvalidArgumentException('"' . $key . '" must be a boolean');
        }

        return $args[$key];
    }

    /** @param array<string, mixed> $args */
    private function rejectUnknownArguments(array $args): void
    {
        $properties = $this->inputSchema()['properties'];
        $known = $properties instanceof \stdClass ? [] : array_keys($properties);
        $unknown = array_diff(array_keys($args), $known);
        if ($unknown !== []) {
            throw new \InvalidArgumentException('Unknown argument(s): ' . implode(', ', array_map(strval(...), $unknown)));
        }
    }
}
