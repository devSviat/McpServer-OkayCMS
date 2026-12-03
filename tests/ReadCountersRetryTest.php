<?php

namespace Modules\Sviat\McpServer;

use Aura\Sql\ExtendedPdo;
use Okay\Core\Database;
use Okay\Core\QueryFactory;
use Okay\Core\QueryFactory\SqlQuery;
use Okay\Core\ServiceLocator;
use Okay\Modules\Sviat\McpServer\Entities\McpReadCountersEntity;
use PHPUnit\Framework\TestCase;

/** Гонку двох перших читань за день на живій базі не відтворити, тож порядок відповідей бази задається заглушкою. */
class ReadCountersRetryTest extends TestCase
{
    /** @var list<string> */
    private array $statements = [];

    /** @param list<int> $affectedRows відповідь бази на кожен запит по черзі */
    private function entity(array $affectedRows): McpReadCountersEntity
    {
        $db = $this->createStub(Database::class);
        $db->method('query')->willReturnCallback(function (SqlQuery $query): bool {
            $this->statements[] = strtok(trim($query->getStatement()), ' ');

            return true;
        });
        $db->method('affectedRows')->willReturnOnConsecutiveCalls(...$affectedRows);
        // Деструктор Database від'єднує свій PDO, а в дублікаті конструктор не викликався.
        new \ReflectionProperty(Database::class, 'pdo')->setValue($db, $this->createStub(ExtendedPdo::class));

        // Конструктор сутності тягне з'єднання з базою, якої в CI немає.
        $entity = new \ReflectionClass(McpReadCountersEntity::class)->newInstanceWithoutConstructor();
        new \ReflectionProperty($entity, 'db')->setValue($entity, $db);
        new \ReflectionProperty($entity, 'queryFactory')->setValue($entity, ServiceLocator::getInstance()->getService(QueryFactory::class));

        return $entity;
    }

    public function testRowInsertedByAParallelRequestIsCountedByARepeatedUpdate(): void
    {
        $this->entity([0, 0, 1])->hit('2030-06-01 00:00:00', 7, 3, 'okay_product_get', '2030-06-01 12:00:00');

        $this->assertSame(['UPDATE', 'INSERT', 'UPDATE'], $this->statements);
    }

    public function testFirstReadOfTheDayInsertsWithoutRetry(): void
    {
        $this->entity([0, 1])->hit('2030-06-01 00:00:00', 7, 3, 'okay_product_get', '2030-06-01 12:00:00');

        $this->assertSame(['UPDATE', 'INSERT'], $this->statements);
    }

    public function testRowThatVanishedAgainIsAnErrorNotASilentLoss(): void
    {
        $this->expectException(\RuntimeException::class);

        try {
            $this->entity([0, 0, 0])->hit('2030-06-01 00:00:00', 7, 3, 'okay_product_get', '2030-06-01 12:00:00');
        } finally {
            $this->assertSame(['UPDATE', 'INSERT', 'UPDATE'], $this->statements);
        }
    }
}
