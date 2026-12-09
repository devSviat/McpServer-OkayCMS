<?php

namespace Okay\Modules\Sviat\McpServer\Mcp\Tools\Read;

use Okay\Modules\Sviat\McpServer\Helpers\McpAuditHelper;
use Okay\Modules\Sviat\McpServer\Helpers\McpCatalogReader;
use Okay\Modules\Sviat\McpServer\Helpers\McpSeoPatternsReader;
use Okay\Modules\Sviat\McpServer\Mcp\Catalog\SeoPlaceholders;
use Psr\Log\LoggerInterface;

final class SeoPatternsGetTool extends AbstractReadTool
{
    public function __construct(
        private McpSeoPatternsReader $seo,
        McpCatalogReader $reader,
        McpAuditHelper $audit,
        LoggerInterface $logger,
    ) {
        parent::__construct($reader, $audit, $logger);
    }

    public function name(): string
    {
        return 'okay_seo_patterns_get';
    }

    public function description(): string
    {
        return 'Read SEO templates in one language (main language without "lang"). '
            . 'kind=filter: all filter-page templates of category_id (0 = all categories) with feature names and the six text fields. '
            . 'kind=product: the product templates of category_id (0 = the general template of the language) as "own" and as "effective" '
            . '(what the storefront applies after inheriting from the nearest ancestor, with from_category_id; null = the general template). '
            . 'kind=alias: the list of cases (variable, name) and, with feature_id, the feature aliases and one page of its values with their aliases (limit up to 100). '
            . 'Every answer lists the placeholders valid for that kind; the storefront silently drops any other {$...}. Read before writing templates.';
    }

    public function inputSchema(): array
    {
        return self::schema([
            'kind' => ['type' => 'string', 'enum' => ['filter', 'product', 'alias']],
            'category_id' => ['type' => 'integer', 'minimum' => 0, 'description' => 'Required for filter and product; 0 = general templates.'],
            'feature_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'kind=alias only: also return this feature aliases and values.'],
            'page' => ['type' => 'integer', 'minimum' => 1, 'description' => 'kind=alias with feature_id: page of values.'],
            'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => McpSeoPatternsReader::MAX_VALUES_LIMIT, 'description' => 'kind=alias with feature_id: values per page, default 20.'],
            'lang' => self::langProperty(),
        ], ['kind']);
    }

    public function requiredPermissions(): array
    {
        return ['products'];
    }

    protected function argumentPermissions(array $args): array
    {
        return match ($args['kind'] ?? null) {
            'filter' => ['seo_filter_patterns'],
            'product' => ['seo_patterns'],
            'alias' => ['features_aliases'],
            default => [],
        };
    }

    protected function read(array $args): array
    {
        $kind = $args['kind'] ?? null;
        if (!in_array($kind, ['filter', 'product', 'alias'], true)) {
            throw new \InvalidArgumentException('"kind" must be filter, product or alias');
        }
        $langId = $this->languageId($args);

        if ($kind === 'alias') {
            $featureId = self::optionalInt($args, 'feature_id', 1);
            $page = self::optionalInt($args, 'page', 1, 100000) ?? 1;
            $limit = self::optionalInt($args, 'limit', 1, McpSeoPatternsReader::MAX_VALUES_LIMIT) ?? self::DEFAULT_LIMIT;
            $answer = $this->seo->aliases($featureId, $langId, $page, $limit);

            return ['kind' => $kind] + $answer + ['placeholders' => SeoPlaceholders::forKind($kind, $this->seo->aliasVariables(), [])];
        }

        $categoryId = self::optionalInt($args, 'category_id', 0)
            ?? throw new \InvalidArgumentException('"category_id" is required for kind ' . $kind . ' (0 = general templates)');

        if ($kind === 'filter') {
            return [
                'kind' => $kind,
                'category_id' => $categoryId,
                'patterns' => $this->seo->filterPatterns($categoryId, $langId),
                'placeholders' => SeoPlaceholders::forKind($kind, $this->seo->aliasVariables(), []),
            ];
        }

        return [
            'kind' => $kind,
            'category_id' => $categoryId,
        ] + $this->seo->productPatterns($categoryId, $langId) + [
            'placeholders' => SeoPlaceholders::forKind($kind, [], $this->seo->featureAutoIds()),
        ];
    }
}
