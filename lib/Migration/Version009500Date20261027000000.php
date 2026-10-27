<?php
declare(strict_types=1);
namespace OCA\ApplePhotosConnector\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/** Exact reconciliation outcomes and external links, isolated from upload targets. */
final class Version009500Date20261027000000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema=$schemaClosure();
        if(!$schema->hasTable('apc_external_asset_links')){
            $t=$schema->createTable('apc_external_asset_links');
            $t->addColumn('id',Types::BIGINT,['autoincrement'=>true,'notnull'=>true]);
            $t->addColumn('user_id',Types::STRING,['length'=>64,'notnull'=>true]);
            $t->addColumn('source_id',Types::STRING,['length'=>36,'notnull'=>true]);
            $t->addColumn('asset_id',Types::BIGINT,['notnull'=>true]);
            $t->addColumn('folder_id',Types::BIGINT,['notnull'=>true]);
            $t->addColumn('file_id',Types::BIGINT,['notnull'=>true]);
            $t->addColumn('bytes',Types::BIGINT,['notnull'=>true]);
            $t->addColumn('sha256',Types::STRING,['length'=>64,'notnull'=>true]);
            $t->addColumn('etag',Types::STRING,['length'=>255,'notnull'=>true]);
            $t->addColumn('state',Types::STRING,['length'=>16,'notnull'=>true,'default'=>'active']);
            $t->addColumn('created_at',Types::STRING,['length'=>32,'notnull'=>true]);
            $t->addColumn('updated_at',Types::STRING,['length'=>32,'notnull'=>true]);
            $t->setPrimaryKey(['id']);
            $t->addUniqueIndex(['user_id','source_id','asset_id'],'apc_ext_link_asset');
            $t->addIndex(['user_id','folder_id','file_id'],'apc_ext_link_file');
        }
        if(!$schema->hasTable('apc_recon_requests')){
            $t=$schema->createTable('apc_recon_requests');
            $t->addColumn('id',Types::BIGINT,['autoincrement'=>true,'notnull'=>true]);
            $t->addColumn('user_id',Types::STRING,['length'=>64,'notnull'=>true]);
            $t->addColumn('idempotency_key',Types::STRING,['length'=>128,'notnull'=>true]);
            $t->addColumn('request_hash',Types::STRING,['length'=>64,'notnull'=>true]);
            $t->addColumn('folder_ids_json',Types::TEXT,['notnull'=>true]);
            $t->addColumn('response_json',Types::TEXT,['notnull'=>false]);
            $t->addColumn('revoked',Types::BOOLEAN,['notnull'=>true,'default'=>false]);
            $t->addColumn('created_at',Types::STRING,['length'=>32,'notnull'=>true]);
            $t->setPrimaryKey(['id']);
            $t->addUniqueIndex(['user_id','idempotency_key'],'apc_recon_req_key');
            $t->addIndex(['user_id','id'],'apc_recon_req_owner_id');
        }
        $deletions=$schema->getTable('apc_recon_deletions');
        if(!$deletions->hasColumn('phase'))$deletions->addColumn('phase',Types::STRING,['length'=>16,'notnull'=>true,'default'=>'fingerprints']);
        return $schema;
    }
}
