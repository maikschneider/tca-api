<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApi\Tests\Functional\Api\Language;

use MaikSchneider\TcaApi\Enum\AccessRole;
use MaikSchneider\TcaApi\Filter\ExactFilter;
use MaikSchneider\TcaApi\Tests\Functional\ApiFunctionalTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Context\DateTimeAspect;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * German uses fallbackType free: only records in German or in all languages, as the
 * frontend shows them (*_free.csv). Categories 1300 and 1301 are translated,
 * 1302 is not, the translation of 1303 is hidden, 1360 exists in German only and 1370
 * in all languages. Article 1300 (translated) has categories 1300, 1302 and 1370,
 * article 1301 is not translated.
 */
final class LanguageFreeModeTest extends ApiFunctionalTestCase
{
    protected array $pathsToLinkInTestInstance = [
        'typo3conf/ext/tca_api/Tests/Functional/Fixtures/Sites_MultiLanguage_Free' => 'typo3conf/sites',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/pages.csv');
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/sys_categories_free.csv');
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/articles_free.csv');
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/sys_category_record_mm_free.csv');

        $this->registerResource('free-categories', [
            'general' => [
                'table' => 'sys_category',
                'resourceName' => 'free-categories',
                'resourceType' => 'FreeCategory',
                'operations' => ['list', 'show'],
            ],
            'columns' => [
                'title' => ['groups' => ['list', 'show']],
                'parent' => ['groups' => ['list', 'show'], 'embed' => true],
            ],
            'security' => [
                'list' => AccessRole::PUBLIC,
                'show' => AccessRole::PUBLIC,
            ],
            'order' => ['allowed' => ['uid'], 'default' => ['uid' => 'asc']],
        ]);
        $this->registerResource('free-articles', [
            'general' => [
                'table' => 'tx_myext_domain_model_article',
                'resourceName' => 'free-articles',
                'resourceType' => 'FreeArticle',
                'operations' => ['list', 'show'],
            ],
            'columns' => [
                'title' => ['groups' => ['list', 'show']],
                'categories' => ['groups' => ['list', 'show'], 'embed' => true],
            ],
            'filters' => [
                'title' => ExactFilter::class,
            ],
            'security' => [
                'list' => AccessRole::PUBLIC,
                'show' => AccessRole::PUBLIC,
            ],
            'order' => ['allowed' => ['uid'], 'default' => ['uid' => 'asc']],
        ]);
    }

    #[Test]
    public function listReturnsOnlyRecordsInTheLanguageOrInAllLanguages(): void
    {
        $body = $this->decodeResponseBody($this->executeApiRequest('/de/api/free-categories'));

        self::assertSame(
            ['/api/free-categories/1300' => 'Frei Eins', '/api/free-categories/1301' => 'Frei Zwei', '/api/free-categories/1360' => 'Nur Deutsch', '/api/free-categories/1370' => 'Alle Sprachen'],
            array_column($body['hydra:member'], 'title', '@id'),
        );
        self::assertSame(4, $body['hydra:totalItems']);
    }

    #[Test]
    public function pagesAndTotalCountOnlyRecordsInTheLanguage(): void
    {
        $body = $this->decodeResponseBody($this->executeApiRequest('/de/api/free-categories', ['itemsPerPage' => 2, 'page' => 2]));

        self::assertSame(['Nur Deutsch', 'Alle Sprachen'], array_column($body['hydra:member'], 'title'));
        self::assertSame(4, $body['hydra:totalItems']);
    }

    #[Test]
    public function defaultLanguageIsUnaffected(): void
    {
        $body = $this->decodeResponseBody($this->executeApiRequest('/api/free-categories'));

        self::assertSame(['Free One', 'Free Two', 'Free Three', 'Free Four', 'Alle Sprachen'], array_column($body['hydra:member'], 'title'));
        self::assertSame(5, $body['hydra:totalItems']);
    }

    #[Test]
    public function showReturnsTheTranslationUnderTheDefaultLanguageUid(): void
    {
        $response = $this->executeApiRequest('/de/api/free-categories/1300');
        $body = $this->decodeResponseBody($response);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('/api/free-categories/1300', $body['@id']);
        self::assertSame('Frei Eins', $body['title']);
    }

