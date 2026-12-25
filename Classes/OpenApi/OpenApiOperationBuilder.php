<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApi\OpenApi;

use MaikSchneider\TcaApi\Configuration\ApiDefinition;
use MaikSchneider\TcaApi\Dispatcher\RequestDispatcher;
use MaikSchneider\TcaApi\Enum\AccessRole;
use MaikSchneider\TcaApi\Filter\FilterDefinition;
use MaikSchneider\TcaApi\Filter\MultiValueFilterInterface;
use MaikSchneider\TcaApi\Filter\RangeFilter;
use MaikSchneider\TcaApi\Filter\RelationPathFilter;

final readonly class OpenApiOperationBuilder
{
    public function buildListOperation(string $resourceName, string $schemaName, ApiDefinition $config): array
    {
        return [
            'summary' => 'List ' . $config->resourceType . ' collection',
            'operationId' => 'list' . $this->toPascalCase($resourceName),
            'tags' => [$config->tagName()],
            'x-typo3-access-role' => $this->accessRoleValue($config->securityRole('list')),
            'parameters' => [...$this->buildQueryParams($resourceName, $config), ...$this->previewParameters($config)],
            'responses' => [
                '200' => [
                    'description' => 'Successful response',
                    'content' => [
                        'application/ld+json' => [
                            'schema' => ['$ref' => '#/components/schemas/' . $schemaName . 'Collection'],
                        ],
                    ],
                ],
                '400' => $this->errorResponse('Bad request'),
                '403' => $this->errorResponse('Forbidden'),
                '500' => $this->errorResponse('Internal server error'),
            ] + $this->notModifiedResponse($config),
        ];
    }

    public function buildShowOperation(string $resourceName, string $schemaName, ApiDefinition $config): array
    {
        return [
            'summary' => 'Get single ' . $config->resourceType,
            'operationId' => 'show' . $this->toPascalCase($resourceName),
            'tags' => [$config->tagName()],
            'x-typo3-access-role' => $this->accessRoleValue($config->securityRole('show')),
            'parameters' => [
                $this->fieldsParameter(),
                ...$this->previewParameters($config),
            ],
            'responses' => [
                '200' => [
                    'description' => 'Successful response',
                    'content' => [
                        'application/ld+json' => [
                            'schema' => ['$ref' => '#/components/schemas/' . $schemaName . 'Read'],
                        ],
                    ],
                ],
                '403' => $this->errorResponse('Forbidden'),
                '404' => $this->errorResponse('Not found'),
                '500' => $this->errorResponse('Internal server error'),
            ] + $this->notModifiedResponse($config),
        ];
    }

    /**
     * @return array<int, array{description: string}>
     */
    private function notModifiedResponse(ApiDefinition $config): array
    {
        return $config->cache->enabled
            ? [304 => ['description' => 'Not modified: If-None-Match lists the ETag of the current response']]
            : [];
    }

    /**
     * The preview request header, on a resource that answers previews.
     *
     * @return list<array<string, mixed>>
     */
    private function previewParameters(ApiDefinition $config): array
    {
        if (!$config->preview) {
            return [];
        }

        return [[
            'name' => RequestDispatcher::PREVIEW_HEADER,
            'in' => 'header',
            'description' => 'Preview: also return hidden and scheduled records and the versions of the backend user\'s workspace, each with its previewState. '
                . 'Needs a backend user who may read the records in the backend; an API key also needs the scope "' . $config->resourceName . ':preview". '
                . 'Anyone else gets 403. Preview responses are never cached.',
            'schema' => ['type' => 'string', 'enum' => ['1', 'true']],
        ]];
    }

    public function buildCreateOperation(string $resourceName, string $schemaName, ApiDefinition $config): array
    {
        $content = [
            'application/json' => [
                'schema' => $this->createSchema($schemaName . 'Write', $config),
            ],
        ];
        if ($this->hasUploadColumns($config, 'create')) {
            $content['multipart/form-data'] = [
                'schema' => $this->createSchema($schemaName . 'WriteMultipart', $config),
            ];
        }

        return [
            'summary' => 'Create ' . $config->resourceType,
            'operationId' => 'create' . $this->toPascalCase($resourceName),
            'tags' => [$config->tagName()],
            'x-typo3-access-role' => $this->accessRoleValue($config->securityRole('create')),
            'requestBody' => [
                'required' => true,
                'content'  => $content,
            ],
            'responses' => [
                '201' => [
                    'description' => 'Created',
                    'headers' => [
                        'Location' => ['description' => 'URL of newly created resource', 'schema' => ['type' => 'string']],
                    ],
                    'content' => [
                        'application/ld+json' => [
                            'schema' => ['$ref' => '#/components/schemas/' . $schemaName . 'Read'],
                        ],
                    ],
                ],
                '400' => $this->errorResponse('Bad request (e.g. malformed JSON)'),
                '403' => $this->errorResponse('Forbidden'),
                '409' => $this->errorResponse('Conflict'),
                '422' => [
                    'description' => 'Validation error',
                    'content' => [
                        'application/ld+json' => [
                            'schema' => ['$ref' => '#/components/schemas/ValidationError'],
                        ],
                    ],
                ],
                '500' => $this->errorResponse('Internal server error'),
            ],
        ];
    }

    public function buildUpdateOperation(string $resourceName, string $schemaName, ApiDefinition $config, bool $partial): array
    {
        $method = $partial ? 'Partially update' : 'Update';
        $content = [
            'application/json' => [
                'schema' => ['$ref' => '#/components/schemas/' . $schemaName . 'Write'],
            ],
        ];
        if ($this->hasUploadColumns($config, 'update')) {
            $content['multipart/form-data'] = [
                'schema' => ['$ref' => '#/components/schemas/' . $schemaName . 'WriteMultipart'],
            ];
        }

        return [
            'summary' => $method . ' ' . $config->resourceType,
            'operationId' => ($partial ? 'patch' : 'update') . $this->toPascalCase($resourceName),
            'tags' => [$config->tagName()],
            'x-typo3-access-role' => $this->accessRoleValue($config->securityRole('update')),
            'requestBody' => [
                'required' => true,
                'content'  => $content,
            ],
            'responses' => [
                '200' => [
                    'description' => 'Updated',
                    'content' => [
                        'application/ld+json' => [
                            'schema' => ['$ref' => '#/components/schemas/' . $schemaName . 'Read'],
                        ],
                    ],
                ],
                '400' => $this->errorResponse('Bad request (e.g. malformed JSON)'),
                '403' => $this->errorResponse('Forbidden'),
                '404' => $this->errorResponse('Not found'),
                '409' => $this->errorResponse('Conflict'),
                '422' => [
                    'description' => 'Validation error',
                    'content' => [
                        'application/ld+json' => [
                            'schema' => ['$ref' => '#/components/schemas/ValidationError'],
                        ],
                    ],
                ],
                '500' => $this->errorResponse('Internal server error'),
            ],
        ];
    }

    public function buildDeleteOperation(string $resourceName, ApiDefinition $config): array
    {
        return [
            'summary' => 'Delete resource',
            'operationId' => 'delete' . $this->toPascalCase($resourceName),
            'tags' => [$config->tagName()],
            'x-typo3-access-role' => $this->accessRoleValue($config->securityRole('delete')),
            'responses' => [
                '204' => ['description' => 'Deleted'],
                '403' => $this->errorResponse('Forbidden'),
                '404' => $this->errorResponse('Not found'),
                '405' => $this->errorResponse('Method not allowed'),
                '500' => $this->errorResponse('Internal server error'),
            ],
        ];
    }

    private function accessRoleValue(mixed $role): string
    {
        if ($role instanceof AccessRole) {
            return $role->value;
        }
        if (\is_array($role) && $role[0] instanceof AccessRole) {
            return $role[0]->value;
        }

        return 'CALLABLE';
    }

    private function toPascalCase(string $resourceName): string
    {
        return str_replace(' ', '', ucwords(str_replace('-', ' ', $resourceName)));
    }

    private function buildQueryParams(string $resourceName, ApiDefinition $config): array
    {
        $params = [
            ['name' => 'page', 'in' => 'query', 'schema' => ['type' => 'integer', 'minimum' => 1, 'default' => 1]],
            ['name' => 'itemsPerPage', 'in' => 'query', 'schema' => ['type' => 'integer', 'minimum' => 1, 'default' => $config->itemsPerPage ?? 20]],
        ];

        foreach ($config->filters as $field => $filterConfig) {
            if ($filterConfig->isPrivate) {
                continue;
            }
            $shortName = basename(str_replace('\\', '/', $filterConfig->filterClass)) ?: $filterConfig->filterClass;
            // Relation-path (dotted) keys only work via the bracket form: PHP rewrites
            // dots in top-level parameter names to underscores. Plain keys accept both,
            // so keep advertising them top-level.
            $paramName = str_contains($field, '.') ? 'filters[' . $field . ']' : $field;
            $description = 'Filter by ' . $field . ' (' . $shortName . ')';
            if ($this->isRangeFilter($filterConfig)) {
                $params[] = [
                    'name' => $paramName,
                    'in' => 'query',
                    'required' => false,
                    'description' => $description . '. Supply one or more bounds as ' . $paramName . '[gte]=…, [lte], [gt] or [lt].',
                    'style' => 'deepObject',
                    'explode' => true,
                    'schema' => [
                        'type' => 'object',
                        'properties' => array_fill_keys(['gte', 'lte', 'gt', 'lt'], ['type' => 'string']),
                        'additionalProperties' => false,
                    ],
                ];
                continue;
            }
            $multiple = $this->acceptsMultipleValues($filterConfig);
            if ($multiple) {
                $paramName .= '[]';
                $description .= '. Supply one or more values as ' . $paramName . '.';
            }
            $parameter = [
                'name' => $paramName,
                'in' => 'query',
                'required' => false,
                'description' => $description,
                'schema' => ['type' => 'string'],
            ];
            if ($multiple) {
                $parameter['style'] = 'form';
                $parameter['explode'] = true;
                $parameter['schema'] = ['type' => 'array', 'items' => ['type' => 'string']];
            }
            $params[] = $parameter;
        }

        if ($config->allowedOrder !== []) {
            $orderProperties = [];
            foreach ($config->allowedOrder as $field) {
                $orderProperties[$field] = ['type' => 'string', 'enum' => ['asc', 'desc']];
            }
            $params[] = [
                'name' => 'order',
                'in' => 'query',
                'style' => 'deepObject',
                'explode' => true,
                'schema' => ['type' => 'object', 'properties' => $orderProperties],
            ];
        }

        $params[] = $this->fieldsParameter();

        return $params;
    }

    /**
     * PHP keeps only the last of repeated plain names, so the list is sent as fields[].
     *
     * @return array<string, mixed>
     */
    private function fieldsParameter(): array
    {
        return [
            'name' => 'fields[]',
            'in' => 'query',
            'description' => 'Sparse fieldset: only return the specified columns and virtual properties (plus @type, @id, uid)',
            'style' => 'form',
            'explode' => true,
            'schema' => ['type' => 'array', 'items' => ['type' => 'string']],
        ];
    }

    /**
     * A relation-path filter forwards the value to its leaf, so the leaf decides
     * whether a list is accepted.
     */
    private function acceptsMultipleValues(FilterDefinition $filterConfig): bool
    {
        if ($filterConfig->filterClass === RelationPathFilter::class) {
            $leaf = $filterConfig->option('__leafFilter');

            return \is_string($leaf) && is_a($leaf, MultiValueFilterInterface::class, true);
        }

        return is_a($filterConfig->filterClass, MultiValueFilterInterface::class, true);
    }

    /** RangeFilter reads a map of operators, also as the leaf of a relation path. */
    private function isRangeFilter(FilterDefinition $filterConfig): bool
    {
        $filterClass = $filterConfig->filterClass === RelationPathFilter::class
            ? $filterConfig->option('__leafFilter')
            : $filterConfig->filterClass;

        return \is_string($filterClass) && is_a($filterClass, RangeFilter::class, true);
    }

    /**
     * Request schema for create. A multi-type resource requires its type field on
     * create only, so the requirement is layered over the Write schema that
     * update shares instead of living in it.
     */
    private function createSchema(string $schemaName, ApiDefinition $config): array
    {
        $ref = ['$ref' => '#/components/schemas/' . $schemaName];
        if (!$config->isRecordTypeScoped() || $config->fixedRecordType() !== null) {
            return $ref;
        }

        return ['allOf' => [$ref], 'required' => [$config->recordTypeField]];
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

    private function errorResponse(string $description): array
    {
        return [
            'description' => $description,
            'content' => [
                'application/ld+json' => [
                    'schema' => ['$ref' => '#/components/schemas/HydraError'],
                ],
            ],
        ];
    }
}
