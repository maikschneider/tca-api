<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApi\Serializer;

use MaikSchneider\TcaApi\Cache\CacheTagCollector;
use MaikSchneider\TcaApi\Configuration\ApiDefinition;
use MaikSchneider\TcaApi\Configuration\ColumnDefinition;
use MaikSchneider\TcaApi\Dispatcher\RequestDispatcher;
use MaikSchneider\TcaApi\Serializer\Processing\ColumnProcessorInterface;
use MaikSchneider\TcaApi\Serializer\Processing\PreloadingProcessorInterface;
use MaikSchneider\TcaApi\Serializer\Processing\ProcessorGuard;
use MaikSchneider\TcaApi\Serializer\Processing\RichTextProcessor;
use MaikSchneider\TcaApi\Serializer\Processing\TypoLinkProcessor;
use MaikSchneider\TcaApi\Tca\RelationCardinality;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Core\Schema\Field\FileFieldType;
use TYPO3\CMS\Core\Schema\Field\FlexFormFieldType;
use TYPO3\CMS\Core\Schema\Field\JsonFieldType;
use TYPO3\CMS\Core\Schema\Field\RelationalFieldTypeInterface;
use TYPO3\CMS\Core\Schema\TcaSchema;
use TYPO3\CMS\Core\Schema\TcaSchemaFactory;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Core\Versioning\VersionState;

/**
 * Serializes a TCA domain record to a Hydra JSON-LD array.
 *
 * Acts as the orchestrator that delegates to focused collaborators:
 * - FileFieldSerializer   — type=file columns
 * - RelationSerializer    — hasOne and hasMany relations
 * - GroupFieldSerializer   — type=group fields (via RelationSerializer)
 *
 * All data is read directly from raw DB rows — no RecordFactory, no RecordInterface.
 * The Schema API (TcaSchemaFactory) is used to introspect field types and relationship
 * cardinality. File references are resolved via FileRepository::findByRelation().
 *
 * Embed config (per column):
 *   'embed' => true              — embed full related record at depth 1
 *   'embed' => ['depth' => N]   — embed N levels deep
 *   'embed' => ['columns' => […]] — embed only these columns of the related record
 *   (no 'embed' key)            — return shallow stub {@id, @type, uid}  [default]
 */
final class ResourceSerializer
{
    /** Property a preview adds to each top-level record, see previewState(). */
    public const PREVIEW_STATE = 'previewState';

    /** @var array<string, TcaSchema> Schemas cached per table to avoid repeated factory calls during collection serialization. */
    private array $schemaCache = [];

    /** @var array<int, array<class-string, array{processor: ColumnProcessorInterface, uids: array<int, true>}>> Processors prepared for the current collection, per API definition. */
    private array $preparedProcessors = [];

    public function __construct(
        private readonly TcaSchemaFactory $schemaFactory,
        private readonly CacheTagCollector $cacheTagCollector,
        private readonly FileFieldSerializer $fileFieldSerializer,
        private readonly RelationSerializer $relationSerializer,
        private readonly ProcessorGuard $processorGuard,
        private readonly DateTimeValueFormatter $dateTimeValueFormatter = new DateTimeValueFormatter(),
    ) {
    }

