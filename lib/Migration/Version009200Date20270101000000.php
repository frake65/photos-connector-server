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
        $table = $schema->getTable('apc_uploads');
        if ($table->hasColumn('scope_folder')) { return $schema; }
        $table->addColumn('scope_folder', Types::STRING, ['length' => 1500, 'notnull' => false]);
        return $schema;
    }
}
