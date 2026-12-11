<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApi\Tests\Functional\Api\Embed;

use MaikSchneider\TcaApi\Tests\Functional\ApiFunctionalTestCase;

/**
 * OpenAPI and Hydra describe the items of a group over several tables as the
 * serializer renders them. Every response is validated against the spec by
 * ApiFunctionalTestCase.
 *
 * The test_polymorphic_group fixture extension lets article.related_items hold
 * articles, colors and notes:
 *   article 200  related_items → article 201, color 1, note 1
 * Articles resolve to pg-articles, colors to the fixture resource "colors", and
 * notes have no resource unless a test registers one.
 */
final class PolymorphicGroupSchemaTest extends ApiFunctionalTestCase
{
    private const ARTICLE_TABLE = 'tx_myext_domain_model_article';
    private const NOTE_TABLE    = 'tx_myext_domain_model_note';

    private const ARTICLE_IRI = ['type' => 'string', 'format' => 'iri-reference', 'pattern' => '/pg-articles/[0-9]+$', 'x-resource' => 'pg-articles'];
    private const COLOR_IRI   = ['type' => 'string', 'format' => 'iri-reference', 'pattern' => '/colors/[0-9]+$', 'x-resource' => 'colors'];

    protected array $testExtensionsToLoad = [
        'tca_api',
        __DIR__ . '/../../Fixtures/Extensions/test_polymorphic_group',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/pages.csv');
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/colors.csv');
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/articles_group.csv');

        $this->getConnectionPool()->getConnectionForTable(self::NOTE_TABLE)
            ->insert(self::NOTE_TABLE, ['uid' => 1, 'pid' => 1, 'title' => 'Note A']);
        $this->getConnectionPool()->getConnectionForTable(self::ARTICLE_TABLE)->update(
            self::ARTICLE_TABLE,
            ['related_items' => self::ARTICLE_TABLE . '_201,tx_myext_domain_model_color_1,' . self::NOTE_TABLE . '_1'],
            ['uid' => 200],
        );
    }

    public function testReferencesNameEveryTarget(): void
    {
        $this->registerArticleResource();

        self::assertSame(
            ['/_api/pg-articles/201', '/_api/colors/1', ['@type' => 'TxMyextDomainModelNote', 'uid' => 1]],
            $this->fetchArticle(200)['related_items'],
        );
        self::assertSame(
            ['type' => 'array', 'items' => ['oneOf' => [
                self::ARTICLE_IRI,
                self::COLOR_IRI,
                self::typeNode('TxMyextDomainModelNote'),
            ]]],
            $this->articleSchema()['properties']['related_items'],
        );
    }

    public function testEmbeddedRecordsOfEveryTargetMatchTheSchema(): void
    {
        $this->registerArticleResource(['embed' => ['columns' => ['title', 'name']]]);

        $items = $this->fetchArticle(200)['related_items'];
        self::assertSame(['@type' => 'PolyArticle', '@id' => '/_api/pg-articles/201', 'uid' => 201, 'title' => 'Group Article B'], $items[0]);
        self::assertSame(['@type' => 'Color', '@id' => '/_api/colors/1', 'uid' => 1, 'name' => 'Red'], $items[1]);
        self::assertSame(['@type' => 'TxMyextDomainModelNote', 'uid' => 1, 'title' => 'Note A'], $items[2]);
        $this->fetchCollection();

        $schema = $this->articleSchema()['properties']['related_items']['items'];
        // A related article may be the record itself, cut short to its IRI.
        self::assertSame(self::ARTICLE_IRI, $schema['oneOf'][0]);
        self::assertSame(['propertyName' => '@type'], $schema['oneOf'][1]['discriminator']);
        $embedded = $schema['oneOf'][1]['oneOf'];
        self::assertSame(
            [['PolyArticle'], ['Color'], ['TxMyextDomainModelNote']],
            array_map(static fn (array $branch): array => $branch['properties']['@type']['enum'], $embedded),
        );
        self::assertSame(['@type', '@id', 'uid', 'title'], array_keys($embedded[0]['properties']));
        self::assertSame(['@type', '@id', 'uid', 'name'], array_keys($embedded[1]['properties']));
        self::assertSame(['@type', 'uid', 'title'], array_keys($embedded[2]['properties']));
    }

