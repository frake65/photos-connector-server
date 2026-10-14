<?php
declare(strict_types=1);
namespace OCA\ApplePhotosConnector\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/** Persistent, user-isolated reconciliation profiles, jobs, results and deduplication state. */
final class Version009100Date20261015000000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema=$schemaClosure();
        if(!$schema->hasTable('apc_scan_profiles')) {
            $table=$schema->createTable('apc_scan_profiles');
            $table->addColumn('id',Types::BIGINT,['autoincrement'=>true,'notnull'=>true]);
            $table->addColumn('user_id',Types::STRING,['length'=>64,'notnull'=>true]);
            $table->addColumn('name',Types::STRING,['length'=>100,'notnull'=>true]);
            $table->addColumn('folder_ids_json',Types::TEXT,['notnull'=>true]);
            $table->addColumn('include_subfolders',Types::BOOLEAN,['notnull'=>true,'default'=>true]);
            $table->addColumn('methods_json',Types::TEXT,['notnull'=>true]);
            $table->addColumn('created_at',Types::STRING,['length'=>32,'notnull'=>true]);
            $table->addColumn('updated_at',Types::STRING,['length'=>32,'notnull'=>true]);
            $table->setPrimaryKey(['id']); $table->addIndex(['user_id','id'],'apc_scan_prof_user');
        }
        if(!$schema->hasTable('apc_scan_jobs')) {
            $table=$schema->createTable('apc_scan_jobs');
            $table->addColumn('scan_id',Types::STRING,['length'=>36,'notnull'=>true]);
            $table->addColumn('user_id',Types::STRING,['length'=>64,'notnull'=>true]);
            $table->addColumn('profile_id',Types::BIGINT,['notnull'=>true]);
            $table->addColumn('snapshot_json',Types::TEXT,['notnull'=>true]);
            $table->addColumn('state',Types::STRING,['length'=>16,'notnull'=>true]);
            $table->addColumn('created_at',Types::STRING,['length'=>32,'notnull'=>true]);
            $table->addColumn('updated_at',Types::STRING,['length'=>32,'notnull'=>true]);
            $table->addColumn('started_at',Types::STRING,['length'=>32,'notnull'=>false]);
            $table->addColumn('completed_at',Types::STRING,['length'=>32,'notnull'=>false]);
            $table->addColumn('counters_json',Types::TEXT,['notnull'=>true]);
            $table->addColumn('cursor_json',Types::TEXT,['notnull'=>true]);
            $table->addColumn('cancel_requested',Types::BOOLEAN,['notnull'=>true,'default'=>false]);
            $table->addColumn('lease_until',Types::STRING,['length'=>32,'notnull'=>false]);
            $table->addColumn('attempts',Types::INTEGER,['notnull'=>true,'default'=>0]);
            $table->addColumn('error_code',Types::STRING,['length'=>64,'notnull'=>false]);
            $table->addColumn('incomplete',Types::BOOLEAN,['notnull'=>true,'default'=>false]);
            $table->setPrimaryKey(['scan_id']); $table->addIndex(['user_id','state','created_at'],'apc_scan_job_user_state');
            $table->addIndex(['state','lease_until'],'apc_scan_job_lease');
        }
        if(!$schema->hasTable('apc_scan_results')) {
            $table=$schema->createTable('apc_scan_results');
            $table->addColumn('id',Types::BIGINT,['autoincrement'=>true,'notnull'=>true]);
            $table->addColumn('scan_id',Types::STRING,['length'=>36,'notnull'=>true]);
            $table->addColumn('user_id',Types::STRING,['length'=>64,'notnull'=>true]);
            $table->addColumn('category',Types::STRING,['length'=>16,'notnull'=>true]);
            $table->addColumn('group_key',Types::STRING,['length'=>64,'notnull'=>true]);
            $table->addColumn('file_ids_json',Types::TEXT,['notnull'=>true]);
            $table->addColumn('features_json',Types::TEXT,['notnull'=>true]);
            $table->addColumn('checked_at',Types::STRING,['length'=>32,'notnull'=>true]);
            $table->setPrimaryKey(['id']); $table->addUniqueIndex(['scan_id','category','group_key'],'apc_scan_result_group');
            $table->addIndex(['user_id','scan_id','id'],'apc_scan_result_page');
        }
        if(!$schema->hasTable('apc_scan_seen')) {
            $table=$schema->createTable('apc_scan_seen');
            $table->addColumn('scan_id',Types::STRING,['length'=>36,'notnull'=>true]);
            $table->addColumn('user_id',Types::STRING,['length'=>64,'notnull'=>true]);
            $table->addColumn('file_id',Types::BIGINT,['notnull'=>true]);
            $table->addColumn('seen_at',Types::STRING,['length'=>32,'notnull'=>true]);
            $table->setPrimaryKey(['scan_id','user_id','file_id']);
        }
        return $schema;
    }
}