    /**
     * Serialize a single raw DB row.
     *
     * @param array  $preloaded      ['rows' => [foreignTable => [uid => row]], 'relations' => [table => [column => [parentUid => [uid, ...]]]], 'files' => [table => PreloadedFileReferences], '__request' => the API request, handed to column processors]
     * @param int    $remainingDepth -1 = top level (use per-column embed config); ≥0 = recursive budget from parent embed
     * @param array  $visited        ['table:uid' => true] cycle-prevention guard
     * @param string $operation      Current operation context: 'list', 'show', 'create', 'update', or '' for default
     */
    public function serialize(
        array $row,
        ApiDefinition $config,
        string $baseUrl,
        array $fields = [],
        array $preloaded = [],
        int $remainingDepth = -1,
        array $visited = [],
        string $operation = '',
    ): array {
        $uid           = (int)$row['uid'];
        // A translation owns its file references, stored against its own uid.
        $fileOwnerUid  = (int)($row['_LOCALIZED_UID'] ?? $uid);
        $schema        = $this->getSchema($config->table);
        $recordType    = $config->recordTypeOf($row);
        $columnMap     = $config->columnMap($recordType);
        $fieldSchema   = $recordType !== null && $schema->hasSubSchema($recordType) ? $schema->getSubSchema($recordType) : $schema;
        $preloadedFiles = $preloaded['files'][$config->table] ?? null;

        // The base '{table}' tag is added by RequestDispatcher at cache activation
        $this->cacheTagCollector->addTag($config->table . '_' . $uid);

        // Derive the API prefix from $baseUrl by stripping the resource name portion.
        // e.g. '/_api/articles' → '/_api', '/custom-api/articles' → '/custom-api'
        $apiPrefix = \strlen($config->resourceName) > 0
            ? rtrim(substr($baseUrl, 0, \strlen($baseUrl) - \strlen($config->resourceName)), '/')
            : rtrim($baseUrl, '/');

        // An embedded record without an item endpoint stays a blank node: an @id
        // pointing at it would not dereference.
        $result = $remainingDepth >= 0 && !$config->isAddressable()
            ? ['@type' => $config->resourceType, 'uid' => $uid]
            : ['@type' => $config->resourceType, '@id' => $baseUrl . '/' . $uid, 'uid' => $uid];

        foreach ($columnMap as $column => $columnDef) {
            if ($config->isExplicitMode && !$columnDef->isReadable($operation)) {
                continue;
            }
            if ($fields !== [] && !\in_array($column, $fields, true)) {
                continue;
            }
            $columnSchema = $fieldSchema->hasField($column) ? $fieldSchema : $schema;
            if (!$columnSchema->hasField($column)) {
                continue;
            }

            $field = $columnSchema->getField($column);

            // Password columns must never appear in API responses, even when explicitly configured.
            if (($GLOBALS['TCA'][$config->table]['columns'][$column]['config']['type'] ?? '') === 'password') {
                continue;
            }

            if ($field instanceof FileFieldType) {
                $result[$column] = $this->fileFieldSerializer->serialize($column, $field, $columnDef, $config->table, $fileOwnerUid, $preloadedFiles);
                continue;
            }

            if (!($field instanceof RelationalFieldTypeInterface)) {
                $value = $row[$column] ?? null;

                $isProcessorDefined = $columnDef->processor !== null;

                // preprocess FlexForm XML data
                if (!$isProcessorDefined && $field instanceof FlexFormFieldType) {
                    $value = $this->decodeFlexFormValue($value);
                }

                // Format datetime fields to ISO 8601
                if (!$isProcessorDefined && ($field->getConfiguration()['type'] ?? '') === 'datetime') {
                    $dbType = $field->getConfiguration()['dbType'] ?? null;
                    $value = $this->dateTimeValueFormatter->format($value, $dbType);
                }

                // preprocess JSON data
                $isJsonField = $field instanceof JsonFieldType || ($field->getConfiguration()['type'] ?? '') === 'imageManipulation';
                if (!$isProcessorDefined && $isJsonField) {
                    $value = $this->decodeJsonValue($value);
                }

                $defaultProcessor = $isProcessorDefined ? null : self::defaultProcessorFor($field->getConfiguration());
                if ($defaultProcessor !== null) {
                    $processor = $this->processorGuard->instantiate($defaultProcessor, $config->table, $column, $uid);
                    $result[$column] = $processor instanceof ColumnProcessorInterface
                        ? $this->processorGuard->run(
                            static fn () => $processor->process($value, $columnDef, ['serializedRow' => $result, 'rawRow' => $row, 'request' => $preloaded['__request'] ?? null, 'table' => $config->table, 'column' => $column]),
                            $defaultProcessor,
                            $config->table,
                            $column,
                            $uid,
                        )
                        : null;
                    continue;
                }

                $result[$column] = $this->applyColumnProcessor($value, $columnDef, $result, $row, $config, $column, $uid, $preloaded);
                continue;
            }

            if (RelationCardinality::isHasOne($field->getConfiguration())) {
                $result[$column] = $this->relationSerializer->serializeHasOne($column, $columnDef, $config, $row, $field, $preloaded, $remainingDepth, $visited, $operation, $apiPrefix, $this);
                continue;
            }

            $result[$column] = $this->relationSerializer->serializeHasManyField($column, $columnDef, $config, $row, $field, $preloaded, $remainingDepth, $visited, $operation, $apiPrefix, $this);
        }

        // Column callbacks run after all columns and relations are resolved
        foreach ($columnMap as $column => $columnDef) {
            if ($columnDef->callback === null) {
                continue;
            }
            if ($config->isExplicitMode && !$columnDef->isReadable($operation)) {
                continue;
            }
            if ($fields !== [] && !\in_array($column, $fields, true)) {
                continue;
            }

            /** @var array{class-string, string} $callback */
            $callback = $columnDef->callback;
            [$class, $method] = $callback;
            $result[$column] = GeneralUtility::makeInstance($class)->$method($result, $row);
        }

        foreach ($config->virtualProperties as $virtualPropertyName => $virtualPropDef) {
            // A virtual property's own groups apply in default mode too.
            if (($config->isExplicitMode || $virtualPropDef->hasGroups()) && !$virtualPropDef->isReadable($operation)) {
                continue;
            }
            // With per-type columns, a virtual property over a column follows that column.
            if ($config->typeSchemas && $virtualPropDef->column !== null && !isset($columnMap[$virtualPropDef->column])) {
                continue;
            }
            if ($fields !== [] && !\in_array($virtualPropertyName, $fields, true)) {
                continue;
            }

            $columnRef   = $virtualPropDef->column;
            $columnField = null;
            if ($columnRef !== null && $schema->hasField($columnRef)) {
                $columnField = $schema->getField($columnRef);
            }

            // Establish the base value from a file column or processor, if defined.
            if ($columnField instanceof FileFieldType) {
                $result[$virtualPropertyName] = $this->fileFieldSerializer->serialize($columnRef, $columnField, $virtualPropDef, $config->table, $fileOwnerUid, $preloadedFiles);
            } elseif ($virtualPropDef->processor !== null) {
                $value = $columnRef !== null ? ($row[$columnRef] ?? null) : null;
                $result[$virtualPropertyName] = $this->applyColumnProcessor($value, $virtualPropDef, $result, $row, $config, $virtualPropertyName, $uid, $preloaded);
            }

            // A callback, when present, always runs last
            if ($virtualPropDef->callback !== null) {
                /** @var array{class-string, string} $callback */
                $callback = $virtualPropDef->callback;
                [$class, $method] = $callback;
                $result[$virtualPropertyName] = GeneralUtility::makeInstance($class)->$method($result, $row);
            }
        }

        $request = $preloaded['__request'] ?? null;
        if ($remainingDepth < 0 && $request instanceof ServerRequestInterface && $request->getAttribute(RequestDispatcher::PREVIEW_ATTRIBUTE) === true) {
            $result[self::PREVIEW_STATE] = $this->previewState($config->table, $row);
        }

        return $result;
    }