    #[Test]
    public function showReturnsARecordThatExistsOnlyInTheLanguage(): void
    {
        $response = $this->executeApiRequest('/de/api/free-categories/1360');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('Nur Deutsch', $this->decodeResponseBody($response)['title']);
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function recordsWithoutVisibleTranslation(): iterable
    {
        yield 'untranslated' => [1302];
        yield 'translation hidden' => [1303];
    }

    #[Test]
    #[DataProvider('recordsWithoutVisibleTranslation')]
    public function showRespondsToARecordWithoutVisibleTranslationLikeToAMissingRecord(int $uid): void
    {
        $missing = $this->executeApiRequest('/de/api/free-categories/999999');
        $response = $this->executeApiRequest('/de/api/free-categories/' . $uid);

        self::assertSame(404, $missing->getStatusCode());
        self::assertSame(404, $response->getStatusCode());
        self::assertSame(
            str_replace('999999', (string)$uid, (string)$missing->getBody()),
            (string)$response->getBody(),
        );
    }

    #[Test]
    public function untranslatedRecordsDropOutOfEmbeddedRelations(): void
    {
        $body = $this->decodeResponseBody($this->executeApiRequest('/de/api/free-articles/1300'));

        self::assertSame('Freier Artikel', $body['title']);
        self::assertSame(['Frei Eins', 'Alle Sprachen'], array_column($body['categories'], 'title'));
    }

    #[Test]
    public function untranslatedRecordDropsOutOfAnEmbeddedSingleRelation(): void
    {
        $german = $this->decodeResponseBody($this->executeApiRequest('/de/api/free-categories/1301'));
        $english = $this->decodeResponseBody($this->executeApiRequest('/api/free-categories/1301'));

        self::assertSame('Free Three', $english['parent']['title'] ?? null);
        self::assertNull($german['parent']);
    }

    /**
     * Core overlays pages along the fallback chain whatever the fallbackType is
     * (pages_free.csv: 1400 is translated, 1401 is not).
     */
    #[Test]
    public function untranslatedPagesFallBackToTheDefaultLanguage(): void
    {
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/pages_free.csv');
        $this->registerResource('free-pages', [
            'general' => [
                'table' => 'pages',
                'resourceName' => 'free-pages',
                'resourceType' => 'FreePage',
                'operations' => ['list', 'show'],
                'storagePid' => 1,
            ],
            'columns' => [
                'title' => ['groups' => ['list', 'show']],
            ],
            'security' => [
                'list' => AccessRole::PUBLIC,
                'show' => AccessRole::PUBLIC,
            ],
            'order' => ['allowed' => ['uid'], 'default' => ['uid' => 'asc']],
        ]);

        $list = $this->decodeResponseBody($this->executeApiRequest('/de/api/free-pages'));
        $show = $this->executeApiRequest('/de/api/free-pages/1401');

        self::assertSame(['Freie Seite', 'Free Page Untranslated'], array_column($list['hydra:member'], 'title'));
        self::assertSame(2, $list['hydra:totalItems']);
        self::assertSame(200, $show->getStatusCode());
        self::assertSame('Free Page Untranslated', $this->decodeResponseBody($show)['title']);
    }

    #[Test]
    public function listOfOnlyUntranslatedRecordsIsEmpty(): void
    {
        $body = $this->decodeResponseBody($this->executeApiRequest('/de/api/free-articles', ['title' => 'Free Article Untranslated']));

        self::assertSame([], $body['hydra:member']);
        self::assertSame(0, $body['hydra:totalItems']);
    }

    /**
     * tt_content_time_transitions.csv: of the text elements, only 706 is translated,
     * by 707, which starts 300 seconds after self::NOW.
     */
    #[Test]
    public function cachedListExpiresWhenATranslationStarts(): void
    {
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/tt_content_time_transitions.csv');
        $this->get(CacheManager::class)->getCache('tca_api')->flush();
        $this->registerResource('free-content', [
            'general' => [
                'table' => 'tt_content',
                'resourceName' => 'free-content',
                'resourceType' => 'FreeContent',
                'operations' => ['list', 'show'],
                'storagePid' => 1,
            ],
            'columns' => [
                'header' => ['groups' => ['list', 'show']],
            ],
            'filters' => [
                'CType' => ExactFilter::class,
            ],
            'order' => ['allowed' => ['uid'], 'default' => ['uid' => 'asc']],
            'cache' => ['enabled' => true, 'lifetime' => 3600],
        ]);
        $clock = [$GLOBALS['EXEC_TIME'], $GLOBALS['SIM_EXEC_TIME'], $GLOBALS['SIM_ACCESS_TIME'], GeneralUtility::makeInstance(Context::class)->getAspect('date')];

        try {
            self::assertSame(['MISS', []], $this->headersAt('/de/api/free-content?CType=text', 0));
            self::assertSame(['HIT', []], $this->headersAt('/de/api/free-content?CType=text', 299));
            self::assertSame(['MISS', ['Später übersetzt']], $this->headersAt('/de/api/free-content?CType=text', 301));
            self::assertSame(404, $this->requestAt('/de/api/free-content/700', 301)->getStatusCode());
        } finally {
            [$GLOBALS['EXEC_TIME'], $GLOBALS['SIM_EXEC_TIME'], $GLOBALS['SIM_ACCESS_TIME'], $date] = $clock;
            GeneralUtility::makeInstance(Context::class)->setAspect('date', $date);
        }
    }

    /**
     * @return array{string, list<string>}
     */
    private function headersAt(string $path, int $secondsLater): array
    {
        $response = $this->requestAt($path, $secondsLater);
        $body = $this->decodeResponseBody($response);

        return [$response->getHeaderLine('X-TCA-API-Cache'), array_column($body['hydra:member'], 'header')];
    }

    private function requestAt(string $path, int $secondsLater): ResponseInterface
    {
        $time = 1893456000 + $secondsLater;
        $GLOBALS['EXEC_TIME'] = $time;
        $GLOBALS['SIM_EXEC_TIME'] = $time;
        $GLOBALS['SIM_ACCESS_TIME'] = $time - $time % 60;
        GeneralUtility::makeInstance(Context::class)->setAspect('date', new DateTimeAspect(new \DateTimeImmutable('@' . $time)));

        return $this->executeApiRequest($path);
    }
}
