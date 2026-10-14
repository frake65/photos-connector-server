<?php
declare(strict_types=1);
namespace OCA\ApplePhotosConnector\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/** Additive cache for opt-in user-scoped external file inventory. No existing data is rewritten. */
final class Version009000Date20261014000000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        if (!$schema->hasTable('apc_external_files')) {
            $table = $schema->createTable('apc_external_files');
            $table->addColumn('id', Types::BIGINT, ['autoincrement'=>true, 'notnull'=>true]);
            $table->addColumn('user_id', Types::STRING, ['length'=>64, 'notnull'=>true]);
            $table->addColumn('file_id', Types::BIGINT, ['notnull'=>true]);
            $table->addColumn('path_key', Types::STRING, ['length'=>64, 'notnull'=>true]);
            $table->addColumn('path', Types::TEXT, ['notnull'=>true]);
            $table->addColumn('bytes', Types::BIGINT, ['notnull'=>true]);
            $table->addColumn('media_type', Types::STRING, ['length'=>255, 'notnull'=>true]);
            $table->addColumn('mtime', Types::BIGINT, ['notnull'=>true]);
            $table->addColumn('etag', Types::STRING, ['length'=>255, 'notnull'=>false]);
            $table->addColumn('sha256', Types::STRING, ['length'=>64, 'notnull'=>false]);
            $table->addColumn('metadata_json', Types::TEXT, ['notnull'=>false]);
            $table->addColumn('indexed_at', Types::STRING, ['length'=>32, 'notnull'=>true]);
            $table->setPrimaryKey(['id']);
            $table->addUniqueIndex(['user_id', 'file_id', 'path_key'], 'apc_external_file_node');
            $table->addIndex(['user_id', 'sha256', 'bytes'], 'apc_external_file_hash');
        }
        $assets = $schema->getTable('apc_assets');
        if (!$assets->hasIndex('apc_asset_file_id')) { $assets->addIndex(['user_id', 'nextcloud_file_id'], 'apc_asset_file_id'); }
        return $schema;
    }
}
