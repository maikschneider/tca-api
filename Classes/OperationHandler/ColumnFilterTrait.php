<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApi\OperationHandler;

use MaikSchneider\TcaApi\Configuration\ApiDefinition;

/**
 * Filters and normalizes writable column values for TYPO3 DataHandler.
 *
 * Array values (e.g. MM relation UIDs) are converted to comma-separated strings,
 * which is the format DataHandler expects for multi-value TCA fields.
 */
trait ColumnFilterTrait
{
    /**
     * @param string $operation create or update: explicit mode keeps the columns whose
     *                          groups include it, so a create-only column is not updatable
     */
    private function filterWritableColumns(array $body, ApiDefinition $config, ?string $recordType, string $operation): array
    {
        return array_map(
            static fn (mixed $value): mixed => \is_array($value) ? implode(',', $value) : $value,
            $this->writableColumnsOf($body, $config, $recordType, $operation),
        );
    }

    /**
     * Picks the writable columns of the body with their values unchanged, so
     * nested objects that still need resolving stay intact.
     */
    private function writableColumnsOf(array $body, ApiDefinition $config, ?string $recordType, string $operation): array
    {
        $result = [];

        if (!$config->isExplicitMode) {
            // Default mode: accept all exposable TCA columns present in the body
            foreach (array_keys($config->columnMap($recordType)) as $column) {
                if (\array_key_exists($column, $body)) {
                    $result[$column] = $body[$column];
                }
            }
        } else {
            // Explicit mode
            foreach ($config->columns as $column => $columnDef) {
                if (!$columnDef->isWritable($operation)) {
                    continue;
                }

                if (\array_key_exists($column, $body)) {
                    $result[$column] = $body[$column];
                }
            }
        }

        // Password columns must never be accepted via API input — regardless of mode or column config.
        foreach (array_keys($result) as $column) {
            if (($GLOBALS['TCA'][$config->table]['columns'][$column]['config']['type'] ?? '') === 'password') {
                unset($result[$column]);
            }
        }

        // Strip ownership columns — server-managed and never client-writable
        foreach (array_unique(array_filter([
            $config->ownershipColumn,
            $config->ownershipSetOnCreate,
        ])) as $col) {
            unset($result[$col]);
        }

        return $result;
    }
}
