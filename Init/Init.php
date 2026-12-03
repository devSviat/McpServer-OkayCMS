<?php

namespace Okay\Modules\Sviat\McpServer\Init;

use Okay\Core\Config;
use Okay\Core\Database;
use Okay\Core\EntityFactory;
use Okay\Core\Modules\AbstractInit;
use Okay\Core\Modules\EntityField;
use Okay\Core\QueryFactory;
use Okay\Core\ServiceLocator;
use Okay\Core\Settings;
use Okay\Modules\Sviat\McpServer\Entities\McpAuditEntity;
use Okay\Modules\Sviat\McpServer\Entities\McpImageSourcesEntity;
use Okay\Modules\Sviat\McpServer\Entities\McpRateEntity;
use Okay\Modules\Sviat\McpServer\Entities\McpReadCountersEntity;
use Okay\Modules\Sviat\McpServer\Entities\McpTokensEntity;
use Okay\Modules\Sviat\McpServer\Helpers\McpTokensHelper;
use Okay\Modules\Sviat\McpServer\Mcp\Sanitizer\ImageUrlValidator;
use Okay\Modules\Sviat\McpServer\ModuleSettings;

class Init extends AbstractInit
{
    public const string PERMISSION = 'sviat__mcp';

    public function install()
    {
        // Ядро вже вставило рядок модуля з enabled = 1, тож старі токени гасимо до міграцій.
        $this->revokeLeftoverAccess();
        $this->setBackendMainController('McpTokensAdmin');

        $this->migrateEntityTable(McpTokensEntity::class, [
            new EntityField('id')->setIndexPrimaryKey()->setTypeInt(11, false)->setAutoIncrement(),
            new EntityField('name')->setTypeVarchar(100, false),
            new EntityField('token_hash')->setTypeVarchar(64, false)->setIndexUnique(),
            new EntityField('token_hint')->setTypeVarchar(8, false),
            new EntityField('manager_id')->setTypeInt(11, false)->setIndex(),
            new EntityField('scopes')->setTypeVarchar(255, false),
            new EntityField('ip_allowlist')->setTypeText()->setNullable(),
            new EntityField('expires_at')->setTypeDatetime()->setNullable(),
            new EntityField('created_at')->setTypeDatetime(false),
            new EntityField('created_by_manager_id')->setTypeInt(11, false),
            new EntityField('last_used_at')->setTypeDatetime()->setNullable(),
            new EntityField('last_used_ip')->setTypeVarchar(45)->setNullable(),
            new EntityField('revoked_at')->setTypeDatetime()->setNullable(),
            new EntityField('manager_password_fingerprint')->setTypeVarchar(64, false),
        ]);

        // Індекси під фільтри журналу в адмінці (з сортуванням за часом) і під чистку за статусом.
        $createdAt = new EntityField('created_at')->setTypeDatetime(false)->setIndex();
        $this->migrateEntityTable(McpAuditEntity::class, [
            new EntityField('id')->setIndexPrimaryKey()->setTypeInt(11, false)->setAutoIncrement(),
            $createdAt,
            new EntityField('token_id')->setTypeInt(11, false)->setIndex(null, $createdAt),
            new EntityField('manager_id')->setTypeInt(11, false)->setIndex(null, $createdAt),
            new EntityField('ip')->setTypeVarchar(45, false),
            new EntityField('tool')->setTypeVarchar(64, false),
            new EntityField('status')->setTypeVarchar(16, false)->setIndex(null, $createdAt),
            new EntityField('entity_type')->setTypeVarchar(32)->setNullable(),
            new EntityField('entity_id')->setTypeInt(11)->setNullable(),
            new EntityField('changes')->setTypeMediumText()->setNullable(),
            new EntityField('request_id')->setTypeVarchar(16, false),
        ]);

        $day = new EntityField('day')->setTypeDatetime(false)->setIndex();
        $tool = new EntityField('tool')->setTypeVarchar(64, false);
        $this->migrateEntityTable(McpReadCountersEntity::class, [
            self::unsignedBigIntField('id')->setIndexPrimaryKey()->setAutoIncrement(),
            $day,
            new EntityField('token_id')->setTypeInt(11, false)->setIndexUnique(null, $tool, $day),
            new EntityField('manager_id')->setTypeInt(11, false)->setIndex(null, $day),
            $tool,
            new EntityField('hits')->setTypeInt(11, false)->setDefault(0),
            new EntityField('first_at')->setTypeDatetime(false),
            new EntityField('last_at')->setTypeDatetime(false),
        ]);

        $this->migrateEntityTable(McpImageSourcesEntity::class, [
            new EntityField('id')->setIndexPrimaryKey()->setTypeInt(11, false)->setAutoIncrement(),
            new EntityField('image_id')->setTypeInt(11, false)->setIndexUnique(),
            new EntityField('product_id')->setTypeInt(11, false)->setIndex(),
            new EntityField('url')->setTypeVarchar(ImageUrlValidator::MAX_LENGTH, false),
        ]);

        $bucket = new EntityField('bucket')->setTypeVarchar(100, false);
        $windowStart = new EntityField('window_start')->setTypeInt(11, false);
        $this->migrateEntityTable(McpRateEntity::class, [
            $bucket->setIndexUnique(null, $windowStart),
            $windowStart,
            new EntityField('hits')->setTypeInt(11, false)->setDefault(0),
        ]);
    }

    /**
     * Видалення модуля в ядрі прибирає лише рядок модуля: таблиці з токенами й увімкнений
     * сервер лишаються, і без цього повторне встановлення оживило б старі токени.
     */
    protected function revokeLeftoverAccess(): void
    {
        $locator = ServiceLocator::getInstance();
        new ModuleSettings($locator->getService(Settings::class))->setEnabled(false);
        // Перше встановлення: таблиці ще немає, а запит до неї лишив би SQL-помилку в журналі.
        if ($this->tableExists(McpTokensEntity::getTable())) {
            new McpTokensHelper($locator->getService(EntityFactory::class))->revokeAllActive();
        }
    }

    /** @param string $table entity table name with the "__" prefix placeholder */
    protected function tableExists(string $table): bool
    {
        $locator = ServiceLocator::getInstance();
        $name = (string) $locator->getService(Config::class)->get('db_prefix') . substr($table, 2);
        $sql = $locator->getService(QueryFactory::class)->newSqlQuery();
        $sql->setStatement('SELECT COUNT(*) AS found FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = :name');
        $sql->bindValue('name', $name);
        /** @var Database $db */
        $db = $locator->getService(Database::class);

        return $db->query($sql) === true && (int) $db->result('found') > 0;
    }

    public function init()
    {
        $this->registerBackendController('McpTokensAdmin');
        $this->addBackendControllerPermission('McpTokensAdmin', self::PERMISSION);
        $this->registerBackendController('McpAuditAdmin');
        $this->addBackendControllerPermission('McpAuditAdmin', self::PERMISSION);

        $this->extendBackendMenu('left_settings', [
            'sviat_mcp__menu_tokens' => ['McpTokensAdmin'],
            'sviat_mcp__menu_audit' => ['McpAuditAdmin'],
        ]);
    }

    /**
     * EntityField ядра не знає BIGINT, а SqlPresentor бере тип колонки з getType().
     * Тип збігається з тим, що показує SHOW COLUMNS, тож EntityMigrator не бачить розбіжності.
     */
    private static function unsignedBigIntField(string $name): EntityField
    {
        return new class($name) extends EntityField {
            public function getType()
            {
                return 'bigint(20) unsigned';
            }
        }->setTypeInt(20, false);
    }
}
