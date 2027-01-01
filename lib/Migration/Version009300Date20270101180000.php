<?php
declare(strict_types=1);
namespace OCA\ApplePhotosConnector\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Last file check per asset. A row counts only while its upload_target_id is
 * still the asset's current target, so a new upload invalidates it by itself.
 */
final class Version009300Date20270101180000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        if ($schema->hasTable('apc_file_checks')) { return $schema; }
        $table = $schema->createTable('apc_file_checks');
        $table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
        $table->addColumn('asset_id', Types::BIGINT, ['notnull' => true]);
        $table->addColumn('upload_target_id', Types::BIGINT, ['notnull' => true]);
        $table->addColumn('status', Types::STRING, ['length' => 16, 'notnull' => true]);
        $table->addColumn('detail', Types::STRING, ['length' => 32, 'notnull' => false]);
        $table->addColumn('found_path', Types::TEXT, ['notnull' => false]);
        $table->addColumn('checked_at', Types::STRING, ['length' => 32, 'notnull' => true]);
        // When the bytes were last hashed; quick checks keep it.
        $table->addColumn('content_checked_at', Types::STRING, ['length' => 32, 'notnull' => false]);
        $table->setPrimaryKey(['id']);
        $table->addUniqueIndex(['asset_id'], 'apc_check_asset');
        $table->addIndex(['status'], 'apc_check_status');
        return $schema;
    }
}
