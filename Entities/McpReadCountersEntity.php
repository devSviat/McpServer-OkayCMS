<?php

namespace Okay\Modules\Sviat\McpServer\Entities;

use Okay\Core\Entity\Entity;

/** Успішні читання: один рядок на токен, інструмент і день замість рядка на кожен виклик. */
class McpReadCountersEntity extends Entity
{
    protected static $fields = [
        'id',
        'day',
        'token_id',
        'manager_id',
        'tool',
        'hits',
        'first_at',
        'last_at',
    ];

    protected static $defaultOrderFields = ['day DESC', 'last_at DESC', 'id DESC'];
    protected static $table = 'sviat__mcp_read_counters';
    protected static $tableAlias = 'mrc';

    /**
     * Атомарний лічильник: сутність не має upsert, а прочитати й потім записати означало б гонку
     * між паралельними запитами одного токена. Спершу UPDATE, бо INSERT … ON DUPLICATE KEY при
     * innodb_autoinc_lock_mode=1 витрачає id на кожен виклик, і за кілька місяців на межі rate
     * limit лічильник упирається в кінець діапазону id.
     */
    public function hit(string $day, int $tokenId, int $managerId, string $tool, string $moment): void
    {
        if ($this->increment($day, $tokenId, $tool, $moment)) {
            return;
        }

        $insert = $this->queryFactory->newSqlQuery();
        $insert->setStatement(
            'INSERT INTO ' . self::getTable() . ' (day, token_id, manager_id, tool, hits, first_at, last_at) '
            . 'VALUES (:day, :token_id, :manager_id, :tool, 1, :first_at, :last_at) '
            // Паралельний запит міг вставити рядок між UPDATE і INSERT: тоді нічого не змінюємо
            // (0 рядків) і повторюємо UPDATE, а не пишемо помилку SQL у лог.
            . 'ON DUPLICATE KEY UPDATE id = id'
        );
        $insert->bindValues([
            'day' => $day, 'token_id' => $tokenId, 'manager_id' => $managerId, 'tool' => $tool, 'first_at' => $moment, 'last_at' => $moment,
        ]);
        if ($this->db->query($insert) !== true) {
            throw new \RuntimeException('Не вдалося порахувати читання в журналі MCP');
        }
        if ((int) $this->db->affectedRows() === 1 || $this->increment($day, $tokenId, $tool, $moment)) {
            return;
        }

        throw new \RuntimeException('Не вдалося порахувати читання в журналі MCP');
    }

    /**
     * @return bool чи знайшовся рядок за день
     * @phpstan-impure
     */
    private function increment(string $day, int $tokenId, string $tool, string $moment): bool
    {
        $update = $this->queryFactory->newSqlQuery();
        $update->setStatement(
            'UPDATE ' . self::getTable() . ' SET hits = hits + 1, last_at = GREATEST(last_at, :moment) '
            . 'WHERE token_id = :token_id AND tool = :tool AND day = :day'
        );
        $update->bindValues(['day' => $day, 'token_id' => $tokenId, 'tool' => $tool, 'moment' => $moment]);
        if ($this->db->query($update) !== true) {
            throw new \RuntimeException('Не вдалося порахувати читання в журналі MCP');
        }

        return (int) $this->db->affectedRows() > 0;
    }

    protected function filter__day_before(string $day): void
    {
        $this->select->where('mrc.day < :day_before');
        $this->select->bindValue('day_before', $day);
    }
}
