<?php

namespace Okay\Modules\Sviat\McpServer\Mcp\Catalog;

final class LandingUrls
{
    /**
     * Сегмент фільтра посадкової — `<url властивості>-<translit>`; різні translit не збігаються
     * за префіксом, бо після нього має бути кінець адреси, `/`, `_` або `?`.
     *
     * @param list<string> $urls
     * @return list<string>
     */
    public static function withValue(array $urls, string $featureUrl, string $translit): array
    {
        $pattern = '~/' . preg_quote($featureUrl . '-' . $translit, '~') . '(?=$|[/_?])~';

        return array_values(array_filter($urls, static fn(string $url): bool => preg_match($pattern, $url) === 1));
    }
}
