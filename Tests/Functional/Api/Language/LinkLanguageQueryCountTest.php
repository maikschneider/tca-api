<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApi\Tests\Functional\Api\Language;

use MaikSchneider\TcaApi\Configuration\ColumnDefinition;
use MaikSchneider\TcaApi\Serializer\Processing\RouteEnhancerProcessor;
use MaikSchneider\TcaApi\Serializer\Processing\TypoLinkProcessor;
use MaikSchneider\TcaApi\Tests\Functional\ApiFunctionalTestCase;
use MaikSchneider\TcaApi\Tests\Functional\QueryCounting\CountingDriverMiddleware;
use MaikSchneider\TcaApi\Tests\Functional\QueryCounting\QueryCounter;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Site\SiteFinder;

/**
 * Guards the availability check of page links in a non-default language
 * against an N+1 regression without letting it outlive the request: articles
 * 7810–7814 all link the untranslated page 903, by typolink and by route.
 */
final class LinkLanguageQueryCountTest extends ApiFunctionalTestCase
{
    protected array $pathsToLinkInTestInstance = [
        'typo3conf/ext/tca_api/Tests/Functional/Fixtures/Sites_LinkLanguage' => 'typo3conf/sites',
    ];

    protected array $configurationToUseInTestInstance = [
        'DB' => [
            'Connections' => [
                'Default' => [
                    'driverMiddlewares' => [
                        'tca-api/query-counter' => ['target' => CountingDriverMiddleware::class],
                    ],
                ],
            ],
        ],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/pages.csv');
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/pages_link_language.csv');
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/articles_link_language.csv');

        $this->registerResource('link-count', [
            'general' => [
                'table' => 'tx_myext_domain_model_article',
                'resourceName' => 'link-count',
                'resourceType' => 'Article',
                'operations' => ['list'],
            ],
            'columns' => [
                'article_url' => ['groups' => ['list']],
            ],
            'virtualProperties' => [
                'teamUrl' => [
                    'groups' => ['list'],
                    'processor' => RouteEnhancerProcessor::class,
                    'route' => ['pid' => 903],
                ],
            ],
            'order' => [
                'allowed' => ['uid'],
                'default' => ['uid' => 'desc'],
            ],
        ]);
    }

    #[Test]
    public function linksToTheSamePageDoNotAddQueriesPerRecord(): void
    {
        $this->executeApiRequest('/de/api/link-count', ['itemsPerPage' => 1]);

        QueryCounter::start();
        $small = $this->decodeResponseBody($this->executeApiRequest('/de/api/link-count', ['itemsPerPage' => 1]));
        $smallCount = QueryCounter::stop();

        QueryCounter::start();
        $large = $this->decodeResponseBody($this->executeApiRequest('/de/api/link-count', ['itemsPerPage' => 5]));
        $largeCount = QueryCounter::stop();

        self::assertCount(1, $small['hydra:member']);
        self::assertCount(5, $large['hydra:member']);
        foreach ($large['hydra:member'] as $member) {
            self::assertSame('http://localhost/de/team', $member['article_url']);
            self::assertSame('http://localhost/de/team', $member['teamUrl']);
        }
        self::assertSame($smallCount, $largeCount);
    }

    #[Test]
    public function theNextRequestReadsAvailabilityAgain(): void
    {
        unset($GLOBALS['TYPO3_REQUEST']);
        $language = $this->get(SiteFinder::class)->getSiteByIdentifier('main')->getLanguageById(4);
        $link = fn (): ?string => $this->get(TypoLinkProcessor::class)->process(
            't3://page?uid=903',
            new ColumnDefinition(groups: null),
            ['serializedRow' => [], 'rawRow' => [], 'request' => (new ServerRequest('http://localhost/de-li/api/link-count'))->withAttribute('tca_api.language', $language)],
        );

        self::assertNull($link());

        $this->get(ConnectionPool::class)->getConnectionForTable('pages')->insert('pages', [
            'pid' => 1,
            'title' => 'Team DE',
            'slug' => '/team-de',
            'sys_language_uid' => 1,
            'l10n_parent' => 903,
        ]);

        self::assertSame('http://localhost/de-li/team-de', $link());
    }
}