    /**
     * What a preview shows that the live output wouldn't: the enable fields core lifts
     * for it and where the record's content comes from in the workspace.
     *
     * @return array{hidden: bool, starttime: string|null, endtime: string|null, versionState: string}
     */
    private function previewState(string $table, array $row): array
    {
        $enableColumns = $GLOBALS['TCA'][$table]['ctrl']['enablecolumns'] ?? [];
        $time = function (string $key) use ($table, $row, $enableColumns): ?string {
            $column = $enableColumns[$key] ?? null;
            return \is_string($column)
                ? $this->dateTimeValueFormatter->format($row[$column] ?? null, $GLOBALS['TCA'][$table]['columns'][$column]['config']['dbType'] ?? null)
                : null;
        };
        $hiddenColumn = $enableColumns['disabled'] ?? null;

        return [
            'hidden'       => \is_string($hiddenColumn) && (bool)($row[$hiddenColumn] ?? false),
            'starttime'    => $time('starttime'),
            'endtime'      => $time('endtime'),
            'versionState' => (int)($row['t3ver_wsid'] ?? 0) === 0 ? 'live' : match (VersionState::tryFrom((int)($row['t3ver_state'] ?? 0))) {
                VersionState::NEW_PLACEHOLDER => 'new',
                VersionState::MOVE_POINTER => 'moved',
                default => 'changed',
            },
        ];
    }

    public function serializeCollection(
        array $rows,
        ApiDefinition $config,
        string $baseUrl,
        array $fields = [],
        array $preloaded = [],
        string $operation = '',
    ): array {
        // Saved and restored so a prepared batch cannot outlive its collection:
        // this serializer is a shared service, and a later single-record
        // serialize() must fall back to an unprepared processor.
        $outer = $this->preparedProcessors;

        try {
            $this->preparedProcessors = [];
            $this->prepareProcessors($rows, $config, $fields, $operation);

            return array_map(
                fn (array $row) => $this->serialize($row, $config, $baseUrl, $fields, $preloaded, -1, [], $operation),
                $rows,
            );
        } finally {
            $this->preparedProcessors = $outer;
        }
    }

