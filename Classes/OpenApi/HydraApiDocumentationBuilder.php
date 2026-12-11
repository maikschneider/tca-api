<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApi\OpenApi;

use MaikSchneider\TcaApi\Configuration\ApiDefinition;
use MaikSchneider\TcaApi\Configuration\ColumnDefinition;
use MaikSchneider\TcaApi\Dispatcher\RequestContext;
use MaikSchneider\TcaApi\Registry\ApiRegistry;
use MaikSchneider\TcaApi\Serializer\RelationSerializer;
use MaikSchneider\TcaApi\Tca\GroupAllowedResolver;
use MaikSchneider\TcaApi\Tca\RelationCardinality;

final class HydraApiDocumentationBuilder
{
    /** @var array<string, ApiDefinition>|null Maps table name → the resource relations to it resolve to; built from allowed resources. */
    private ?array $relatedByTable = null;

    /** @var list<string>|null Resource names present in the allowed set. */
    private ?array $allowedResourceNames = null;

    public function __construct(private readonly ApiRegistry $apiRegistry)
    {
    }

    public function build(RequestContext $ctx): array
    {
        $resources = $ctx->filterAllowedResources($this->apiRegistry->getAll());
        $this->relatedByTable = $this->buildRelatedByTable($resources);
        $this->allowedResourceNames = array_keys($resources);

        $context = [
            '@vocab' => 'http://www.w3.org/ns/hydra/core#',
            'hydra' => 'http://www.w3.org/ns/hydra/core#',
            'rdf' => 'http://www.w3.org/1999/02/22-rdf-syntax-ns#',
            'rdfs' => 'http://www.w3.org/2000/01/rdf-schema#',
            'owl' => 'http://www.w3.org/2002/07/owl#',
            'schema' => 'http://schema.org/',
            'xsd' => 'http://www.w3.org/2001/XMLSchema#',
            'domain' => ['@id' => 'rdfs:domain', '@type' => '@id'],
            'range' => ['@id' => 'rdfs:range', '@type' => '@id'],
            'subClassOf' => ['@id' => 'rdfs:subClassOf', '@type' => '@id'],
            'expects' => ['@id' => 'expects', '@type' => '@id'],
            'returns' => ['@id' => 'hydra:returns', '@type' => '@id'],
        ];

        $supportedClasses = [$this->buildEntrypointClass($resources, $ctx->docsBase)];
        foreach ($resources as $config) {
            if ($config->isUserInfo()) {
                continue;
            }
            $supportedClasses[] = $this->buildResourceClass($config);
        }

        $title = (string)$ctx->settings->get('tca_api.apiSpecTitle', 'TCA API');
        $description = (string)$ctx->settings->get('tca_api.apiSpecDescription', '');

        $doc = [
            '@context' => $context,
            '@id' => $ctx->prefix . '/docs.jsonld',
            '@type' => 'ApiDocumentation',
            'hydra:title' => $title,
            'hydra:entrypoint' => $ctx->prefix . '/',
            'hydra:supportedClass' => $supportedClasses,
        ];

        if ($description !== '') {
            $doc['hydra:description'] = $description;
        }

        return $doc;
    }

    /** @param array<string, ApiDefinition> $resources */
    private function buildEntrypointClass(array $resources, string $docsBase): array
    {
        $supportedProperties = [];

        foreach ($resources as $name => $config) {
            if ($config->isUserInfo()) {
                continue;
            }

            $operations = [];

            if ($config->hasOperation('list')) {
                $operations[] = [
                    '@type' => ['hydra:Operation', 'schema:FindAction'],
                    'hydra:method' => 'GET',
                    'hydra:title' => sprintf('Retrieves the collection of %s resources.', $config->resourceType),
                    'rdfs:label' => sprintf('Retrieves the collection of %s resources.', $config->resourceType),
                    'returns' => '#' . $config->resourceType,
                    'hydra:expects' => 'owl:Nothing',
                ];
            }

            if ($config->hasOperation('create')) {
                $operations[] = [
                    '@type' => ['hydra:Operation', 'schema:CreateAction'],
                    'hydra:method' => 'POST',
                    'hydra:title' => sprintf('Creates a %s resource.', $config->resourceType),
                    'rdfs:label' => sprintf('Creates a %s resource.', $config->resourceType),
                    'returns' => '#' . $config->resourceType,
                    'expects' => '#' . $config->resourceType,
                ];
            }

            if ($operations === []) {
                continue;
            }

            $supportedProperties[] = [
                '@type' => 'SupportedProperty',
                'hydra:property' => [
                    '@id' => $docsBase . 'Entrypoint/' . $name,
                    '@type' => 'Link',
                    'hydra:title' => $name,
                    'domain' => '#Entrypoint',
                    'range' => 'hydra:Collection',
                    'hydra:supportedOperation' => $operations,
                ],
                'hydra:title' => $name,
                'hydra:readable' => true,
                'hydra:writeable' => false,
            ];
        }

        return [
            '@id' => '#Entrypoint',
            '@type' => 'Class',
            'hydra:title' => 'Entrypoint',
            'hydra:supportedProperty' => $supportedProperties,
            'hydra:supportedOperation' => [
                '@type' => 'hydra:Operation',
                'hydra:method' => 'GET',
                'rdfs:label' => 'The API entrypoint.',
                'returns' => '#Entrypoint',
            ],
        ];
    }

