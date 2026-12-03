<?php

namespace Okay\Modules\Sviat\McpServer\Mcp;

use Okay\Core\Database;
use Okay\Core\QueryFactory;
use Okay\Core\Settings;

class RateLimiter
{
    public const int WINDOW_SECONDS = 60;
    public const int KEEP_SECONDS = 600;
    public const int MAX_BUCKET_LENGTH = 100;
    private const string GC_MARKER = 'sviat__mcp__rate_gc_at';

    public function __construct(
        private QueryFactory $queryFactory,
        private Database $db,
        private Settings $settings,
    ) {}

    /**
     * Рахує запит у фіксованому 60-секундному вікні.
     *
     * @return int 0, якщо запит дозволено; інакше секунди до кінця вікна
     */
    public function hit(string $bucket, int $limit, int $now): int
    {
        if ($bucket === '' || strlen($bucket) > self::MAX_BUCKET_LENGTH) {
            throw new \InvalidArgumentException('Некоректний бакет rate limit');
        }

        $windowStart = $now - $now % self::WINDOW_SECONDS;
        $hits = $this->increment($bucket, $windowStart);
        $this->collectGarbage($now);

        return $hits <= $limit ? 0 : $windowStart + self::WINDOW_SECONDS - $now;
    }

    /**
     * Дивиться на вікно, нічого не записуючи: потрібна, щоб перевірити бюджет невдач до
     * звернення до токенів, не витрачаючи його на легітимний трафік.
     *
     * @return int 0, якщо наступний hit() ще пройде; інакше секунди до кінця вікна
     */
    public function peek(string $bucket, int $limit, int $now): int
    {
        if ($bucket === '' || strlen($bucket) > self::MAX_BUCKET_LENGTH) {
            throw new \InvalidArgumentException('Некоректний бакет rate limit');
        }

        $windowStart = $now - $now % self::WINDOW_SECONDS;
        $sql = $this->queryFactory->newSqlQuery();
        $sql->setStatement(
            'SELECT hits FROM __sviat__mcp_rate WHERE bucket = :bucket AND window_start = :window_start '
        );
        $sql->bindValues(['bucket' => $bucket, 'window_start' => $windowStart]);

        if ($this->db->query($sql) !== true) {
            throw new \RuntimeException('Не вдалося прочитати лічильник rate limit');
        }
        $hits = (int) $this->db->result('hits');

        return $hits < $limit ? 0 : $windowStart + self::WINDOW_SECONDS - $now;
    }

    /**
     * Сутність без id не дає атомарного інкременту, тому тут прямий SQL. LAST_INSERT_ID(expr)
     * повертає значення з того ж запиту, окремого читання (і гонки) немає.
     */
    private function increment(string $bucket, int $windowStart): int
    {
        $sql = $this->queryFactory->newSqlQuery();
        $sql->setStatement(
            'INSERT INTO __sviat__mcp_rate (bucket, window_start, hits) VALUES (:bucket, :window_start, 1) '
            . 'ON DUPLICATE KEY UPDATE hits = LAST_INSERT_ID(hits + 1) '
        );
        $sql->bindValues(['bucket' => $bucket, 'window_start' => $windowStart]);

        if ($this->db->query($sql) !== true) {
            throw new \RuntimeException('Не вдалося порахувати запит у rate limit');
        }

        // Нове вікно: рядок вставлено (1 змінений рядок), LAST_INSERT_ID тут не виставляється.
        return $this->db->affectedRows() === 1 ? 1 : (int) $this->db->insertId();
    }

    private function collectGarbage(int $now): void
    {
        if ($now - (int) $this->settings->get(self::GC_MARKER) < self::WINDOW_SECONDS) {
            return;
        }
        $this->settings->set(self::GC_MARKER, $now);

        $sql = $this->queryFactory->newSqlQuery();
        $sql->setStatement('DELETE FROM __sviat__mcp_rate WHERE window_start < :cutoff ');
        $sql->bindValues(['cutoff' => $now - self::KEEP_SECONDS]);
        $this->db->query($sql);
    }
}