    /**
     * Give every PreloadingProcessorInterface the whole page before serialization
     * starts, so a processor doing its own lookup can batch it instead of paying
     * per row.
     *
     * Only processors that will actually run are prepared: a column hidden by
     * groups, dropped by a sparse fieldset, or serialized through the file branch
     * never reaches process(), and must not cause a preload query either.
     *
     * @param array<int, array<string, mixed>> $rows
     */
    private function prepareProcessors(array $rows, ApiDefinition $config, array $fields, string $operation): void
    {
        if ($rows === []) {
            return;
        }

        $definitions  = $config->columnMap() + $config->virtualProperties;
        $schema       = $this->getSchema($config->table);
        $prepared     = [];
        $preparedUids = [];
        foreach ($rows as $row) {
            $preparedUids[(int)$row['uid']] = true;
        }

        foreach ($definitions as $name => $definition) {
            $processorClass = $definition->processor;

            if ($processorClass === null || isset($prepared[$processorClass])) {
                continue;
            }
            if ($config->isExplicitMode && !$definition->isReadable($operation)) {
                continue;
            }
            if ($fields !== [] && !\in_array($name, $fields, true)) {
                continue;
            }

            // FileFieldSerializer owns type=file columns, and a virtual property
            // sourcing one goes the same way, so the column processor never runs.
            $sourceColumn = $definition->column ?? $name;
            if ($schema->hasField($sourceColumn) && $schema->getField($sourceColumn) instanceof FileFieldType) {
                continue;
            }
            if (!is_a($processorClass, PreloadingProcessorInterface::class, true)
                || !is_a($processorClass, ColumnProcessorInterface::class, true)
            ) {
                continue;
            }

            $prepared[$processorClass] = true;
            $instance = $this->processorGuard->instantiate($processorClass, $config->table, (string)$name, 0);
            if (!$instance instanceof PreloadingProcessorInterface) {
                continue;
            }

            $processor = $this->processorGuard->run(
                static function () use ($instance, $rows, $config): ColumnProcessorInterface {
                    /** @var ColumnProcessorInterface&PreloadingProcessorInterface $instance */
                    $instance->prepare($rows, $config);

                    return $instance;
                },
                $processorClass,
                $config->table,
                (string)$name,
                0,
            );
            if (!$processor instanceof ColumnProcessorInterface) {
                continue;
            }

            // Scope the instance to this exact API definition and the rows passed
            // to prepare(). A same-table embedded record outside the page must use
            // a cold processor rather than read an unrelated prepared batch.
            $this->preparedProcessors[spl_object_id($config)][$processorClass] = [
                'processor' => $processor,
                'uids'      => $preparedUids,
            ];
        }
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private function applyColumnProcessor(
        mixed $value,
        ColumnDefinition $columnDef,
        array $serializedRow,
        array $rawRow,
        ApiDefinition $apiConfig,
        string $column,
        int $uid,
        array $preloaded,
    ): mixed {
        if ($columnDef->processor === null) {
            return $value;
        }

        /** @var class-string<ColumnProcessorInterface> $processorClass */
        $processorClass = $columnDef->processor;
        $prepared = $this->preparedProcessors[spl_object_id($apiConfig)][$processorClass] ?? null;

        $processor = $prepared !== null && isset($prepared['uids'][$uid])
            ? $prepared['processor']
            : $this->processorGuard->instantiate($processorClass, $apiConfig->table, $column, $uid);
        if (!$processor instanceof ColumnProcessorInterface) {
            return null;
        }

        return $this->processorGuard->run(
            static fn () => $processor->process($value, $columnDef, ['serializedRow' => $serializedRow, 'rawRow' => $rawRow, 'request' => $preloaded['__request'] ?? null, 'table' => $apiConfig->table, 'column' => $column]),
            $processorClass,
            $apiConfig->table,
            $column,
            $uid,
        );
    }

    /**
     * Processor for columns without one: link columns and rich text hold typolinks
     * that only resolve server-side.
     *
     * @param array<string, mixed> $fieldConfiguration TCA config of the column in the record's type
     * @return class-string<ColumnProcessorInterface>|null
     */
    private static function defaultProcessorFor(array $fieldConfiguration): ?string
    {
        return match (true) {
            ($fieldConfiguration['type'] ?? '') === 'link' => TypoLinkProcessor::class,
            ($fieldConfiguration['type'] ?? '') === 'text' && (bool)($fieldConfiguration['enableRichtext'] ?? false) => RichTextProcessor::class,
            default => null,
        };
    }

    /** Returns the TcaSchema for a table, cached to avoid repeated factory calls per collection row. */
    private function getSchema(string $table): TcaSchema
    {
        return $this->schemaCache[$table] ??= $this->schemaFactory->get($table);
    }

    /**
     * Decode a JSON string from the database into a PHP array/value.
     * Returns null for null or empty input, falls back to the raw string on invalid JSON.
     */
    private function decodeJsonValue(mixed $value): mixed
    {
        // An empty column, e.g. an image without crop settings, is null rather than "".
        if ($value === null || $value === '') {
            return null;
        }

        if (!\is_string($value)) {
            return $value;
        }

        $decoded = json_decode($value, true, 512);

        if (json_last_error() !== JSON_ERROR_NONE) {
            return $value;
        }

        return $decoded;
    }

    /**
     * Decode FlexForm XML into an associative array.
     * Returns null for empty input, original if invalid
     */
    private function decodeFlexFormValue(mixed $value): array|string|null
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (!\is_string($value)) {
            return null;
        }

        $decoded = GeneralUtility::xml2array($value);

        if (!\is_array($decoded)) {
            return $value;
        }

        return $decoded;
    }
}
