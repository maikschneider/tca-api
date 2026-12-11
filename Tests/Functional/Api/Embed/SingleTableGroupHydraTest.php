<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApi\Tests\Functional\Api\Embed;

use MaikSchneider\TcaApi\Tests\Functional\ApiFunctionalTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Hydra describes a group over one table that holds a list the way the response
 * renders it, as select and inline relations are described. Every response is
 * validated against the OpenAPI spec by ApiFunctionalTestCase.
 *
 *   article 200  related_colors        = "1,2"      (UID list)
 *   article 204  related_colors_mm_grp → colors 1, 2 (MM)
 */
final class SingleTableGroupHydraTest extends ApiFunctionalTestCase
{
    private const ARTICLE_TABLE = 'tx_myext_domain_model_article';

    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/pages.csv');
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/colors.csv');
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/articles_group.csv');
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/articles_group_mm.csv');
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/tx_myext_article_colors_mm.csv');

        $this->getConnectionPool()->getConnectionForTable(self::ARTICLE_TABLE)
            ->update(self::ARTICLE_TABLE, ['related_pages' => '1'], ['uid' => 200]);
    }

    /** @return array<string, array{string, int}> */
    public static function groupColumns(): array
    {
        return [
            'UID list' => ['related_colors', 200],
            'MM'       => ['related_colors_mm_grp', 204],
        ];
    }

    #[DataProvider('groupColumns')]
    public function testAGroupWithAnItemEndpointLinksTheRelatedClass(string $column, int $article): void
    {
        $this->registerResources(['list', 'show'], []);

        self::assertSame(['/_api/sg-colors/1', '/_api/sg-colors/2'], $this->fetchArticle($article)[$column]);
        self::assertSame(
            ['@id' => 'schema:' . $column, '@type' => ['hydra:Link'], 'rdfs:label' => $column, 'domain' => '#SgArticle', 'range' => '#SgColor'],
            $this->hydraProperty($column),
        );
    }

    #[DataProvider('groupColumns')]
    public function testAGroupWithoutAnItemEndpointRangesOverUids(string $column, int $article): void
    {
        $this->registerResources(['list'], []);

        self::assertSame([1, 2], $this->fetchArticle($article)[$column]);
        self::assertSame(['@type' => 'rdf:Property', 'range' => 'xsd:integer'], $this->typeAndRange($column));
    }

    #[DataProvider('groupColumns')]
    public function testAnEmbeddingGroupRangesOverTheEmbeddedClass(string $column, int $article): void
    {
        $this->registerResources([], ['embed' => true]);

        self::assertSame(
            [['@type' => 'SgColor', 'uid' => 1, 'name' => 'Red'], ['@type' => 'SgColor', 'uid' => 2, 'name' => 'Blue']],
            $this->fetchArticle($article)[$column],
        );
        self::assertSame(['@type' => 'rdf:Property', 'range' => '#SgColor'], $this->typeAndRange($column));
    }

    #[DataProvider('groupColumns')]
    public function testAGroupEmbeddingOnlySomeRecordsRangesOverTheClassAndUids(string $column, int $article): void
    {
        $this->registerResources([], ['embed' => true], ['storagePid' => 42]);

        self::assertSame([1, 2], $this->fetchArticle($article)[$column]);
        self::assertSame(
            ['@type' => 'rdf:Property', 'range' => ['@type' => 'owl:Class', 'owl:unionOf' => ['@list' => [['@id' => '#SgColor'], ['@id' => 'xsd:integer']]]]],
            $this->typeAndRange($column),
        );
    }

    public function testAGroupOverAnUndocumentedTableRangesOverUidsOrResources(): void
    {
        $this->registerResources(['list', 'show'], []);
        self::assertSame([1], $this->fetchArticle(200)['related_pages']);
        self::assertSame(['@type' => 'rdf:Property', 'range' => 'xsd:integer'], $this->typeAndRange('related_pages'));

        $this->registerResources(['list', 'show'], ['embed' => ['columns' => ['title']]]);
        self::assertSame(['@type' => 'Pages', 'uid' => 1, 'title' => 'Home'], $this->fetchArticle(200)['related_pages'][0]);
        self::assertSame(['@type' => 'rdf:Property', 'range' => 'rdfs:Resource'], $this->typeAndRange('related_pages'));
    }

    /**
     * @param list<string>         $colorOperations
     * @param array<string, mixed> $relationConfig
     * @param array<string, mixed> $colorConfig
     */
    private function registerResources(array $colorOperations, array $relationConfig, array $colorConfig = []): void
    {
        $this->getApiRegistry()->reset();
        $this->registerResource('sg-colors', [
            'general' => [
                'table'        => 'tx_myext_domain_model_color',
                'resourceName' => 'sg-colors',
                'resourceType' => 'SgColor',
                'operations'   => $colorOperations,
            ] + $colorConfig,
            'columns' => ['name' => ['groups' => ['list', 'show']]],
        ]);

        $relation = ['groups' => ['list', 'show']] + $relationConfig;
        $this->registerResource('sg-articles', [
            'general' => [
                'table'        => self::ARTICLE_TABLE,
                'resourceName' => 'sg-articles',
                'resourceType' => 'SgArticle',
                'operations'   => ['list', 'show'],
            ],
            'columns' => [
                'title'                 => ['groups' => ['list', 'show']],
                'related_colors'        => $relation,
                'related_colors_mm_grp' => $relation,
                'related_pages'         => $relation,
            ],
        ]);
    }

    /** @return array<string, mixed> */
    private function fetchArticle(int $uid): array
    {
        $response = $this->executeApiRequest('/_api/sg-articles/' . $uid);
        self::assertSame(200, $response->getStatusCode());

        return $this->decodeResponseBody($response);
    }

    /** @return array{'@type': mixed, range: mixed} */
    private function typeAndRange(string $column): array
    {
        $property = $this->hydraProperty($column);

        return ['@type' => $property['@type'], 'range' => $property['range']];
    }

    /** @return array<string, mixed> */
    private function hydraProperty(string $column): array
    {
        $hydra = $this->decodeResponseBody($this->executeApiRequest('/_api/docs.jsonld'));
        $class = array_values(array_filter($hydra['hydra:supportedClass'], static fn (array $class): bool => $class['@id'] === '#SgArticle'))[0];

        return array_values(array_filter($class['hydra:supportedProperty'], static fn (array $property): bool => $property['hydra:title'] === $column))[0]['hydra:property'];
    }
}