    public function testColumnResourceNameAndTypeDoNotApplyToTargets(): void
    {
        $this->registerArticleResource(['resourceName' => 'colors', 'resourceType' => 'Custom']);

        self::assertSame(
            ['/_api/pg-articles/201', '/_api/colors/1', ['@type' => 'TxMyextDomainModelNote', 'uid' => 1]],
            $this->fetchArticle(200)['related_items'],
        );
        self::assertSame(
            ['@type' => 'owl:Class', 'owl:unionOf' => ['@list' => [['@id' => '#PolyArticle'], ['@id' => '#Color'], ['@id' => 'rdfs:Resource']]]],
            $this->hydraProperty('related_items')['range'],
        );

        $this->registerArticleResource(['resourceName' => 'colors', 'resourceType' => 'Custom', 'embed' => ['columns' => ['title', 'name']]]);

        $items = $this->fetchArticle(200)['related_items'];
        self::assertSame(['@type' => 'PolyArticle', '@id' => '/_api/pg-articles/201', 'uid' => 201, 'title' => 'Group Article B'], $items[0]);
        self::assertSame(['@type' => 'TxMyextDomainModelNote', 'uid' => 1, 'title' => 'Note A'], $items[2]);
        self::assertSame(
            [['PolyArticle'], ['Color'], ['TxMyextDomainModelNote']],
            array_map(
                static fn (array $branch): array => $branch['properties']['@type']['enum'],
                $this->articleSchema()['properties']['related_items']['items']['oneOf'][1]['oneOf'],
            ),
        );

        $this->registerResource('pg-notes', [
            'general' => ['table' => self::NOTE_TABLE, 'resourceName' => 'pg-notes', 'resourceType' => 'Note', 'operations' => []],
        ]);
        self::assertSame(['@type' => 'Note', 'uid' => 1, 'title' => 'Note A'], $this->fetchArticle(200)['related_items'][2]);
    }

    public function testTargetsTheSiteDoesNotServeRenderAsNodesOfTheirType(): void
    {
        $this->registerResource('pg-notes', [
            'general' => [
                'table'          => self::NOTE_TABLE,
                'resourceName'   => 'pg-notes',
                'resourceType'   => 'Note',
                'enabledSetting' => 'tca_api_test.notesEnabled',
            ],
            'columns' => ['title' => ['groups' => ['list', 'show']]],
        ]);
        $this->registerArticleResource();

        self::assertSame(['@type' => 'Note', 'uid' => 1], $this->fetchArticle(200)['related_items'][2]);
        self::assertSame(self::typeNode('Note'), $this->articleSchema()['properties']['related_items']['items']['oneOf'][2]);

        $this->registerArticleResource(['embed' => true]);

        $items = $this->fetchArticle(200)['related_items'];
        self::assertSame(['@type' => 'Note', 'uid' => 1, 'title' => 'Note A'], $items[2]);
        self::assertSame('Red', $items[1]['name']);
        self::assertArrayHasKey('related_items', $items[0]);
        $this->fetchCollection();
    }

    public function testEmbeddedTargetsSharingATypeMatchTheSchema(): void
    {
        $this->registerResource('pg-notes', [
            'general' => ['table' => self::NOTE_TABLE, 'resourceName' => 'pg-notes', 'resourceType' => 'Color'],
            'columns' => ['title' => ['groups' => ['list', 'show']]],
        ]);
        // A color embeds without columns, so it fits the embedded note as well.
        $this->registerArticleResource(['embed' => ['columns' => ['title']]]);

        $items = $this->fetchArticle(200)['related_items'];
        self::assertSame(['@type' => 'Color', '@id' => '/_api/colors/1', 'uid' => 1], $items[1]);
        self::assertSame(['@type' => 'Color', '@id' => '/_api/pg-notes/1', 'uid' => 1, 'title' => 'Note A'], $items[2]);
        $this->fetchCollection();

        $embedded = $this->articleSchema()['properties']['related_items']['items']['oneOf'][1]['oneOf'];
        self::assertSame(
            [['Color'], ['Color']],
            array_map(static fn (array $branch): array => $branch['properties']['@type']['enum'], $embedded[1]['anyOf']),
        );
    }

