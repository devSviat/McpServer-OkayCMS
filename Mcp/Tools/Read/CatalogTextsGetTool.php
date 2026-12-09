<?php

namespace Okay\Modules\Sviat\McpServer\Mcp\Tools\Read;

final class CatalogTextsGetTool extends AbstractReadTool
{
    public function name(): string
    {
        return 'okay_catalog_texts_get';
    }

    public function description(): string
    {
        return 'Get the texts and meta of one category or brand in one language (main language without "lang"): '
            . 'name, name_h1, annotation (HTML above the products), description (HTML below the products, first page only), '
            . 'meta_title, meta_keywords, meta_description, url (slug) and visible. Read them before okay_catalog_texts_update.';
    }

    public function inputSchema(): array
    {
        return self::schema([
            'entity' => ['type' => 'string', 'enum' => ['category', 'brand']],
            'id' => ['type' => 'integer', 'minimum' => 1],
            'lang' => self::langProperty(),
        ], ['entity', 'id']);
    }

    public function requiredPermissions(): array
    {
        return ['products'];
    }

    protected function argumentPermissions(array $args): array
    {
        return match ($args['entity'] ?? null) {
            'category' => ['categories'],
            'brand' => ['brands'],
            default => [],
        };
    }

    protected function read(array $args): array
    {
        $entity = $args['entity'] ?? null;
        if (!in_array($entity, ['category', 'brand'], true)) {
            throw new \InvalidArgumentException('"entity" must be category or brand');
        }
        $id = self::optionalInt($args, 'id', 1) ?? throw new \InvalidArgumentException('"id" is required');

        return $this->reader->catalogTexts($entity, $id, $this->languageId($args))
            ?? throw new \InvalidArgumentException(ucfirst($entity) . ' ' . $id . ' not found');
    }
}
