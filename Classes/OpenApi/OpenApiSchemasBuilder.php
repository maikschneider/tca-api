<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApi\OpenApi;

use MaikSchneider\TcaApi\Configuration\ApiDefinition;
use MaikSchneider\TcaApi\Configuration\ColumnDefinition;
use MaikSchneider\TcaApi\Loader\TcaValidatorDeriver;
use MaikSchneider\TcaApi\Registry\ApiRegistry;
use MaikSchneider\TcaApi\Serializer\Processing\RichTextProcessor;
use MaikSchneider\TcaApi\Serializer\Processing\RouteEnhancerProcessor;
use MaikSchneider\TcaApi\Serializer\Processing\TypoLinkProcessor;
use MaikSchneider\TcaApi\Serializer\RelationSerializer;
use MaikSchneider\TcaApi\Serializer\ResourceSerializer;
use MaikSchneider\TcaApi\Tca\GroupAllowedResolver;
use MaikSchneider\TcaApi\Tca\RecordTypeFields;
use MaikSchneider\TcaApi\Tca\RelationCardinality;
use MaikSchneider\TcaApi\Tca\SqlColumnTypes;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Core\Utility\MathUtility;

final readonly class OpenApiSchemasBuilder
{
    private const PREVIEW_STATE_SCHEMA = 'PreviewState';

    public function __construct(
        private SqlColumnTypes $sqlColumnTypes,
    ) {
    }

    /**
     * @param ApiDefinition[] $resources    the resources the spec documents
     * @param ApiDefinition[] $allResources every registered resource; one the site doesn't serve is still
     *                                      embedded with its own columns, as ApiRegistry::getRelated() resolves it
     */
    public function build(array $resources, array $allResources = []): array
    {
        $schemas = [
            'RelationStub' => [
                'type' => 'object',
                'properties' => [
                    '@id'   => ['type' => 'string'],
                    '@type' => ['type' => 'string'],
                    'uid'   => ['type' => 'integer'],
                ],
                'required' => ['@id', '@type', 'uid'],
            ],
            // What FileProcessor writes, plus the fields ImageProcessor adds: alternative and
            // copyright, and either width/height (with a cropVariant) or cropVariants.
            'FileObject' => [
                'type' => 'object',
                'properties' => [
                    'uid'       => ['type' => 'integer'],
                    'name'      => ['type' => 'string'],
                    'extension' => ['type' => 'string'],
                    // null for a file in a non-public storage
                    'publicUrl' => ['oneOf' => [['type' => 'string'], ['type' => 'null']]],
                    'mimeType'  => ['type' => 'string'],
                    'fileSize'  => ['type' => 'integer'],
                    'metadata'  => [
                        'type' => 'object',
                        'properties' => [
                            'title'       => ['oneOf' => [['type' => 'string'], ['type' => 'null']]],
                            'alternative' => ['oneOf' => [['type' => 'string'], ['type' => 'null']]],
                            'description' => ['oneOf' => [['type' => 'string'], ['type' => 'null']]],
                            'copyright'   => ['oneOf' => [['type' => 'string'], ['type' => 'null']]],
                        ],
                    ],
                    'width'        => ['type' => 'integer'],
                    'height'       => ['type' => 'integer'],
                    'cropVariants' => [
                        'type' => 'object',
                        'additionalProperties' => [
                            'type' => 'object',
                            'properties' => [
                                'publicUrl' => ['type' => 'string'],
                                'width'     => ['type' => 'integer'],
                                'height'    => ['type' => 'integer'],
                            ],
                        ],
                    ],
                ],
            ],
            'HydraError' => [
                'type' => 'object',
                'properties' => [
                    '@context' => ['type' => 'string', 'example' => 'http://www.w3.org/ns/hydra/context.jsonld'],
                    '@type' => ['type' => 'string', 'example' => 'hydra:Error'],
                    'hydra:title' => ['type' => 'string'],
                    'hydra:description' => ['type' => 'string'],
                ],
                'required' => ['@type', 'hydra:title', 'hydra:description'],
            ],
            'ValidationError' => [
                'type' => 'object',
                'properties' => [
                    '@context' => ['type' => 'string', 'example' => 'http://www.w3.org/ns/hydra/context.jsonld'],
                    '@type' => ['type' => 'string', 'example' => 'hydra:Error'],
                    'hydra:title' => ['type' => 'string', 'example' => 'Validation Failed'],
                    'hydra:description' => ['type' => 'string'],
                    'violations' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'propertyPath' => ['type' => 'string'],
                                'message' => ['type' => 'string'],
                                'code' => ['type' => 'string'],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        // Relations resolve among the documented resources first, then among blocked ones without item endpoint.
        $blocked = [];
        foreach ($allResources as $resource) {
            if (!\in_array($resource, $resources, true)) {
                $blocked[] = $resource->withoutItemEndpoint();
            }
        }
        $related = [array_values($resources), $blocked];

        $names = new OpenApiSchemaNames($resources);
        foreach ($resources as $config) {
            $name = $names->of($config);
            $schemas += $config->typeSchemas
                ? $this->buildTypeReadSchemas($config, $resources, $names, $schemas, $related)
                : [$name . 'Read' => $this->withRecordTypeEnum($this->buildReadSchema($config, $related), $config, false)];
            if ($this->hasWriteOperations($config)) {
                $schemas[$name . 'Write'] = $this->withRecordTypeEnum($this->buildWriteSchema($config), $config, true);
            }
            $schemas[$name . 'Collection'] = $this->buildCollectionSchema($name);
            if ($this->hasUploadColumns($config)) {
                $schemas[$name . 'WriteMultipart'] = $this->withRecordTypeEnum($this->buildMultipartWriteSchema($config), $config, true);
            }
        }

        if (array_filter($resources, static fn (ApiDefinition $config): bool => $config->preview) !== []) {
            $schemas[self::PREVIEW_STATE_SCHEMA] = [
                'type' => 'object',
                'description' => 'State of a record in a preview response: what makes it invisible live and whether its content comes from a workspace version.',
                'properties' => [
                    'hidden' => ['type' => 'boolean'],
                    'starttime' => ['oneOf' => [['type' => 'string', 'format' => 'date-time'], ['type' => 'null']]],
                    'endtime' => ['oneOf' => [['type' => 'string', 'format' => 'date-time'], ['type' => 'null']]],
                    'versionState' => ['type' => 'string', 'enum' => ['live', 'new', 'changed', 'moved']],
                ],
                'required' => ['hidden', 'starttime', 'endtime', 'versionState'],
            ];
        }

        return $schemas;
    }

    /**
     * @param list<list<ApiDefinition>> $resources      resources relations resolve among, in tiers, see build()
     * @param int                       $remainingDepth -1 for a resource's own schema, else the embed depth left, as in ResourceSerializer::serialize()
     * @param string|null               $recordType     on a resource with type schemas, the record type to describe; null = all types
     * @param list<string>              $ancestorTables tables of the records this one is embedded in, outermost first
     */
    private function buildReadSchema(ApiDefinition $config, array $resources, int $remainingDepth = -1, ?string $recordType = null, array $ancestorTables = []): array
    {
        $properties = [
            '@type' => ['type' => 'string', 'example' => $config->resourceType],
            '@id' => ['type' => 'string'],
            'uid' => ['type' => 'integer'],
        ];

        foreach ($config->columnMap($recordType) as $column => $columnDef) {
            if ($config->isExplicitMode && (!$columnDef->isReadable() || self::isPasswordColumn($config->table, $column))) {
                continue;
            }
            $tcaConfig = RecordTypeFields::columnDefinition($config->table, $column, $recordType)['config'] ?? null;
            $properties[$column] = $this->buildReadPropertySchema($column, $columnDef, $tcaConfig, $config, $resources, $remainingDepth, $ancestorTables);
        }

        $columnMap = $config->columnMap($recordType);
        foreach ($config->virtualProperties as $vpName => $vpDef) {
            if (($config->isExplicitMode || $vpDef->hasGroups()) && !$vpDef->isReadable()) {
                continue;
            }
            if ($config->typeSchemas && $recordType !== null && $vpDef->column !== null && !isset($columnMap[$vpDef->column])) {
                continue;
            }
            $properties[$vpName] = $this->buildVirtualPropertySchema($vpDef, $config);
        }

        // Only preview responses carry it, so it stays optional.
        if ($config->preview && $remainingDepth < 0) {
            $properties[ResourceSerializer::PREVIEW_STATE] = ['$ref' => '#/components/schemas/' . self::PREVIEW_STATE_SCHEMA];
        }

        return ['type' => 'object', 'properties' => $properties];
    }

    /**
     * A virtual property over a file column is serialized like the column itself,
     * unless a callback, which runs last, replaces the value.
     */
    private function buildVirtualPropertySchema(ColumnDefinition $vpDef, ApiDefinition $config): array
    {
        $sourceConfig = $vpDef->column !== null ? ($GLOBALS['TCA'][$config->table]['columns'][$vpDef->column]['config'] ?? null) : null;
        if ($vpDef->callback === null && \is_array($sourceConfig) && ($sourceConfig['type'] ?? null) === 'file') {
            return $this->buildFilePropertySchema($sourceConfig);
        }
        if ($vpDef->callback === null && $vpDef->type === null) {
            return self::processorSchema($vpDef->processor) ?? $this->buildPropertySchema($vpDef);
        }

        return $this->buildPropertySchema($vpDef);
    }

    /**
     * Output of the extension's own processors: TypoLinkProcessor (also applied to
     * type=link columns without a processor) and RouteEnhancerProcessor send a URL,
     * RichTextProcessor the HTML with resolved links, or null when there is none.
     * Other processors' output is only known to their author.
     */
    private static function processorSchema(?string $processor): ?array
    {
        return \in_array($processor, [TypoLinkProcessor::class, RouteEnhancerProcessor::class, RichTextProcessor::class], true)
            ? ['oneOf' => [['type' => 'string'], ['type' => 'null']]]
            : null;
    }

    /**
     * Read schemas of a resource with type schemas: one per record type, with the
     * type field fixed to that type. A single-type resource's type schema is its
     * Read schema; a multi-type resource's Read schema is a oneOf over the type
     * schemas with a discriminator on the type field.
     *
     * @param ApiDefinition[]       $resources
     * @param array<string, mixed>  $built     component schemas built so far, whose names are taken
     * @param list<list<ApiDefinition>> $related resources relations resolve among, in tiers, see build()
     * @return array<string, array<string, mixed>>
     */
    private function buildTypeReadSchemas(ApiDefinition $config, array $resources, OpenApiSchemaNames $names, array $built, array $related): array
    {
        $field = (string)$config->recordTypeField;
        $recordTypes = $config->recordTypes ?? [];

        $base = $names->of($config);
        $schemas = [];
        $mapping = [];
        // Other resources' Read schemas and the schemas built so far keep their names,
        // e.g. type schemas of another resource.
        $taken = array_fill_keys(array_keys($built), true);
        foreach ($resources as $resource) {
            if ($resource !== $config) {
                $taken[$names->of($resource) . 'Read'] = true;
            }
        }
        $suffixes = [];
        foreach ($recordTypes as $recordType) {
            $schema = $this->buildReadSchema($config, $related, -1, $recordType);
            $schema['properties'][$field] = self::recordTypeEnum($schema['properties'][$field] ?? ['type' => 'string'], [$recordType]);
            $schema['required'] = [$field];

            $name = $base . 'Read';
            if (\count($recordTypes) > 1) {
                $suffix = self::uniqueRecordTypeSchemaSuffix($recordType, $suffixes);
                for ($counter = 2, $unique = $suffix; isset($taken[$base . $unique . 'Read']); $counter++) {
                    $unique = $suffix . $counter;
                }
                $suffixes[$unique] = true;
                $name = $base . $unique . 'Read';
            }
            $taken[$name] = true;
            $schemas[$name] = $schema;
            $mapping[$recordType] = '#/components/schemas/' . $name;
        }

        if (\count($recordTypes) > 1) {
            $schemas[$base . 'Read'] = [
                'oneOf' => array_map(static fn (string $ref): array => ['$ref' => $ref], array_values($mapping)),
                'discriminator' => ['propertyName' => $field, 'mapping' => (object)$mapping],
            ];
        }

        return $schemas;
    }

    /**
     * 'textmedia' → 'Textmedia', 'menu_pages' → 'MenuPages', '254' → '254'. Types
     * that differ only in separators get a counter: 'foo_bar' → 'FooBar',
     * 'foo-bar' → 'FooBar2'.
     *
     * @param array<string, true> $used suffixes taken so far, updated in place
     */
    private static function uniqueRecordTypeSchemaSuffix(string $recordType, array &$used): string
    {
        $parts = preg_split('/[^A-Za-z0-9]+/', $recordType, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $base = implode('', array_map('ucfirst', $parts));

        $suffix = $base;
        for ($counter = 2; isset($used[$suffix]); $counter++) {
            $suffix = $base . $counter;
        }
        $used[$suffix] = true;

        return $suffix;
    }

    /**
     * @param list<list<ApiDefinition>> $resources
     * @param list<string>              $ancestorTables
     */
    private function buildReadPropertySchema(string $column, ColumnDefinition $columnDef, ?array $tcaConfig, ApiDefinition $config, array $resources, int $remainingDepth = -1, array $ancestorTables = []): array
    {
        // A column callback runs after everything else and replaces the value.
        if ($columnDef->callback !== null) {
            return $this->buildPropertySchema($columnDef);
        }

        if ($tcaConfig !== null) {
            $tcaType = $tcaConfig['type'] ?? '';

            if ($tcaType === 'file') {
                return $this->buildFilePropertySchema($tcaConfig);
            }
            if ($this->isHasManyField($tcaType, $tcaConfig)) {
                $related = $this->relatedRecordSchema($tcaConfig, $columnDef, $config, $resources, $remainingDepth, $ancestorTables, false);
                return $related !== null
                    ? ['type' => 'array', 'items' => $related]
                    : $this->buildHasManySchema($columnDef, $this->referenceSchema($tcaConfig, $columnDef, $config, $resources));
            }
            if ($this->isHasOneField($tcaType, $tcaConfig)) {
                $related = $this->relatedRecordSchema($tcaConfig, $columnDef, $config, $resources, $remainingDepth, $ancestorTables, true);
                return $related !== null
                    ? ['oneOf' => [$related, ['type' => 'null']]]
                    : $this->buildHasOneSchema($columnDef, $this->referenceSchema($tcaConfig, $columnDef, $config, $resources));
            }
            $processorSchema = $columnDef->type === null ? self::processorSchema($columnDef->processor) : null;
            if ($processorSchema !== null) {
                return $processorSchema;
            }
            // A declared type wins, and any other processor's output is only known to its author.
            if ($columnDef->type === null && $columnDef->processor === null) {
                $valueSchema = ColumnValueSchema::forTcaConfig($tcaConfig, $this->sqlColumnTypes->schema($config->table, $column));
                if ($valueSchema !== null) {
                    return $valueSchema;
                }
            }
        }

        return $this->buildPropertySchema($columnDef);
    }

    /**
     * Restricts the type field of a record-type scoped resource to its allowed types.
     *
     * Write schemas always carry the field, because create accepts and checks it
     * even when the column is not writable otherwise. The schema is shared by
     * create and update, so the create-only requirement of a multi-type resource
     * is added by the create operation instead.
     */
    private function withRecordTypeEnum(array $schema, ApiDefinition $config, bool $isWrite): array
    {
        if (!$config->isRecordTypeScoped()) {
            return $schema;
        }

        $field      = $config->recordTypeField;
        $properties = \is_array($schema['properties']) ? $schema['properties'] : [];
        if (!isset($properties[$field]) && !$isWrite) {
            return $schema;
        }

        $properties[$field] = self::recordTypeEnum($properties[$field] ?? ['type' => 'string'], $config->recordTypes);
        $schema['properties'] = $properties;

        return $schema;
    }

    /**
     * The type field restricted to record types. A nullable column is a oneOf with
     * null; the type field always holds a type, so its non-null branch is used.
     *
     * @param array<int, string> $recordTypes
     */
    private static function recordTypeEnum(array $property, array $recordTypes): array
    {
        foreach ($property['oneOf'] ?? [] as $branch) {
            if (($branch['type'] ?? null) !== 'null') {
                $property = $branch;
                break;
            }
        }
        $property['enum'] = ($property['type'] ?? null) === 'integer'
            ? array_map('intval', $recordTypes)
            : array_values($recordTypes);

        return $property;
    }

    private function buildPropertySchema(ColumnDefinition $columnDef): array
    {
        $type = $this->columnTypeToJsonType($columnDef->type ?? '');
        return ['type' => $type];
    }

    private function columnTypeToJsonType(string $type): string
    {
        return match (strtolower($type)) {
            'integer', 'int' => 'integer',
            'boolean', 'bool' => 'boolean',
            'number', 'float', 'double' => 'number',
            default => 'string',
        };
    }

    private function buildHasOneSchema(ColumnDefinition $columnDef, array $referenceSchema): array
    {
        if ($columnDef->embed && $columnDef->resourceType !== null) {
            return ['oneOf' => [['$ref' => '#/components/schemas/' . $columnDef->resourceType . 'Read'], ['type' => 'null']]];
        }
        return ['oneOf' => [$referenceSchema, ['type' => 'null']]];
    }

    private function buildHasManySchema(ColumnDefinition $columnDef, array $referenceSchema): array
    {
        if ($columnDef->embed && $columnDef->resourceType !== null) {
            return ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/' . $columnDef->resourceType . 'Read']];
        }
        return ['type' => 'array', 'items' => $referenceSchema];
    }

    /**
     * Schema of one related record with the embed depth the serializer applies:
     * a reference once the depth is used up, and for a record embedded with
     * "embed.columns" the related resource's read schema cut down to those
     * columns. A group over several tables gets polymorphicItemSchema(), other
     * relations without a single related table null.
     *
     * An embedded record is cut short to a reference only when it is already on the
     * embed path (RelationSerializer's $visited, keyed by table and uid), so the
     * reference is allowed only when the related table is on the path: the
     * ancestors for a to-one relation, the ancestors and this record for a to-many
     * one. Categories embedded in an article are always objects; a parent article
     * embedded in an article may be a reference.
     *
     * The related resource decides as well (RelationSerializer::mayEmbed()): a
     * resource that is not PUBLIC for list or show renders references there, and
     * one scoped to pages or record types references the records outside them.
     *
     * @param list<list<ApiDefinition>> $resources
     * @param list<string>              $ancestorTables
     */
    private function relatedRecordSchema(array $tcaConfig, ColumnDefinition $columnDef, ApiDefinition $config, array $resources, int $remainingDepth, array $ancestorTables, bool $hasOne): ?array
    {
        $table = $this->relatedTable($tcaConfig);
        if ($table === null) {
            $tables = (new GroupAllowedResolver())->resolvePolymorphicTables($tcaConfig);
            return $tables !== []
                ? $this->polymorphicItemSchema($tables, $columnDef, $config, $resources, $remainingDepth, $ancestorTables)
                : null;
        }

        $depth = $remainingDepth >= 0 ? $remainingDepth : $columnDef->embedDepth();
        if ($depth <= 0) {
            return $this->referenceSchema($tcaConfig, $columnDef, $config, $resources);
        }

        $embedPath  = [...$ancestorTables, $config->table];
        $registered = $this->relatedConfig($table, $columnDef->resourceName, $config, $resources);
        [$embedded, $referenced] = $this->embeddedRecordSchema(
            $table,
            $registered,
            $registered ?? RelationSerializer::buildDefaultConfig($table, $columnDef),
            $columnDef,
            $resources,
            $depth,
            $embedPath,
            $hasOne ? $ancestorTables : $embedPath,
        );
        if ($embedded === null) {
            return $this->referenceSchema($tcaConfig, $columnDef, $config, $resources);
        }

        return $referenced
            ? ['oneOf' => [$embedded, $this->referenceSchema($tcaConfig, $columnDef, $config, $resources)]]
            : $embedded;
    }

    /**
     * The embedded record of a related table, and whether a reference may render
     * in its place; null if its records never embed.
     *
     * @param ApiDefinition|null        $registered the related table's resource, see relatedConfig()
     * @param ApiDefinition             $related    the resource the record is serialized with
     * @param list<list<ApiDefinition>> $resources
     * @param list<string>              $embedPath  tables of the records the related one is embedded in
     * @param list<string>              $cyclePath  tables whose records are cut short to a reference
     * @return array{array<string, mixed>|null, bool}
     */
    private function embeddedRecordSchema(string $table, ?ApiDefinition $registered, ApiDefinition $related, ColumnDefinition $columnDef, array $resources, int $depth, array $embedPath, array $cyclePath): array
    {
        $embedsList = RelationSerializer::embedsResource($registered, $columnDef, 'list');
        $embedsShow = RelationSerializer::embedsResource($registered, $columnDef, 'show');
        if (!$embedsList && !$embedsShow) {
            return [null, true];
        }

        $readSchema = $this->buildReadSchema($related, $resources, $depth - 1, null, $embedPath);
        $properties = $columnDef->embedColumns() === []
            ? $readSchema['properties']
            : array_intersect_key(
                $readSchema['properties'],
                array_flip(['@type', '@id', 'uid', ...$columnDef->embedColumns()]),
            );
        if (!$related->isAddressable()) {
            unset($properties['@id']);
        }

        $alwaysEmbedded = $embedsList && $embedsShow && ($registered === null || !RelationSerializer::isScoped($registered));

        return [['type' => 'object', 'properties' => $properties], !$alwaysEmbedded || \in_array($table, $cyclePath, true)];
    }

    /**
     * Item of a group over several tables, as GroupFieldSerializer renders it: per
     * target table the IRI, or a node naming the type where the target has no item
     * endpoint, and the embedded record where it embeds. Targets resolve as there,
     * without the column's resourceName. Records are told apart by "@type".
     *
     * @param list<string>              $tables
     * @param list<list<ApiDefinition>> $resources
     * @param list<string>              $ancestorTables
     */
    private function polymorphicItemSchema(array $tables, ColumnDefinition $columnDef, ApiDefinition $config, array $resources, int $remainingDepth, array $ancestorTables): array
    {
        $depth     = $remainingDepth >= 0 ? $remainingDepth : $columnDef->embedDepth();
        $embedPath = [...$ancestorTables, $config->table];

        $iris = $nodes = [];
        foreach ($tables as $table) {
            $registered = $this->relatedConfig($table, null, $config, $resources);
            $type       = ['type' => 'string', 'enum' => [$registered->resourceType ?? RelationSerializer::defaultResourceType($table)]];

            [$embedded, $referenced] = $depth > 0
                ? $this->embeddedRecordSchema($table, $registered, $registered ?? RelationSerializer::buildDefaultConfig($table), $columnDef, $resources, $depth, $embedPath, $embedPath)
                : [null, true];
            if ($embedded !== null) {
                $embedded['properties']['@type'] = $type;
                $nodes[] = $embedded + ['required' => ['@type', 'uid']];
            }
            if (!$referenced) {
                continue;
            }
            if ($registered?->isAddressable() === true) {
                $iris[] = self::iriSchema($registered);
            } elseif ($embedded === null) {
                // An embedded record's schema admits this node already.
                $nodes[] = ['type' => 'object', 'properties' => ['@type' => $type, 'uid' => ['type' => 'integer']], 'required' => ['@type', 'uid']];
            }
        }

        $nodes = self::groupByType($nodes);
        if (\count($nodes) > 1) {
            $nodes = [['oneOf' => $nodes, 'discriminator' => ['propertyName' => '@type']]];
        }
        $branches = [...$iris, ...$nodes];

        return \count($branches) === 1 ? $branches[0] : ['oneOf' => $branches];
    }

    /**
     * One schema per "@type": targets may share a resourceType, and their records
     * cannot be told apart then, so their schemas combine with anyOf.
     *
     * @param list<array<string, mixed>> $nodes
     * @return list<array<string, mixed>>
     */
    private static function groupByType(array $nodes): array
    {
        $byType = [];
        foreach ($nodes as $node) {
            $byType[$node['properties']['@type']['enum'][0]][] = $node;
        }

        return array_values(array_map(static function (array $schemas): array {
            $unique = [];
            foreach ($schemas as $schema) {
                if (!\in_array($schema, $unique, true)) {
                    $unique[] = $schema;
                }
            }
            return \count($unique) === 1 ? $unique[0] : ['anyOf' => $unique];
        }, $byType));
    }

    /**
     * Schema of a related record rendered without embedding, mirroring
     * RelationSerializer::reference(): an IRI when the related resource has an
     * item endpoint, its uid otherwise. Polymorphic groups can hold either, with
     * the uid wrapped in a node naming its type.
     *
     * @param list<list<ApiDefinition>> $resources
     */
    private function referenceSchema(array $tcaConfig, ColumnDefinition $columnDef, ApiDefinition $config, array $resources): array
    {
        $iri = ['type' => 'string', 'format' => 'iri-reference'];

        $table = $this->relatedTable($tcaConfig);
        if ($table === null) {
            return ['oneOf' => [$iri, [
                'type'       => 'object',
                'properties' => ['@type' => ['type' => 'string'], 'uid' => ['type' => 'integer']],
                'required'   => ['@type', 'uid'],
            ]]];
        }

        $related = $this->relatedConfig($table, $columnDef->resourceName, $config, $resources);
        if ($related?->isAddressable() !== true) {
            return ['type' => 'integer'];
        }

        return self::iriSchema($related);
    }

    /**
     * IRI of a record of an addressable resource. It names the target, for generators
     * (x-resource) and validators (pattern); the pattern matches the end of the IRI,
     * whatever API or language prefix precedes it.
     */
    private static function iriSchema(ApiDefinition $related): array
    {
        return [
            'type'       => 'string',
            'format'     => 'iri-reference',
            'pattern'    => '/' . self::escapeRegex($related->resourceName) . '/[0-9]+$',
            'x-resource' => $related->resourceName,
        ];
    }

    /** Escapes for an ECMA-262 pattern; "-" stays as is, since an escaped "-" is invalid in unicode mode. */
    private static function escapeRegex(string $value): string
    {
        return (string)preg_replace('/[.\\\\+*?^$()[\\]{}|\/]/', '\\\\$0', $value);
    }

    /** The single table a relation column points to, or null for a polymorphic group. */
    private function relatedTable(array $tcaConfig): ?string
    {
        $tcaType = $tcaConfig['type'] ?? '';

        if ($tcaType === 'group') {
            $allowed = GeneralUtility::trimExplode(',', (string)($tcaConfig['allowed'] ?? ''), true);
            return \count($allowed) === 1 && $allowed[0] !== '*' ? $allowed[0] : null;
        }

        return $tcaConfig['foreign_table'] ?? ($tcaType === 'category' ? 'sys_category' : null);
    }

    /**
     * Same resolution as ApiRegistry::getRelated(), over the resources this spec documents.
     *
     * @param string|null               $resourceName the relation's explicit resource, if any
     * @param list<list<ApiDefinition>> $resources
     */
    private function relatedConfig(string $table, ?string $resourceName, ApiDefinition $config, array $resources): ?ApiDefinition
    {
        if ($resourceName !== null) {
            foreach (array_merge(...$resources) as $resource) {
                if ($resource->resourceName === $resourceName) {
                    return $resource;
                }
            }
            return null;
        }

        if ($table === $config->table) {
            return ApiRegistry::pickRelated([$config]);
        }

        return ApiRegistry::pickRelated(...array_map(
            static fn (array $tier): array => array_values(array_filter(
                $tier,
                static fn (ApiDefinition $resource): bool => $resource->table === $table,
            )),
            $resources,
        ));
    }

    /**
     * Schema for a type=file TCA column.
     * Single-file (maxitems=1): nullable FileObject. Multi-file: array of FileObjects.
     */
    private function buildFilePropertySchema(array $tcaConfig): array
    {
        $isSingleFile = ($tcaConfig['maxitems'] ?? 0) === 1;
        $fileObjectRef = ['$ref' => '#/components/schemas/FileObject'];

        if ($isSingleFile) {
            return ['oneOf' => [$fileObjectRef, ['type' => 'null']]];
        }

        return ['type' => 'array', 'items' => $fileObjectRef];
    }

    private function isHasOneField(string $tcaType, array $tcaConfig): bool
    {
        return $this->isRelationField($tcaType, $tcaConfig) && RelationCardinality::isHasOne($tcaConfig);
    }

    private function isHasManyField(string $tcaType, array $tcaConfig): bool
    {
        return $this->isRelationField($tcaType, $tcaConfig) && !RelationCardinality::isHasOne($tcaConfig);
    }

    /** A column the serializer renders through RelationSerializer. */
    private function isRelationField(string $tcaType, array $tcaConfig): bool
    {
        return \in_array($tcaType, ['inline', 'category', 'group'], true)
            || ($tcaType === 'select' && isset($tcaConfig['foreign_table']));
    }

    private function hasWriteOperations(ApiDefinition $config): bool
    {
        return $config->hasOperation('create') || $config->hasOperation('update');
    }

    private function buildWriteSchema(ApiDefinition $config): array
    {
        $properties = [];
        $required = [];

        if (!$config->isExplicitMode) {
            $writeType = $config->typeSchemas ? $config->fixedRecordType() : null;
            foreach (array_keys($config->columnMap($writeType)) as $column) {
                $columnDef = $this->resolveDefaultModeColumn($config, $column, $writeType);

                $propSchema = $this->buildPropertySchema($columnDef);
                $propSchema = array_merge($propSchema, $this->mapValidators($columnDef->validators));
                $properties[$column] = $this->withSelectEnum($propSchema, $columnDef, RecordTypeFields::columnDefinition($config->table, $column, $writeType)['config'] ?? []);

                if ($columnDef->required) {
                    $required[] = $column;
                }
            }
        } else {
            foreach ($config->columns as $column => $columnDef) {
                if (!$columnDef->isWritable()) {
                    continue;
                }
                if (self::isPasswordColumn($config->table, $column)) {
                    continue;
                }

                $propSchema = $this->buildPropertySchema($columnDef);
                $propSchema = array_merge($propSchema, $this->mapValidators($columnDef->validators));
                $properties[$column] = $this->withSelectEnum($propSchema, $columnDef, RecordTypeFields::columnDefinition($config->table, $column)['config'] ?? []);

                if ($columnDef->required) {
                    $required[] = $column;
                }
            }
        }

        $schema = ['type' => 'object', 'properties' => $properties === [] ? new \stdClass() : $properties];
        if ($required !== []) {
            $schema['required'] = $required;
        }

        return $schema;
    }

    /**
     * Resolve the ColumnDefinition for an exposable TCA column in default mode.
     *
     * When the column is declared in the resource config, return it as-is (its
     * validators were already gap-filled at boot by {@see TcaValidatorDeriver}).
     * When the column is undeclared, synthesise an ephemeral definition carrying
     * the TCA-derived validators and required flag — mirroring the runtime
     * validation performed by FieldValidator without polluting $config->columns.
     */
    private function resolveDefaultModeColumn(ApiDefinition $config, string $column, ?string $recordType = null): ColumnDefinition
    {
        $declared = $config->columns[$column] ?? null;
        if ($declared !== null) {
            if ($recordType !== null) {
                return $config->columnMap($recordType)[$column] ?? $declared;
            }
            return $declared;
        }

        return new ColumnDefinition(
            groups:     null,
            required:   TcaValidatorDeriver::isTcaColumnRequired($config->table, $column, $recordType),
            validators: TcaValidatorDeriver::deriveValidatorsForColumn($config->table, $column, $recordType),
        );
    }

    private function mapValidators(array $validators): array
    {
        $constraints = [];

        foreach ($validators as $validator) {
            switch ($validator['type'] ?? '') {
                case 'maxLength':
                    $constraints['maxLength'] = (int)$validator['max'];
                    break;
                case 'minLength':
                    $constraints['minLength'] = (int)$validator['min'];
                    break;
                case 'regex':
                    $pattern = $this->stripPhpRegexDelimiters((string)($validator['pattern'] ?? ''));
                    if ($pattern !== '') {
                        $constraints['pattern'] = $pattern;
                    }
                    break;
                case 'minValue':
                    $constraints['minimum'] = $validator['min'];
                    break;
                case 'maxValue':
                    $constraints['maximum'] = $validator['max'];
                    break;
                case 'minItems':
                    $constraints['minItems'] = (int)$validator['min'];
                    break;
                case 'maxItems':
                    $constraints['maxItems'] = (int)$validator['max'];
                    break;
            }
        }

        return $constraints;
    }

    /**
     * The values a single-value select accepts without a foreign table: its items
     * and the empty value. A multi-value select also takes lists and comma-separated
     * strings, and a foreign_table select any existing uid, so neither gets an enum,
     * nor does a column declared as number or boolean.
     *
     * @param array<string, mixed> $tcaConfig
     */
    private function withSelectEnum(array $propSchema, ColumnDefinition $columnDef, array $tcaConfig): array
    {
        $isMultiValue = ($tcaConfig['type'] ?? null) === 'select'
            && (($tcaConfig['renderType'] ?? '') !== 'selectSingle' || (int)($tcaConfig['maxitems'] ?? 1) > 1);
        foreach ($columnDef->validators as $validator) {
            if (($validator['type'] ?? '') !== 'selectItems' || isset($validator['foreignTable']) || $isMultiValue) {
                continue;
            }
            $values = array_map(strval(...), $validator['values']);
            if (($propSchema['type'] ?? null) === 'integer') {
                $values = array_values(array_filter($values, static fn (string $value): bool => $value !== ''));
                if (array_filter($values, static fn (string $value): bool => !MathUtility::canBeInterpretedAsInteger($value)) !== []) {
                    return $propSchema;
                }
                $propSchema['enum'] = array_map(intval(...), $values);
            } elseif (($propSchema['type'] ?? null) === 'string') {
                $propSchema['enum'] = \in_array('', $values, true) ? $values : [...$values, ''];
            }
        }

        return $propSchema;
    }

    private function stripPhpRegexDelimiters(string $phpPattern): string
    {
        if ($phpPattern === '') {
            return '';
        }

        $delimiter = $phpPattern[0];
        $closing = match ($delimiter) {
            '(' => ')',
            '[' => ']',
            '{' => '}',
            '<' => '>',
            default => $delimiter,
        };

        $lastDelimiter = strrpos($phpPattern, $closing);
        if ($lastDelimiter === false || $lastDelimiter === 0) {
            return $phpPattern;
        }

        return substr($phpPattern, 1, $lastDelimiter - 1);
    }

    private function buildCollectionSchema(string $schemaName): array
    {
        return [
            'type' => 'object',
            'properties' => [
                '@context' => ['type' => 'string'],
                '@type' => ['type' => 'string', 'example' => 'hydra:Collection'],
                '@id' => ['type' => 'string'],
                'hydra:totalItems' => ['type' => 'integer'],
                'hydra:member' => [
                    'type' => 'array',
                    'items' => ['$ref' => '#/components/schemas/' . $schemaName . 'Read'],
                ],
                'hydra:view' => [
                    'type' => 'object',
                    'properties' => [
                        '@type' => ['type' => 'string'],
                        'hydra:first' => ['type' => 'string'],
                        'hydra:last' => ['type' => 'string'],
                        // null on the first and the last page
                        'hydra:previous' => ['oneOf' => [['type' => 'string'], ['type' => 'null']]],
                        'hydra:next' => ['oneOf' => [['type' => 'string'], ['type' => 'null']]],
                    ],
                ],
                // Only present when the resource has public filters or orderings.
                'hydra:search' => [
                    'type' => 'object',
                    'properties' => [
                        '@type' => ['type' => 'string', 'example' => 'hydra:IriTemplate'],
                        'hydra:template' => ['type' => 'string'],
                        'hydra:variableRepresentation' => ['type' => 'string', 'example' => 'BasicRepresentation'],
                        'hydra:mapping' => [
                            'type' => 'array',
                            'items' => [
                                'type' => 'object',
                                'properties' => [
                                    '@type' => ['type' => 'string', 'example' => 'IriTemplateMapping'],
                                    'variable' => ['type' => 'string'],
                                    'property' => ['type' => 'string'],
                                    'required' => ['type' => 'boolean'],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];
    }

    private function hasUploadColumns(ApiDefinition $config, string $operation = ''): bool
    {
        foreach ($config->columns as $columnDef) {
            if ($columnDef->upload === null) {
                continue;
            }
            if ($operation === '' || $columnDef->isWritable($operation)) {
                return true;
            }
        }

        return false;
    }

    private function buildMultipartWriteSchema(ApiDefinition $config): array
    {
        $properties = [];
        $required = [];

        if (!$config->isExplicitMode) {
            $writeType = $config->typeSchemas ? $config->fixedRecordType() : null;
            foreach (array_keys($config->columnMap($writeType)) as $column) {
                $columnDef = $this->resolveDefaultModeColumn($config, $column, $writeType);
                $properties[$column] = $this->buildMultipartPropertySchema($columnDef, $config->table, $column);
                if ($columnDef->required) {
                    $required[] = $column;
                }
            }
        } else {
            foreach ($config->columns as $column => $columnDef) {
                if (!$columnDef->isWritable()) {
                    continue;
                }
                if (self::isPasswordColumn($config->table, $column)) {
                    continue;
                }
                $properties[$column] = $this->buildMultipartPropertySchema($columnDef, $config->table, $column);
                if ($columnDef->required) {
                    $required[] = $column;
                }
            }
        }

        $schema = ['type' => 'object', 'properties' => $properties === [] ? new \stdClass() : $properties];
        if ($required !== []) {
            $schema['required'] = $required;
        }

        return $schema;
    }

    private static function isPasswordColumn(string $table, string $column): bool
    {
        return ($GLOBALS['TCA'][$table]['columns'][$column]['config']['type'] ?? '') === 'password';
    }

    private function buildMultipartPropertySchema(ColumnDefinition $columnDef, string $table = '', string $column = ''): array
    {
        if ($columnDef->upload !== null) {
            $schema = ['type' => 'string', 'format' => 'binary'];
            $tcaAllowed = ($table !== '' && $column !== '')
                ? ($GLOBALS['TCA'][$table]['columns'][$column]['config']['allowed'] ?? '')
                : '';
            if (\is_string($tcaAllowed) && $tcaAllowed !== '' && $tcaAllowed !== 'common-image-types') {
                $schema['description'] = 'Allowed extensions: ' . $tcaAllowed;
            }
            if ($columnDef->upload->maxSize !== null) {
                $maxMb = round($columnDef->upload->maxSize / 1_048_576, 1);
                $sizeStr = $maxMb >= 1 ? $maxMb . ' MB' : round($columnDef->upload->maxSize / 1_024, 1) . ' KB';
                $schema['description'] = ($schema['description'] ?? '') !== ''
                    ? ($schema['description'] . '; max ' . $sizeStr)
                    : ('Max size: ' . $sizeStr);
            }

            return $schema;
        }

        $propSchema = $this->buildPropertySchema($columnDef);
        return array_merge($propSchema, $this->mapValidators($columnDef->validators));
    }
}
