<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApi\Serializer\Processing;

use MaikSchneider\TcaApi\Configuration\ColumnDefinition;

interface ColumnProcessorInterface
{
    /**
     * Process a column value into a serializable scalar or structure.
     *
     * @param mixed $value  Raw column value; null for virtual properties.
     * @param array $context ['serializedRow' => [...], 'rawRow' => [...], 'request' => ?ServerRequestInterface, 'table' => string, 'column' => string]
     *                       The request is the API request being answered; null outside one.
     *                       Table and column name the cell being processed, for log context.
     */
    public function process(mixed $value, ColumnDefinition $config, array $context): mixed;
}
