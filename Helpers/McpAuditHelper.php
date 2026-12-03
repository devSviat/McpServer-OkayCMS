<?php

namespace Okay\Modules\Sviat\McpServer\Helpers;

use Okay\Core\EntityFactory;
use Okay\Core\Modules\Extender\ExtenderFacade;
use Okay\Core\Settings;
use Okay\Modules\Sviat\McpServer\Entities\McpAuditEntity;
use Okay\Modules\Sviat\McpServer\Entities\McpReadCountersEntity;
use Okay\Modules\Sviat\McpServer\Mcp\AuditEntry;
use Okay\Modules\Sviat\McpServer\Mcp\Auth\Principal;

class McpAuditHelper
{
    public const string TRUNCATION_MARKER = '…[truncated]';
    public const int MAX_VALUE_BYTES = 2048;
    public const int MAX_CHANGES_BYTES = 16384;
    public const int RETENTION_WRITE_DAYS = 180;
    public const int RETENTION_OTHER_DAYS = 90;
    public const int RETENTION_READ_DAYS = 90;
    private const int GC_INTERVAL_SECONDS = 86400;
    public const int MAX_LIMIT = 100;
    private const int GC_BATCH = 500;
    private const int GC_MAX_BATCHES = 20;
    private const int MAX_IP_LENGTH = 45;
    private const int MAX_REQUEST_ID_LENGTH = 16;
    private const string GC_MARKER = 'sviat__mcp__audit_gc_at';
    private const string DATETIME_FORMAT = 'Y-m-d H:i:s';
    private const string DAY_FORMAT = 'Y-m-d 00:00:00';

    public function __construct(
        private EntityFactory $entityFactory,
        private Settings $settings,
        private int $gcBatch = self::GC_BATCH,
    ) {}