    private function buildResourceClass(ApiDefinition $config): array
    {
        $operations = [];

        if ($config->hasOperation('show')) {
            $operations[] = [
                '@type' => ['hydra:Operation', 'schema:FindAction'],
                'hydra:method' => 'GET',
                'hydra:title' => sprintf('Retrieves a %s resource.', $config->resourceType),
                'rdfs:label' => sprintf('Retrieves a %s resource.', $config->resourceType),
                'returns' => '#' . $config->resourceType,
                'expects' => 'owl:Nothing',
            ];
        }

        if ($config->hasOperation('update')) {
            $operations[] = [
                '@type' => ['hydra:Operation', 'schema:ReplaceAction'],
                'hydra:method' => 'PUT',
                'hydra:title' => sprintf('Replaces the %s resource.', $config->resourceType),
                'rdfs:label' => sprintf('Replaces the %s resource.', $config->resourceType),
                'returns' => '#' . $config->resourceType,
                'expects' => '#' . $config->resourceType,
            ];
        }

        if ($config->hasOperation('delete')) {
            $operations[] = [
                '@type' => ['hydra:Operation', 'schema:DeleteAction'],
                'hydra:method' => 'DELETE',
                'hydra:title' => sprintf('Deletes the %s resource.', $config->resourceType),
                'rdfs:label' => sprintf('Deletes the %s resource.', $config->resourceType),
                'returns' => 'owl:Nothing',
                'expects' => 'owl:Nothing',
            ];
        }

        return [
            '@id' => '#' . $config->resourceType,
            '@type' => 'Class',
            'hydra:title' => $config->resourceType,
            'hydra:description' => '',
            'hydra:supportedProperty' => $this->buildSupportedProperties($config),
            'hydra:supportedOperation' => $operations,
        ];
    }

    /** @return array<int, array<string, mixed>> */
    private function buildSupportedProperties(ApiDefinition $config): array
    {
        $properties = [
            [
                '@type' => 'SupportedProperty',
                'hydra:property' => [
                    '@id' => 'schema:uid',
                    '@type' => 'rdf:Property',
                    'rdfs:label' => 'uid',
                    'domain' => '#' . $config->resourceType,
                    'range' => 'xsd:integer',
                ],
                'hydra:title' => 'uid',
                'hydra:required' => true,
                'hydra:readable' => true,
                'hydra:writeable' => false,
            ],
        ];

        $columnMap = $config->columnMap();

        $tcaLabelColumn = $GLOBALS['TCA'][$config->table]['ctrl']['label'] ?? null;

        foreach ($columnMap as $name => $column) {
            if ($config->isExplicitMode && !$column->isReadable() && !$column->isWritable()) {
                continue;
            }

            // Use schema:name for the TCA label column so api-doc-parser's
            // getFieldNameFromSchema() resolves the human-readable display field.
            $schemaId = ($name === $tcaLabelColumn) ? 'schema:name' : 'schema:' . $name;

            $groupTables = (new GroupAllowedResolver())->resolvePolymorphicTables($GLOBALS['TCA'][$config->table]['columns'][$name]['config'] ?? []);
            $related = $groupTables === [] ? $this->findRelatedResource($config, $name, $column) : null;

            if ($groupTables !== []) {
                $hydraProperty = $this->polymorphicGroupProperty($config, $name, $schemaId, $groupTables);
            } elseif ($related?->isAddressable() === true) {
                $hydraProperty = [
                    '@id' => $schemaId,
                    '@type' => ['hydra:Link'],
                    'rdfs:label' => $name,
                    'domain' => '#' . $config->resourceType,
                    'range' => '#' . $related->resourceType,
                ];

                if ($this->isSingleRelation($config->table, $name)) {
                    $hydraProperty['owl:maxCardinality'] = 1;
                }
            } else {
                $hydraProperty = [
                    '@id' => $schemaId,
                    '@type' => 'rdf:Property',
                    'rdfs:label' => $name,
                    'domain' => '#' . $config->resourceType,
                    'range' => $this->unlinkedRelationRange($config, $name, $column, $related)
                        ?? 'xsd:' . $this->columnTypeToXsdType($column->type ?? ''),
                ];
            }

            $properties[] = [
                '@type' => 'SupportedProperty',
                'hydra:property' => $hydraProperty,
                'hydra:title' => $name,
                'hydra:required' => $column->required,
                'hydra:readable' => !$config->isExplicitMode || $column->isReadable(),
                'hydra:writeable' => !$config->isExplicitMode || $column->isWritable(),
            ];
        }

        return $properties;
    }

