<?php
declare(strict_types=1);
namespace OCA\ApplePhotosConnector\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/** Durable, owner-scoped fingerprint indexing and deletion state. */
final class Version009400Date20261027000000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        if (!$schema->hasTable('apc_reconciliation_folders')) {
            $table = $schema->createTable('apc_reconciliation_folders');
            $table->addColumn('id', Types::BIGINT, ['autoincrement'=>true, 'notnull'=>true]);
            $table->addColumn('user_id', Types::STRING, ['length'=>64, 'notnull'=>true]);
            $table->addColumn('folder_id', Types::BIGINT, ['notnull'=>true]);
            $table->addColumn('created_at', Types::STRING, ['length'=>32, 'notnull'=>true]);
            $table->addColumn('scan_generation', Types::BIGINT, ['notnull'=>true, 'default'=>0]);
            $table->addColumn('state', Types::STRING, ['length'=>16, 'notnull'=>true, 'default'=>'active']);
            $table->addColumn('coverage_state', Types::STRING, ['length'=>16, 'notnull'=>true, 'default'=>'never']);
            $table->addColumn('last_complete_scan_at', Types::STRING, ['length'=>32, 'notnull'=>false]);
            $table->addColumn('active_scan_id', Types::STRING, ['length'=>36, 'notnull'=>false]);
            $table->addColumn('active_deletion_id', Types::STRING, ['length'=>36, 'notnull'=>false]);
            $table->setPrimaryKey(['id']);
            $table->addUniqueIndex(['user_id','folder_id'], 'apc_recon_folder_owner');
        }
        $folders = $schema->getTable('apc_reconciliation_folders');
        foreach ([
            'scan_generation'=>[Types::BIGINT,['notnull'=>true,'default'=>0]],
            'state'=>[Types::STRING,['length'=>16,'notnull'=>true,'default'=>'active']],
            'coverage_state'=>[Types::STRING,['length'=>16,'notnull'=>true,'default'=>'never']],
            'last_complete_scan_at'=>[Types::STRING,['length'=>32,'notnull'=>false]],
            'active_scan_id'=>[Types::STRING,['length'=>36,'notnull'=>false]],
            'active_deletion_id'=>[Types::STRING,['length'=>36,'notnull'=>false]],
        ] as $name=>$spec) {
            if (!$folders->hasColumn($name)) $folders->addColumn($name,$spec[0],$spec[1]);
        }
        if (!$schema->hasTable('apc_reconciliation_users')) {
            $table=$schema->createTable('apc_reconciliation_users');
            $table->addColumn('user_id',Types::STRING,['length'=>64,'notnull'=>true]);
            $table->addColumn('generation',Types::BIGINT,['notnull'=>true,'default'=>0]);
            $table->addColumn('state',Types::STRING,['length'=>16,'notnull'=>true,'default'=>'active']);
            $table->addColumn('updated_at',Types::STRING,['length'=>32,'notnull'=>true]);
            $table->setPrimaryKey(['user_id']);
        }
        if (!$schema->hasTable('apc_recon_scan_jobs')) {
            $table=$schema->createTable('apc_recon_scan_jobs');
            $table->addColumn('scan_id',Types::STRING,['length'=>36,'notnull'=>true]);
            $table->addColumn('user_id',Types::STRING,['length'=>64,'notnull'=>true]);
            $table->addColumn('folder_id',Types::BIGINT,['notnull'=>true]);
            $table->addColumn('account_generation',Types::BIGINT,['notnull'=>true]);
            $table->addColumn('folder_generation',Types::BIGINT,['notnull'=>true]);
            $table->addColumn('active_key',Types::STRING,['length'=>64,'notnull'=>false]);
            $table->addColumn('request_key',Types::STRING,['length'=>128,'notnull'=>false]);
            $table->addColumn('state',Types::STRING,['length'=>16,'notnull'=>true]);
            $table->addColumn('offset_value',Types::BIGINT,['notnull'=>true,'default'=>0]);
            $table->addColumn('folder_etag',Types::STRING,['length'=>255,'notnull'=>true]);
            $table->addColumn('counters_json',Types::TEXT,['notnull'=>true]);
            $table->addColumn('batch_size',Types::INTEGER,['notnull'=>true]);
            $table->addColumn('max_files',Types::INTEGER,['notnull'=>true]);
            $table->addColumn('max_bytes',Types::BIGINT,['notnull'=>true]);
            $table->addColumn('max_file_bytes',Types::BIGINT,['notnull'=>true]);
            $table->addColumn('max_seconds',Types::INTEGER,['notnull'=>true]);
            $table->addColumn('created_at',Types::STRING,['length'=>32,'notnull'=>true]);
            $table->addColumn('updated_at',Types::STRING,['length'=>32,'notnull'=>true]);
            $table->addColumn('started_at',Types::STRING,['length'=>32,'notnull'=>false]);
            $table->addColumn('completed_at',Types::STRING,['length'=>32,'notnull'=>false]);
            $table->addColumn('lease_until',Types::STRING,['length'=>32,'notnull'=>false]);
            $table->addColumn('lease_generation',Types::BIGINT,['notnull'=>true,'default'=>0]);
            $table->addColumn('attempts',Types::INTEGER,['notnull'=>true,'default'=>0]);
            $table->addColumn('error_code',Types::STRING,['length'=>64,'notnull'=>false]);
            $table->setPrimaryKey(['scan_id']);
            $table->addUniqueIndex(['user_id','folder_id','active_key'],'apc_recon_scan_active');
            $table->addUniqueIndex(['user_id','request_key'],'apc_recon_scan_request');
            $table->addIndex(['state','lease_until'],'apc_recon_scan_lease');
        }
        if (!$schema->hasTable('apc_recon_fingerprints')) {
            $table=$schema->createTable('apc_recon_fingerprints');
            $table->addColumn('id',Types::BIGINT,['autoincrement'=>true,'notnull'=>true]);
            $table->addColumn('user_id',Types::STRING,['length'=>64,'notnull'=>true]);
            $table->addColumn('folder_id',Types::BIGINT,['notnull'=>true]);
            $table->addColumn('file_id',Types::BIGINT,['notnull'=>true]);
            $table->addColumn('sha256',Types::STRING,['length'=>64,'notnull'=>true]);
            $table->addColumn('bytes',Types::BIGINT,['notnull'=>true]);
            $table->addColumn('mime_type',Types::STRING,['length'=>255,'notnull'=>true]);
            $table->addColumn('mtime',Types::BIGINT,['notnull'=>true]);
            $table->addColumn('etag',Types::STRING,['length'=>255,'notnull'=>true]);
            $table->addColumn('scan_id',Types::STRING,['length'=>36,'notnull'=>true]);
            $table->addColumn('fingerprinted_at',Types::STRING,['length'=>32,'notnull'=>true]);
            $table->setPrimaryKey(['id']);
            $table->addUniqueIndex(['user_id','folder_id','file_id'],'apc_recon_fp_node');
            $table->addIndex(['user_id','bytes','sha256'],'apc_recon_fp_hash');
            $table->addIndex(['user_id','folder_id'],'apc_recon_fp_scope');
        }
        if (!$schema->hasTable('apc_recon_deletions')) {
            $table=$schema->createTable('apc_recon_deletions');
            $table->addColumn('deletion_id',Types::STRING,['length'=>36,'notnull'=>true]);
            $table->addColumn('user_id',Types::STRING,['length'=>64,'notnull'=>true]);
            $table->addColumn('scope_folder_id',Types::BIGINT,['notnull'=>false]);
            $table->addColumn('account_generation',Types::BIGINT,['notnull'=>true,'default'=>0]);
            $table->addColumn('folder_generation',Types::BIGINT,['notnull'=>true,'default'=>0]);
            $table->addColumn('idempotency_key',Types::STRING,['length'=>128,'notnull'=>true]);
            $table->addColumn('request_hash',Types::STRING,['length'=>64,'notnull'=>true]);
            $table->addColumn('active_key',Types::STRING,['length'=>64,'notnull'=>false]);
            $table->addColumn('state',Types::STRING,['length'=>16,'notnull'=>true]);
            $table->addColumn('cursor_id',Types::BIGINT,['notnull'=>true,'default'=>0]);
            $table->addColumn('lease_until',Types::STRING,['length'=>32,'notnull'=>false]);
            $table->addColumn('lease_generation',Types::BIGINT,['notnull'=>true,'default'=>0]);
            $table->addColumn('attempts',Types::INTEGER,['notnull'=>true,'default'=>0]);
            $table->addColumn('created_at',Types::STRING,['length'=>32,'notnull'=>true]);
            $table->addColumn('updated_at',Types::STRING,['length'=>32,'notnull'=>true]);
            $table->addColumn('completed_at',Types::STRING,['length'=>32,'notnull'=>false]);
            $table->addColumn('error_code',Types::STRING,['length'=>64,'notnull'=>false]);
            $table->setPrimaryKey(['deletion_id']);
            $table->addUniqueIndex(['user_id','idempotency_key'],'apc_recon_del_idem');
            $table->addUniqueIndex(['user_id','active_key'],'apc_recon_del_active');
            $table->addIndex(['state','lease_until'],'apc_recon_del_lease');
        }
        return $schema;
    }
}
