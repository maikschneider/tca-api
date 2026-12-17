<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApi\Tests\Functional\Api\Embed;

use MaikSchneider\TcaApi\Enum\AccessRole;
use MaikSchneider\TcaApi\Tests\Functional\ApiFunctionalTestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * A default-mode resource leaves out a wildcard group column without MM
 * (article.related_any), in responses and in the API documentation alike.
 *
 *   article 200  related_items = article 201, color 1
 */
final class WildcardGroupWithoutMmTest extends ApiFunctionalTestCase
{
    private const ARTICLE_TABLE = 'tx_myext_domain_model_article';

    protected array $testExtensionsToLoad = [
        'tca_api',
        __DIR__ . '/../../Fixtures/Extensions/test_multi_table_mm',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/pages.csv');
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/colors.csv');
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/articles_group.csv');
        $this->getConnectionPool()->getConnectionForTable(self::ARTICLE_TABLE)
            ->update(self::ARTICLE_TABLE, ['related_any' => 'tx_myext_domain_model_color_1'], ['uid' => 201]);

        $this->getApiRegistry()->reset();
        $this->registerResource('wg-articles', [
            'general'  => ['table' => self::ARTICLE_TABLE, 'resourceName' => 'wg-articles', 'resourceType' => 'WgArticle', 'operations' => ['list', 'show']],
            'columns'  => ['related_items' => ['embed' => true]],
            'security' => ['list' => AccessRole::PUBLIC, 'show' => AccessRole::PUBLIC],
        ]);
    }

    #[Test]
    public function aDefaultModeResourceLeavesTheColumnOut(): void
    {
        $show = $this->executeApiRequest('/_api/wg-articles/201');
        self::assertSame(200, $show->getStatusCode(), (string)$show->getBody());
        self::assertSame('Group Article B', $this->decodeResponseBody($show)['title']);
        self::assertArrayNotHasKey('related_any', $this->decodeResponseBody($show));

        $list = $this->executeApiRequest('/_api/wg-articles', ['itemsPerPage' => 50]);
        self::assertSame(200, $list->getStatusCode(), (string)$list->getBody());
        foreach ($this->decodeResponseBody($list)['hydra:member'] as $member) {
            self::assertArrayNotHasKey('related_any', $member);
        }

        $embedding = $this->executeApiRequest('/_api/wg-articles/200');
        self::assertSame(200, $embedding->getStatusCode(), (string)$embedding->getBody());
        $embedded = $this->decodeResponseBody($embedding)['related_items'][0];
        self::assertSame(['WgArticle', 201, 'Group Article B'], [$embedded['@type'], $embedded['uid'], $embedded['title']]);
        self::assertArrayNotHasKey('related_any', $embedded);
    }

    #[Test]
    public function theApiDocumentationLeavesTheColumnOut(): void
    {
        $openApi = $this->decodeResponseBody($this->executeApiRequest('/_api/openapi.json'));
        self::assertArrayHasKey('title', $openApi['components']['schemas']['WgArticleRead']['properties']);
        self::assertArrayNotHasKey('related_any', $openApi['components']['schemas']['WgArticleRead']['properties']);

        $hydra = $this->decodeResponseBody($this->executeApiRequest('/_api/docs.jsonld'));
        $class = array_values(array_filter($hydra['hydra:supportedClass'], static fn (array $class): bool => $class['@id'] === '#WgArticle'))[0];
        $titles = array_column($class['hydra:supportedProperty'], 'hydra:title');
        self::assertContains('title', $titles);
        self::assertNotContains('related_any', $titles);
    }
}