    /**
     * The documented resource a relation column serializes with, as ApiRegistry::getRelated()
     * resolves it, whether or not it has an item endpoint; null when no documented
     * resource covers the related table.
     */
    private function findRelatedResource(ApiDefinition $config, string $column, ColumnDefinition $columnDef): ?ApiDefinition
    {
        // Explicit resourceName on the column takes priority — avoids ambiguity when
        // multiple resources share the same foreign table.
        if ($columnDef->resourceName !== null) {
            if (!\in_array($columnDef->resourceName, $this->allowedResourceNames, true)) {
                return null;
            }
            return $this->apiRegistry->get($columnDef->resourceName);
        }

        $foreignTable = RelationSerializer::hasOneForeignTable($GLOBALS['TCA'][$config->table]['columns'][$column]['config'] ?? []);
        if ($foreignTable === null) {
            return null;
        }
        if ($foreignTable === $config->table) {
            return ApiRegistry::pickRelated([$config]);
        }

        return $this->relatedByTable[$foreignTable] ?? null;
    }

    private function isSingleRelation(string $table, string $column): bool
    {
        $tcaConfig = $GLOBALS['TCA'][$table]['columns'][$column]['config'] ?? [];

        return RelationCardinality::isHasOne($tcaConfig);
    }

    /**
     * A polymorphic group ranges over the classes of its targets, resolved as the
     * serializer resolves them; a target without a documented resource renders blank
     * nodes of an undocumented type. It links only when every target has an item endpoint.
     *
     * @param list<string> $tables
     * @return array<string, mixed>
     */
    private function polymorphicGroupProperty(ApiDefinition $config, string $column, string $schemaId, array $tables): array
    {
        $ranges = [];
        $linked = true;
        foreach ($tables as $table) {
            $related  = $table === $config->table ? ApiRegistry::pickRelated([$config]) : ($this->relatedByTable[$table] ?? null);
            $ranges[] = $related !== null ? '#' . $related->resourceType : 'rdfs:Resource';
            $linked   = $linked && $related?->isAddressable() === true;
        }
        $ranges = array_values(array_unique($ranges));

        return [
            '@id' => $schemaId,
            '@type' => $linked ? ['hydra:Link'] : 'rdf:Property',
            'rdfs:label' => $column,
            'domain' => '#' . $config->resourceType,
            'range' => self::unionRange($ranges),
        ];
    }

    /**
     * @param array<string, ApiDefinition> $resources Already-filtered allowed resources.
     * @return array<string, ApiDefinition> Maps table → the resource an auto-detected relation resolves to,
     *                                      as ApiRegistry::getRelated() picks it.
     */
    private function buildRelatedByTable(array $resources): array
    {
        $byTable = [];
        foreach ($resources as $definition) {
            $byTable[$definition->table][] = $definition;
        }

        return array_filter(array_map(ApiRegistry::pickRelated(...), $byTable));
    }

    /**
     * Range of a relation that isn't linked: the embedded record when the column
     * embeds it on read, typed by its documented resource if there is one, and its
     * uid otherwise; null for a column that isn't a relation. Where a record may
     * render its uid instead of embedding, as OpenApiSchemasBuilder::embeddedRecordSchema()
     * decides, the range is both.
     *
     * TYPO3 sets foreign_table on type=file columns too, but those serialize
     * as file objects, never as records. A group over one table names that table
     * in allowed instead.
     *
     * @return string|array<string, mixed>|null
     */
    private function unlinkedRelationRange(ApiDefinition $config, string $column, ColumnDefinition $columnDef, ?ApiDefinition $related): string|array|null
    {
        $tcaConfig    = $GLOBALS['TCA'][$config->table]['columns'][$column]['config'] ?? [];
        $foreignTable = RelationSerializer::hasOneForeignTable($tcaConfig);
        if (($tcaConfig['type'] ?? '') === 'file' || $foreignTable === null) {
            return null;
        }

        $readable   = $columnDef->embedDepth() > 0 && (!$config->isExplicitMode || $columnDef->isReadable());
        $embedsList = $readable && RelationSerializer::embedsResource($related, $columnDef, 'list');
        $embedsShow = $readable && RelationSerializer::embedsResource($related, $columnDef, 'show');
        if (!$embedsList && !$embedsShow) {
            return 'xsd:integer';
        }

        $class = $related !== null ? '#' . $related->resourceType : 'rdfs:Resource';
        $alwaysEmbedded = $embedsList && $embedsShow
            && ($related === null || !RelationSerializer::isScoped($related))
            && ($foreignTable !== $config->table || $this->isSingleRelation($config->table, $column));

        return $alwaysEmbedded ? $class : self::unionRange([$class, 'xsd:integer']);
    }

    /**
     * @param list<string> $ranges
     * @return string|array<string, mixed>
     */
    private static function unionRange(array $ranges): string|array
    {
        return \count($ranges) === 1 ? $ranges[0] : [
            '@type' => 'owl:Class',
            'owl:unionOf' => ['@list' => array_map(static fn (string $range): array => ['@id' => $range], $ranges)],
        ];
    }

    private function columnTypeToXsdType(string $type): string
    {
        return match (strtolower($type)) {
            'integer', 'int' => 'integer',
            'boolean', 'bool' => 'boolean',
            'number', 'float', 'double' => 'decimal',
            default => 'string',
        };
    }
}
