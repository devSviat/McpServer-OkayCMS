<?php

namespace Okay\Modules\Sviat\McpServer\Mcp\Catalog;

use Okay\Modules\Sviat\McpServer\Helpers\McpBlogReader;
use Okay\Modules\Sviat\McpServer\Mcp\Sanitizer\AngleBracketReference;
use Okay\Modules\Sviat\McpServer\Mcp\Sanitizer\HtmlSanitizer;
use Okay\Modules\Sviat\McpServer\Mcp\Sanitizer\InputTooLarge;
use Okay\Modules\Sviat\McpServer\Mcp\Sanitizer\TextField;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\Write\ItemRefused;

/**
 * Вхід okay_post_upsert після перевірки. null означає «поле не передано»: воно не змінюється.
 * `lang` — код мови, id визначає writer.
 */
final readonly class PostInput
{
    private const int NAME_MAX = 512;
    private const int META_MAX = 512;
    private const int URL_MAX = 200;
    private const int MAX_RELATED = 50;
    private const int MAX_CATEGORIES = 20;

    private const array KEYS = [
        'id', 'name', 'url', 'annotation', 'description', 'meta_title', 'meta_keywords', 'meta_description',
        'lang', 'category_ids', 'author_id', 'read_time', 'show_table_content', 'date', 'updated_date',
        'related_product_ids', 'image',
    ];

    /**
     * @param list<int>|null $categoryIds перша — головна
     * @param list<int>|null $relatedProductIds у порядку показу
     * @param array{url?: string, data_base64?: string, filename?: string}|null $image
     */
    public function __construct(
        public ?int $postId,
        public ?string $name,
        public ?string $url,
        public ?string $annotation,
        public ?string $description,
        public ?string $metaTitle,
        public ?string $metaKeywords,
        public ?string $metaDescription,
        public ?string $lang,
        public ?array $categoryIds,
        public ?int $authorId,
        public ?int $readTime,
        public ?bool $showTableContent,
        public ?string $date,
        public ?string $updatedDate,
        public ?array $relatedProductIds,
        public ?array $image,
    ) {}

    /**
     * @param array<string, mixed> $item
     * @throws ItemRefused
     */
    /** @param list<string> $allowedClasses CSS classes HtmlSanitizer keeps */
    public static function fromArray(array $item, McpBlogReader $reader, array $allowedClasses = []): self
    {
        $errors = [];
        foreach (array_keys($item) as $key) {
            if ($key === 'visible') {
                $errors[] = 'visible: not accepted; publishing is a separate tool';
            } elseif (!in_array($key, self::KEYS, true)) {
                $errors[] = $key . ': unknown field';
            }
        }

        $id = self::id($item, 'id', $errors);
        $name = self::text($item, 'name', self::NAME_MAX, $errors, true);
        $url = self::url($item, $errors);
        $annotation = self::html($item, 'annotation', $errors, $allowedClasses);
        $description = self::html($item, 'description', $errors, $allowedClasses);
        $metaTitle = self::text($item, 'meta_title', self::META_MAX, $errors);
        $metaKeywords = self::text($item, 'meta_keywords', self::META_MAX, $errors);
        $metaDescription = self::text($item, 'meta_description', self::META_MAX, $errors);
        $lang = self::lang($item, $errors);
        $categoryIds = self::idList($item, 'category_ids', self::MAX_CATEGORIES, 1, $errors);
        $authorId = self::id($item, 'author_id', $errors);
        $readTime = self::readTime($item, $errors);
        $showTableContent = self::flag($item, 'show_table_content', $errors);
        $date = self::moment($item, 'date', 'Y-m-d H:i:s', $errors);
        $updatedDate = self::moment($item, 'updated_date', 'Y-m-d', $errors);
        $relatedIds = self::idList($item, 'related_product_ids', self::MAX_RELATED, 0, $errors);
        $image = self::image($item, $errors);

        if ($errors === []) {
            self::checkExist($reader, $categoryIds, $authorId, $relatedIds, $errors);
        }
        if ($errors !== []) {
            throw new ItemRefused($errors, false, $id);
        }

        return new self(
            $id, $name, $url, $annotation, $description, $metaTitle, $metaKeywords, $metaDescription,
            $lang, $categoryIds, $authorId, $readTime, $showTableContent, $date, $updatedDate, $relatedIds, $image,
        );
    }

    /**
     * @param list<int>|null $categoryIds
     * @param list<int>|null $relatedIds
     * @param list<string> $errors
     */
    private static function checkExist(McpBlogReader $reader, ?array $categoryIds, ?int $authorId, ?array $relatedIds, array &$errors): void
    {
        if ($categoryIds !== null) {
            $known = array_column($reader->blogCategories(null), 'id');
            $missing = array_values(array_diff($categoryIds, $known));
            if ($missing !== []) {
                $errors[] = 'category_ids: unknown blog category id(s) ' . implode(', ', $missing);
            }
        }
        if ($authorId !== null && !in_array($authorId, array_column($reader->authors(null), 'id'), true)) {
            $errors[] = 'author_id: unknown author id ' . $authorId;
        }
        if ($relatedIds !== null && $relatedIds !== []) {
            $missing = array_values(array_diff($relatedIds, $reader->existingProductIds($relatedIds)));
            if ($missing !== []) {
                $errors[] = 'related_product_ids: unknown product id(s) ' . implode(', ', $missing) . '; nothing was changed';
            }
        }
    }

    /** @param list<string> $errors */
    private static function id(array $item, string $key, array &$errors): ?int
    {
        if (!array_key_exists($key, $item)) {
            return null;
        }
        if (!is_int($item[$key]) || $item[$key] < 1) {
            $errors[] = $key . ': must be a positive integer';
            return null;
        }

        return $item[$key];
    }

    /**
     * @param list<string> $errors
     * @return list<int>|null
     */
    private static function idList(array $item, string $key, int $max, int $min, array &$errors): ?array
    {
        if (!array_key_exists($key, $item)) {
            return null;
        }
        $list = $item[$key];
        if (!is_array($list) || !array_is_list($list) || count($list) < $min || count($list) > $max) {
            $errors[] = $key . ': must be a list of ' . $min . ' to ' . $max . ' positive integers';
            return null;
        }
        foreach ($list as $value) {
            if (!is_int($value) || $value < 1) {
                $errors[] = $key . ': must hold positive integers only';
                return null;
            }
        }

        return array_values(array_unique($list));
    }

    /** @param list<string> $errors */
    private static function text(array $item, string $key, int $max, array &$errors, bool $nonEmpty = false): ?string
    {
        if (!array_key_exists($key, $item)) {
            return null;
        }
        if (!is_string($item[$key])) {
            $errors[] = $key . ': must be a string';
            return null;
        }
        try {
            $clean = TextField::clean($item[$key]);
        } catch (AngleBracketReference $e) {
            $errors[] = $key . ': ' . $e->getMessage();
            return null;
        }
        if (mb_strlen($clean) > $max) {
            $errors[] = $key . ': must be at most ' . $max . ' characters';
            return null;
        }
        if ($nonEmpty && $clean === '') {
            $errors[] = $key . ': must not be empty';
            return null;
        }

        return $clean;
    }

    /**
     * @param list<string> $errors
     * @param list<string> $allowedClasses
     */
    private static function html(array $item, string $key, array &$errors, array $allowedClasses): ?string
    {
        if (!array_key_exists($key, $item)) {
            return null;
        }
        if (!is_string($item[$key])) {
            $errors[] = $key . ': must be a string';
            return null;
        }
        try {
            $clean = HtmlSanitizer::clean($item[$key], $allowedClasses);
        } catch (InputTooLarge) {
            $errors[] = $key . ': HTML is too large';
            return null;
        }
        // Повторне екранування може розрости текст (& стає &amp;) за межі колонки.
        if (strlen($clean) > HtmlSanitizer::MAX_BYTES) {
            $errors[] = $key . ': too long after cleaning (max ' . HtmlSanitizer::MAX_BYTES . ' bytes)';
            return null;
        }

        return $clean;
    }

    /** @param list<string> $errors */
    private static function url(array $item, array &$errors): ?string
    {
        if (!array_key_exists('url', $item)) {
            return null;
        }
        $url = is_string($item['url']) ? mb_strtolower(trim($item['url']), 'UTF-8') : null;
        // Адреса стає шляхом сторінки; ядро відхиляє лише «-» на краях, решту тут.
        if ($url === null || strlen($url) > self::URL_MAX || preg_match('/^[a-z0-9](?:[a-z0-9_-]*[a-z0-9_])?\z/', $url) !== 1) {
            $errors[] = 'url: must be 1 to ' . self::URL_MAX . ' characters a-z, 0-9, "-" or "_", not starting or ending with "-"';
            return null;
        }

        return $url;
    }

    /** @param list<string> $errors */
    private static function lang(array $item, array &$errors): ?string
    {
        if (!array_key_exists('lang', $item)) {
            return null;
        }
        if (!is_string($item['lang']) || preg_match('/^[a-z0-9_-]{1,10}\z/i', $item['lang']) !== 1) {
            $errors[] = 'lang: must be a language code such as "ua"';
            return null;
        }

        return strtolower($item['lang']);
    }

    /** @param list<string> $errors */
    private static function readTime(array $item, array &$errors): ?int
    {
        if (!array_key_exists('read_time', $item)) {
            return null;
        }
        if (!is_int($item['read_time']) || $item['read_time'] < 0 || $item['read_time'] > 65535) {
            $errors[] = 'read_time: must be an integer from 0 to 65535 (minutes)';
            return null;
        }

        return $item['read_time'];
    }

    /** @param list<string> $errors */
    private static function flag(array $item, string $key, array &$errors): ?bool
    {
        if (!array_key_exists($key, $item)) {
            return null;
        }
        if (!is_bool($item[$key])) {
            $errors[] = $key . ': must be a boolean';
            return null;
        }

        return $item[$key];
    }

    /** @param list<string> $errors */
    private static function moment(array $item, string $key, string $format, array &$errors): ?string
    {
        if (!array_key_exists($key, $item)) {
            return null;
        }
        $time = is_string($item[$key]) ? strtotime($item[$key]) : false;
        // ok_blog.date — TIMESTAMP: від 1970-01-01 00:00:01, менше зберігається як нульова дата.
        if ($time === false || $time <= 0) {
            $errors[] = $key . ': must be a date such as "2026-12-31" or "2026-12-31 10:00:00"';
            return null;
        }

        return date($format, $time);
    }

    /**
     * @param list<string> $errors
     * @return array{url?: string, data_base64?: string, filename?: string}|null
     */
    private static function image(array $item, array &$errors): ?array
    {
        if (!array_key_exists('image', $item)) {
            return null;
        }
        $image = $item['image'];
        if (!is_array($image) || ($image !== [] && array_is_list($image))) {
            $errors[] = 'image: must be an object with "url" or "data_base64" and "filename"';
            return null;
        }
        $unknown = array_diff(array_keys($image), ['url', 'data_base64', 'filename']);
        $isUrl = array_key_exists('url', $image);
        $isFile = array_key_exists('data_base64', $image) || array_key_exists('filename', $image);
        $stringsOk = array_reduce(array_keys($image), static fn(bool $ok, int|string $k): bool => $ok && is_string($image[$k]) && $image[$k] !== '', true);
        if ($unknown !== [] || $isUrl === $isFile || !$stringsOk || ($isFile && !(isset($image['data_base64'], $image['filename'])))) {
            $errors[] = 'image: give exactly one source, either "url" or "data_base64" together with "filename"';
            return null;
        }

        return $image;
    }
}
