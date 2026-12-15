<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApi\Tests\Functional\Api;

use MaikSchneider\TcaApi\Tests\Functional\ApiFunctionalTestCase;

/**
 * Validates the generated OpenAPI spec against the 3.1.0 specification
 * using @stoplight/spectral-cli. Skips if spectral is not installed, but fails in CI.
 */
final class OpenApiSpecTest extends ApiFunctionalTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__ . '/../Fixtures/pages.csv');
    }

    public function testSpecPassesSpectralValidation(): void
    {
        $projectRoot = realpath(__DIR__ . '/../../..');
        $spectralBin = $projectRoot . '/node_modules/.bin/spectral';
        if (!$projectRoot || !is_file($spectralBin)) {
            // CI must never lose spec validation silently, e.g. after a failed npm install.
            if (getenv('CI') !== false && getenv('CI') !== '') {
                self::fail('spectral not installed — run npm install');
            }
            self::markTestSkipped('spectral not installed — run npm install');
        }

        $response = $this->executeApiRequest('/_api/openapi.json');
        $tmpFile = tempnam(sys_get_temp_dir(), 'openapi-') . '.json';
        file_put_contents($tmpFile, (string)$response->getBody());

        exec(
            'cd ' . escapeshellarg($projectRoot) . ' && '
            . escapeshellarg($spectralBin) . ' lint --format pretty '
            . escapeshellarg($tmpFile) . ' 2>&1',
            $output,
            $exitCode,
        );
        unlink($tmpFile);

        self::assertSame(0, $exitCode, "Spectral validation failed:\n" . implode("\n", $output));
    }

    public function testPostToOpenApiReturns405(): void
    {
        $response = $this->executeApiWriteRequest('POST', '/_api/openapi.json');
        self::assertSame(405, $response->getStatusCode());
    }

    public function testArticleSchemasReflectGroupsAndValidators(): void
    {
        $response = $this->executeApiRequest('/_api/openapi.json');
        self::assertSame(200, $response->getStatusCode());

        $body = $this->decodeResponseBody($response);
        $schemas = $body['components']['schemas'];

        $articleWriteProperties = $schemas['ArticleWrite']['properties'];
        $articleReadProperties = $schemas['ArticleRead']['properties'];

        self::assertArrayHasKey('title', $articleWriteProperties);
        self::assertSame(20, $articleWriteProperties['title']['maxLength']);
        self::assertSame(3, $articleWriteProperties['title']['minLength']);
        self::assertSame('^[\w\s]+$', $articleWriteProperties['title']['pattern']);
        self::assertContains('title', $schemas['ArticleWrite']['required']);

        self::assertArrayHasKey('color_id', $articleWriteProperties);
        self::assertArrayHasKey('categories', $articleWriteProperties);
        // profile_photo and downloads are now writable (upload config added)
        self::assertArrayHasKey('profile_photo', $articleWriteProperties);
        self::assertArrayHasKey('downloads', $articleWriteProperties);
        // article_url remains read-only (no 'create'/'update' in groups)
        self::assertArrayNotHasKey('article_url', $articleWriteProperties);

        self::assertArrayHasKey('profile_photo', $articleReadProperties);
        self::assertArrayHasKey('downloads', $articleReadProperties);
        self::assertArrayHasKey('article_url', $articleReadProperties);

        // Multipart schema is generated for resources with uploadable columns
        self::assertArrayHasKey('ArticleWriteMultipart', $schemas);
        $multipartProperties = $schemas['ArticleWriteMultipart']['properties'];
        self::assertArrayHasKey('profile_photo', $multipartProperties);
        self::assertSame('string', $multipartProperties['profile_photo']['type']);
        self::assertSame('binary', $multipartProperties['profile_photo']['format']);
        self::assertArrayHasKey('downloads', $multipartProperties);
        self::assertSame('binary', $multipartProperties['downloads']['format']);
    }

    public function testRelationStubAndFileObjectSchemasAlwaysPresent(): void
    {
        $response = $this->executeApiRequest('/_api/openapi.json');
        self::assertSame(200, $response->getStatusCode());

        $schemas = $this->decodeResponseBody($response)['components']['schemas'];

        self::assertArrayHasKey('RelationStub', $schemas);
        self::assertSame('object', $schemas['RelationStub']['type']);
        self::assertArrayHasKey('@id', $schemas['RelationStub']['properties']);
        self::assertArrayHasKey('uid', $schemas['RelationStub']['properties']);
        self::assertContains('uid', $schemas['RelationStub']['required']);

        self::assertArrayHasKey('FileObject', $schemas);
        self::assertSame('object', $schemas['FileObject']['type']);
        $fileProps = $schemas['FileObject']['properties'];
        self::assertArrayHasKey('publicUrl', $fileProps);
        self::assertArrayHasKey('mimeType', $fileProps);
        self::assertArrayHasKey('fileSize', $fileProps);
        self::assertArrayHasKey('metadata', $fileProps);
    }

    public function testArticleReadSchemaReflectsRelationsAndFileFields(): void
    {
        $response = $this->executeApiRequest('/_api/openapi.json');
        self::assertSame(200, $response->getStatusCode());

        $schemas = $this->decodeResponseBody($response)['components']['schemas'];
        $readProps = $schemas['ArticleRead']['properties'];

        // HasOne: color_id typed as nullable IRI string (non-embedded)
        self::assertArrayHasKey('color_id', $readProps);
        $colorSchema = $readProps['color_id'];
        self::assertArrayHasKey('oneOf', $colorSchema);
        $types = array_column($colorSchema['oneOf'], 'type');
        self::assertContains('string', $types);
        $formats = array_column($colorSchema['oneOf'], 'format');
        self::assertContains('iri-reference', $formats);

        // HasMany: categories → array of IRI strings (non-embedded)
        self::assertArrayHasKey('categories', $readProps);
        self::assertSame('array', $readProps['categories']['type']);
        self::assertSame('string', $readProps['categories']['items']['type']);
        self::assertSame('iri-reference', $readProps['categories']['items']['format']);

        // Single-file: profile_photo → nullable FileObject
        self::assertArrayHasKey('profile_photo', $readProps);
        $photoSchema = $readProps['profile_photo'];
        self::assertArrayHasKey('oneOf', $photoSchema);
        $photoRefs = array_column($photoSchema['oneOf'], '$ref');
        self::assertContains('#/components/schemas/FileObject', $photoRefs);

        // Multi-file: downloads → array of FileObjects
        self::assertArrayHasKey('downloads', $readProps);
        self::assertSame('array', $readProps['downloads']['type']);
        self::assertSame('#/components/schemas/FileObject', $readProps['downloads']['items']['$ref']);
    }

    public function testArticleWriteSchemaKeepsOriginalColumnNamesForRelations(): void
    {
        $response = $this->executeApiRequest('/_api/openapi.json');
        self::assertSame(200, $response->getStatusCode());

        $schemas = $this->decodeResponseBody($response)['components']['schemas'];
        $writeProps = $schemas['ArticleWrite']['properties'];

        // Write schema must keep original column name `color_id` (FK value)
        self::assertArrayHasKey('color_id', $writeProps);
        // Write schema uses scalar types (not relation objects)
        self::assertSame('string', $writeProps['color_id']['type']);
    }

    public function testSpecContainsHydraErrorSchema(): void
    {
        $response = $this->executeApiRequest('/_api/openapi.json');
        self::assertSame(200, $response->getStatusCode());

        $body = $this->decodeResponseBody($response);
        $schemas = $body['components']['schemas'];

        self::assertArrayHasKey('HydraError', $schemas);
        self::assertSame('object', $schemas['HydraError']['type']);
        self::assertArrayHasKey('hydra:title', $schemas['HydraError']['properties']);
        self::assertArrayHasKey('hydra:description', $schemas['HydraError']['properties']);
        self::assertContains('@type', $schemas['HydraError']['required']);
        self::assertContains('hydra:title', $schemas['HydraError']['required']);
        self::assertContains('hydra:description', $schemas['HydraError']['required']);
    }

    public function testSpecContainsValidationErrorSchema(): void
    {
        $response = $this->executeApiRequest('/_api/openapi.json');
        self::assertSame(200, $response->getStatusCode());

        $body = $this->decodeResponseBody($response);
        $schemas = $body['components']['schemas'];

        self::assertArrayHasKey('ValidationError', $schemas);
        self::assertArrayHasKey('violations', $schemas['ValidationError']['properties']);
        self::assertSame('array', $schemas['ValidationError']['properties']['violations']['type']);
    }

    public function testErrorResponsesReferenceHydraErrorSchema(): void
    {
        $response = $this->executeApiRequest('/_api/openapi.json');
        self::assertSame(200, $response->getStatusCode());

        $body = $this->decodeResponseBody($response);
        $paths = $body['paths'];

        // Check list operation has error responses
        $listResponses = $paths['/_api/articles']['get']['responses'];
        self::assertArrayHasKey('400', $listResponses);
        self::assertArrayHasKey('403', $listResponses);
        self::assertArrayHasKey('500', $listResponses);
        self::assertSame(
            '#/components/schemas/HydraError',
            $listResponses['403']['content']['application/ld+json']['schema']['$ref'],
        );

        // Check create operation has error responses
        $createResponses = $paths['/_api/articles']['post']['responses'];
        self::assertArrayHasKey('400', $createResponses);
        self::assertArrayHasKey('403', $createResponses);
        self::assertArrayHasKey('409', $createResponses);
        self::assertArrayHasKey('422', $createResponses);
        self::assertArrayHasKey('500', $createResponses);
    }

    public function testArticleListOperationHasIndividualTopLevelFilterParams(): void
    {
        $response = $this->executeApiRequest('/_api/openapi.json');
        self::assertSame(200, $response->getStatusCode());

        $body = $this->decodeResponseBody($response);
        $listParams = $body['paths']['/_api/articles']['get']['parameters'];
        $paramNames = array_column($listParams, 'name');

        // Individual top-level filter params
        self::assertContains('color_id[]', $paramNames, 'color_id must be advertised as a top-level array query param');
        self::assertContains('title[]', $paramNames, 'title must be advertised as a top-level array query param');

        // Each individual param must be in: query
        foreach ($listParams as $param) {
            if (\in_array($param['name'], ['color_id[]', 'title[]'], true)) {
                self::assertSame('query', $param['in']);
                self::assertSame(['type' => 'array', 'items' => ['type' => 'string']], $param['schema']);
                self::assertSame('form', $param['style']);
                self::assertTrue($param['explode']);
            }
        }

        // No deepObject wrapper — filters are now individual params only
        self::assertNotContains('filters', $paramNames, 'filters deepObject must not be present');
    }

    public function testMultiValueFiltersAdvertiseTheRepeatableForm(): void
    {
        $body = $this->decodeResponseBody($this->executeApiRequest('/_api/openapi.json'));
        $listParams = $body['paths']['/_api/articles']['get']['parameters'];

        $parameters = array_column($listParams, null, 'name');

        foreach (['color_id[]', 'categories[]', 'filters[categories.title][]'] as $name) {
            self::assertArrayHasKey($name, $parameters);
            self::assertSame(['type' => 'array', 'items' => ['type' => 'string']], $parameters[$name]['schema']);
            self::assertSame('form', $parameters[$name]['style']);
            self::assertTrue($parameters[$name]['explode']);
            self::assertStringContainsString('Supply one or more values as ' . $name . '.', $parameters[$name]['description']);
        }
    }

    public function testColorListOperationHasNoFilterParams(): void
    {
        $response = $this->executeApiRequest('/_api/openapi.json');
        self::assertSame(200, $response->getStatusCode());

        $body = $this->decodeResponseBody($response);
        $listParams = $body['paths']['/_api/colors']['get']['parameters'];
        $paramNames = array_column($listParams, 'name');

        self::assertNotContains('filters', $paramNames, 'colors resource has no filters so filters deepObject must be absent');
    }

    public function testReadOnlyResourceHasNoWriteSchema(): void
    {
        $response = $this->executeApiRequest('/_api/openapi.json');
        self::assertSame(200, $response->getStatusCode());

        $body = $this->decodeResponseBody($response);
        $schemas = $body['components']['schemas'];

        // Color resource has only list/show operations — no write schemas should be generated
        self::assertArrayNotHasKey('ColorWrite', $schemas);
        self::assertArrayNotHasKey('ColorWriteMultipart', $schemas);
    }

    public function testOperationsAreTaggedWithConfiguredGroup(): void
    {
        $response = $this->executeApiRequest('/_api/openapi.json');
        self::assertSame(200, $response->getStatusCode());

        $paths = $this->decodeResponseBody($response)['paths'];

        // articles declares group => Editorial
        self::assertSame(['Editorial'], $paths['/_api/articles']['get']['tags']);
        self::assertSame(['Editorial'], $paths['/_api/articles']['post']['tags']);
        self::assertSame(['Editorial'], $paths['/_api/articles/{uid}']['delete']['tags']);
    }

    public function testOperationTagFallsBackToResourceTypeWhenNoGroupConfigured(): void
    {
        $response = $this->executeApiRequest('/_api/openapi.json');
        self::assertSame(200, $response->getStatusCode());

        $paths = $this->decodeResponseBody($response)['paths'];

        // colors has no group → falls back to its resourceType "Color"
        self::assertSame(['Color'], $paths['/_api/colors']['get']['tags']);
    }

    public function testSpecDeclaresTopLevelTagsWithDescriptions(): void
    {
        $response = $this->executeApiRequest('/_api/openapi.json');
        self::assertSame(200, $response->getStatusCode());

        $body = $this->decodeResponseBody($response);
        self::assertArrayHasKey('tags', $body);

        $tagsByName = array_column($body['tags'], null, 'name');

        self::assertArrayHasKey('Editorial', $tagsByName);
        self::assertSame('Editorial content endpoints', $tagsByName['Editorial']['description']);

        // Fallback tag is declared too, without a description.
        self::assertArrayHasKey('Color', $tagsByName);
        self::assertArrayNotHasKey('description', $tagsByName['Color']);
    }

    public function testFieldsQueryParamUsesArraySchema(): void
    {
        $response = $this->executeApiRequest('/_api/openapi.json');
        self::assertSame(200, $response->getStatusCode());

        $paths = $this->decodeResponseBody($response)['paths'];

        foreach (['/_api/articles/{uid}', '/_api/articles'] as $path) {
            $parameters = array_column($paths[$path]['get']['parameters'], null, 'name');
            self::assertArrayNotHasKey('fields', $parameters, $path);
            self::assertArrayHasKey('fields[]', $parameters, $path);
            self::assertSame('query', $parameters['fields[]']['in']);
            self::assertSame('form', $parameters['fields[]']['style']);
            self::assertTrue($parameters['fields[]']['explode']);
            self::assertSame(['type' => 'array', 'items' => ['type' => 'string']], $parameters['fields[]']['schema']);
        }
    }
}
