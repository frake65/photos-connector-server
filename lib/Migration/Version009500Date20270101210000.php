<?php
declare(strict_types=1);
namespace OCA\ApplePhotosConnector\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/** Since when an administrator keeps imports from uploading a missing photo again; null normally. */
final class Version009500Date20270101210000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        $table = $schema->getTable('apc_assets');
        if (!$table->hasColumn('excluded_at')) {
            $table->addColumn('excluded_at', Types::STRING, ['length' => 32, 'notnull' => false]);
        }
        return $schema;
    }
}