    /** Без Principal (відмова до автентифікації) токен і менеджер записуються як 0. */
    public function record(?Principal $principal, string $ip, string $requestId, AuditEntry $entry): void
    {
        $changes = $entry->changes === null
            ? null
            : json_encode($entry->changes, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        if (is_string($changes) && strlen($changes) > self::MAX_CHANGES_BYTES) {
            $changes = self::truncatedChanges($changes);
        }

        /** @var McpAuditEntity $audit */
        $audit = $this->entityFactory->get(McpAuditEntity::class);
        $audit->add([
            'created_at' => self::format(new \DateTimeImmutable()),
            'token_id' => $principal === null ? 0 : $principal->tokenId,
            'manager_id' => $principal === null ? 0 : $principal->managerId,
            'ip' => substr($ip, 0, self::MAX_IP_LENGTH),
            'tool' => substr($entry->tool, 0, 64),
            'status' => $entry->status,
            'entity_type' => $entry->entityType,
            'entity_id' => $entry->entityId,
            'changes' => is_string($changes) ? $changes : null,
            'request_id' => substr($requestId, 0, self::MAX_REQUEST_ID_LENGTH),
        ]);

        $this->collectGarbage();

        ExtenderFacade::execute(__METHOD__, null, func_get_args());
    }

    /**
     * Успішне читання нічого не змінює, тож замість рядка на виклик рахуємо виклики за день
     * на токен та інструмент: журнал не росте разом з кількістю запитів агента.
     */
    public function countRead(Principal $principal, string $tool): void
    {
        $now = new \DateTimeImmutable();
        /** @var McpReadCountersEntity $counters */
        $counters = $this->entityFactory->get(McpReadCountersEntity::class);
        $counters->hit(self::formatDay($now), $principal->tokenId, $principal->managerId, substr($tool, 0, 64), self::format($now));

        $this->collectGarbage();

        ExtenderFacade::execute(__METHOD__, null, func_get_args());
    }

    /**
     * Лише змінені ключі у вигляді ['key' => ['before' => …, 'after' => …]].
     * Скаляри порівнюються як рядки, тож "10" і 10 вважаються однаковими.
     *
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     * @return array<string, array{before: mixed, after: mixed}>
     */
    public function diff(array $before, array $after): array
    {
        $diff = [];
        foreach (array_keys($before + $after) as $key) {
            $old = $before[$key] ?? null;
            $new = $after[$key] ?? null;
            if (self::comparable($old) === self::comparable($new)) {
                continue;
            }
            $diff[$key] = ['before' => self::truncate($old), 'after' => self::truncate($new)];
        }

        return ExtenderFacade::execute(__METHOD__, $diff, func_get_args());
    }

    /**
     * @param array{token_id?: int, manager_id?: int, tool?: string, status?: string} $filter
     * @return array{items: list<object>, total: int}
     */
    public function find(array $filter, int $page, int $limit): array
    {
        $criteria = array_intersect_key($filter, ['token_id' => 1, 'manager_id' => 1, 'tool' => 1, 'status' => 1]);

        /** @var McpAuditEntity $audit */
        $audit = $this->entityFactory->get(McpAuditEntity::class);
        $items = array_values((array) $audit->find($criteria + ['page' => max(1, $page), 'limit' => min(self::MAX_LIMIT, max(1, $limit))]));
        $total = (int) $this->entityFactory->get(McpAuditEntity::class)->count($criteria);

        return ExtenderFacade::execute(__METHOD__, ['items' => $items, 'total' => $total], func_get_args());
    }

    /**
     * @param array{token_id?: int, manager_id?: int, tool?: string} $filter
     * @return array{items: list<object>, total: int}
     */
    public function findReads(array $filter, int $page, int $limit): array
    {
        $criteria = array_intersect_key($filter, ['token_id' => 1, 'manager_id' => 1, 'tool' => 1]);

        /** @var McpReadCountersEntity $counters */
        $counters = $this->entityFactory->get(McpReadCountersEntity::class);
        $items = array_values((array) $counters->find($criteria + ['page' => max(1, $page), 'limit' => min(self::MAX_LIMIT, max(1, $limit))]));
        $total = (int) $this->entityFactory->get(McpReadCountersEntity::class)->count($criteria);

        return ExtenderFacade::execute(__METHOD__, ['items' => $items, 'total' => $total], func_get_args());
    }

    private function collectGarbage(): void
    {
        $now = time();
        if ($now - (int) $this->settings->get(self::GC_MARKER) < self::GC_INTERVAL_SECONDS) {
            return;
        }
        $this->settings->set(self::GC_MARKER, $now);

        $backlog = $this->purge(McpAuditEntity::class, [
            'status' => AuditEntry::STATUS_OK,
            'created_before' => self::format(new \DateTimeImmutable('-' . self::RETENTION_WRITE_DAYS . ' days')),
        ]);
        $backlog = $this->purge(McpAuditEntity::class, [
            'status' => [AuditEntry::STATUS_DRY_RUN, AuditEntry::STATUS_ERROR, AuditEntry::STATUS_DENIED],
            'created_before' => self::format(new \DateTimeImmutable('-' . self::RETENTION_OTHER_DAYS . ' days')),
        ]) || $backlog;
        $backlog = $this->purge(McpReadCountersEntity::class, [
            'day_before' => self::formatDay(new \DateTimeImmutable('-' . self::RETENTION_READ_DAYS . ' days')),
        ]) || $backlog;

        // Пачка вийшла повною: залишок дочищаємо наступним записом, а не за добу.
        if ($backlog) {
            $this->settings->set(self::GC_MARKER, $now - self::GC_INTERVAL_SECONDS + 60);
        }
    }

    /**
     * Видаляє пачками за id: коротка транзакція на пачку не тримає блокування таблиці,
     * поки агент пише.
     *
     * @param class-string<McpAuditEntity|McpReadCountersEntity> $entityClass
     * @param array<string, mixed> $filter
     * @return bool true, якщо за раз вичистити все не вдалося
     */
    private function purge(string $entityClass, array $filter): bool
    {
        for ($batch = 0; $batch < self::GC_MAX_BATCHES; $batch++) {
            $ids = (array) $this->entityFactory->get($entityClass)->cols(['id'])->find($filter + ['limit' => $this->gcBatch]);
            if ($ids === []) {
                return false;
            }
            $this->entityFactory->get($entityClass)->delete($ids);
            if (count($ids) < $this->gcBatch) {
                return false;
            }
        }

        return true;
    }

    private static function comparable(mixed $value): mixed
    {
        if (!is_scalar($value)) {
            return $value;
        }

        // «10.00» з бази і 10 з вхідних даних — те саме число.
        $text = (string) $value;
        if (preg_match('/^[+-]?\d+(\.\d+)?$/', $text) === 1) {
            $text = ltrim($text, '+');
            if (str_contains($text, '.')) {
                $text = rtrim(rtrim($text, '0'), '.');
            }
            return $text === '-0' ? '0' : $text;
        }

        return $text;
    }

    private static function truncate(mixed $value): mixed
    {
        if (!is_string($value) || strlen($value) <= self::MAX_VALUE_BYTES) {
            return $value;
        }

        $room = self::MAX_VALUE_BYTES - strlen(self::TRUNCATION_MARKER);
        return mb_strcut($value, 0, $room, 'UTF-8') . self::TRUNCATION_MARKER;
    }

    /**
     * Обрізаний JSON уже не розбирається, тож зберігається обгортка з початком тексту, і запис
     * лишається валідним JSON. Екранування лапок у head робить його довшим, тож довжину
     * підганяємо, поки обгортка не влізе в межу.
     */
    private static function truncatedChanges(string $json): string
    {
        $room = self::MAX_CHANGES_BYTES;
        do {
            $head = mb_strcut($json, 0, $room, 'UTF-8');
            $wrapped = (string) json_encode(['_truncated' => true, 'head' => $head], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $room -= max(1, strlen($wrapped) - self::MAX_CHANGES_BYTES);
        } while (strlen($wrapped) > self::MAX_CHANGES_BYTES);

        return $wrapped;
    }

    private static function formatDay(\DateTimeImmutable $moment): string
    {
        return $moment->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format(self::DAY_FORMAT);
    }

    /** Базові дати зберігаються в часовому поясі PHP за замовчуванням. */
    private static function format(\DateTimeImmutable $moment): string
    {
        return $moment->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format(self::DATETIME_FORMAT);
    }
}