    public function testHydraNamesEveryTarget(): void
    {
        $this->registerArticleResource();

        self::assertSame(
            ['@type' => 'owl:Class', 'owl:unionOf' => ['@list' => [['@id' => '#PolyArticle'], ['@id' => '#Color'], ['@id' => 'rdfs:Resource']]]],
            $this->hydraProperty('related_items')['range'],
        );
        self::assertSame('rdf:Property', $this->hydraProperty('related_items')['@type']);

        $this->registerResource('pg-notes', [
            'general' => ['table' => self::NOTE_TABLE, 'resourceName' => 'pg-notes', 'resourceType' => 'Note'],
        ]);

        $property = $this->hydraProperty('related_items');
        self::assertSame(['hydra:Link'], $property['@type']);
        self::assertSame(['@id' => '#Note'], $property['range']['owl:unionOf']['@list'][2]);
    }

    public function testSingleTableGroupSchemaIsUnchanged(): void
    {
        $this->registerArticleResource();
        self::assertSame(
            ['type' => 'array', 'items' => self::COLOR_IRI],
            $this->articleSchema()['properties']['related_colors'],
        );
        self::assertSame('xsd:string', $this->hydraProperty('related_colors')['range']);

        $this->registerArticleResource(['embed' => true]);
        self::assertSame(
            ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
                '@type' => ['type' => 'string', 'example' => 'Color'],
                '@id'   => ['type' => 'string'],
                'uid'   => ['type' => 'integer'],
                'name'  => ['type' => 'string'],
            ]]],
            $this->articleSchema()['properties']['related_colors'],
        );
    }

    /** @param array<string, mixed> $relationConfig */
    private function registerArticleResource(array $relationConfig = []): void
    {
        $relation = ['groups' => ['list', 'show']] + $relationConfig;
        $this->registerResource('pg-articles', [
            'general' => [
                'table'        => self::ARTICLE_TABLE,
                'resourceName' => 'pg-articles',
                'resourceType' => 'PolyArticle',
            ],
            'columns' => [
                'title'          => ['groups' => ['list', 'show']],
                'related_colors' => $relation,
                'related_items'  => $relation,
            ],
        ]);
    }

    /** @return array<string, mixed> */
    private static function typeNode(string $type): array
    {
        return [
            'type'       => 'object',
            'properties' => ['@type' => ['type' => 'string', 'enum' => [$type]], 'uid' => ['type' => 'integer']],
            'required'   => ['@type', 'uid'],
        ];
    }

    /** @return array<string, mixed> */
    private function fetchArticle(int $uid): array
    {
        $response = $this->executeApiRequest('/_api/pg-articles/' . $uid);
        self::assertSame(200, $response->getStatusCode());

        return $this->decodeResponseBody($response);
    }

    private function fetchCollection(): void
    {
        self::assertSame(200, $this->executeApiRequest('/_api/pg-articles')->getStatusCode());
    }

    /** @return array<string, mixed> */
    private function articleSchema(): array
    {
        return $this->decodeResponseBody($this->executeApiRequest('/_api/openapi.json'))['components']['schemas']['PolyArticleRead'];
    }

    /** @return array<string, mixed> */
    private function hydraProperty(string $column): array
    {
        $hydra = $this->decodeResponseBody($this->executeApiRequest('/_api/docs.jsonld'));
        $class = array_values(array_filter($hydra['hydra:supportedClass'], static fn (array $class): bool => $class['@id'] === '#PolyArticle'))[0];

        return array_values(array_filter($class['hydra:supportedProperty'], static fn (array $property): bool => $property['hydra:title'] === $column))[0]['hydra:property'];
    }
}
