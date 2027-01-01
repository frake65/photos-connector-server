<?php
declare(strict_types=1);
namespace OCA\ApplePhotosConnector\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Upload tickets may be limited to one destination folder: content is then
 * only found, reused or kept inside that folder, and uploaded there otherwise.
 */
final class Version009200Date20270101000000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        $uploads = $schema->getTable('apc_uploads');
        if (!$uploads->hasColumn('scope_folder')) {
            $uploads->addColumn('scope_folder', Types::STRING, ['length' => 1500, 'notnull' => false]);
        }
        // The file a scoped copy replaced: its entries in the asset's synced
        // Photos albums move to the copy.
        $assets = $schema->getTable('apc_assets');
        if (!$assets->hasColumn('superseded_file_id')) {
            $assets->addColumn('superseded_file_id', Types::BIGINT, ['notnull' => false]);
        }
        return $schema;
    }
}
