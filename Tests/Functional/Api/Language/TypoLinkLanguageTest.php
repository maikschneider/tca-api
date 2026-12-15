<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApi\Tests\Functional\Api\Language;

use MaikSchneider\TcaApi\Configuration\ColumnDefinition;
use MaikSchneider\TcaApi\Serializer\Processing\LinkLanguageResolver;
use MaikSchneider\TcaApi\Serializer\Processing\RouteEnhancerProcessor;
use MaikSchneider\TcaApi\Serializer\Processing\TypoLinkProcessor;
use MaikSchneider\TcaApi\Tests\Functional\ApiFunctionalTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Context\VisibilityAspect;
use TYPO3\CMS\Core\Context\WorkspaceAspect;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Site\SiteFinder;

/**
 * Page links follow the language of the API request.
 *
 * Site "main" (http://localhost/) has English (0), German (1, /de/) and Swiss
 * German (2, /de-ch/, falls back to 1 and 0), strict Austrian German (3, /de-at/,
 * falls back to 1) and Liechtenstein German (4, /de-li/, falls back to 1). Site
 * "other" (http://other.localhost/) has English, German and a disabled Austrian
 * German.
 *
 *   Page 900 /about    (main),  DE /ueber-uns
 *   Page 902 /imprint  (main),  no DE, hidden if not translated
 *   Page 903 /team     (main),  no DE
 *   Page 904 /internal (main),  no DE, hidden in the default language
 *   Page 905 /shop     (main),  DE /laden, hidden in the default language
 *   Page 907 /events   (main),  DE /veranstaltungen only in workspace 1
 *   Page 920 /news     (main),  DE /neuigkeiten hidden
 *   Page 922 /jobs     (main),  DE /stellen, deleted in workspace 1
 *   Page 925 /blog     (main),  DE /blog-de, hidden in workspace 1
 *   Page 928 /archive  (main),  DE /archiv, hidden
 *   Page 930 /press    (main),  DE /presse, hidden live, visible in workspace 1
 *   Page 935 /sale     (main),  DE /angebot, expired
 *   Page 911 /contact  (other), DE /kontakt
 */
final class TypoLinkLanguageTest extends ApiFunctionalTestCase
{
    protected array $pathsToLinkInTestInstance = [
        'typo3conf/ext/tca_api/Tests/Functional/Fixtures/Sites_LinkLanguage' => 'typo3conf/sites',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/pages.csv');
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/pages_link_language.csv');
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/articles_link_language.csv');

        $this->registerResource('link-articles', [
            'general' => [
                'table' => 'tx_myext_domain_model_article',
                'resourceName' => 'link-articles',
                'resourceType' => 'Article',
                'operations' => ['list', 'show'],
            ],
            'columns' => [
                'article_url' => ['groups' => ['list', 'show']],
            ],
            'virtualProperties' => [
                'contactUrl' => [
                    'groups' => ['show'],
                    'processor' => RouteEnhancerProcessor::class,
                    'route' => ['pid' => 911],
                ],
            ],
        ]);
    }

    public static function linkProvider(): \Generator
    {
        yield 'default language, same site' => ['', 7800, 'http://localhost/about'];
        yield 'German, same site' => ['/de', 7800, 'http://localhost/de/ueber-uns'];
        yield 'default language, other site' => ['', 7801, 'http://other.localhost/contact'];
        yield 'German, other site' => ['/de', 7801, 'http://other.localhost/de/kontakt'];
        yield 'language missing on other site, its fallback applies' => ['/de-ch', 7801, 'http://other.localhost/de/kontakt'];
        yield '_language in the link wins' => ['/de', 7802, 'http://localhost/about'];
        yield 'L=0 in the link wins' => ['/de', 7803, 'http://localhost/about'];
        yield 'L=1 in the link wins' => ['', 7804, 'http://localhost/de/ueber-uns'];
        yield 'untranslated page, default language' => ['', 7805, 'http://localhost/imprint'];
        yield 'untranslated page hidden if not translated is not linked' => ['/de', 7805, null];
        yield 'untranslated page, German falls back' => ['/de', 7806, 'http://localhost/de/team'];
    }

    #[Test]
    #[DataProvider('linkProvider')]
    public function pageLinkFollowsRequestLanguage(string $languageBase, int $uid, ?string $expected): void
    {
        $body = $this->decodeResponseBody($this->executeApiRequest($languageBase . '/api/link-articles/' . $uid));

        self::assertSame($expected, $body['article_url']);
    }

    #[Test]
    public function pageLinkFollowsTheXLocaleHeader(): void
    {
        $body = $this->decodeResponseBody($this->executeApiRequestWithHeaders('/api/link-articles/7800', ['X-Locale' => '1']));

        self::assertSame('http://localhost/de/ueber-uns', $body['article_url']);
    }

    #[Test]
    public function routeToOtherSiteUsesThatSitesLanguage(): void
    {
        $body = $this->decodeResponseBody($this->executeApiRequest('/de-ch/api/link-articles/7800'));

        self::assertSame('http://other.localhost/de/kontakt', $body['contactUrl']);
    }

    #[Test]
    public function processorReadsLanguageFromContextRequest(): void
    {
        unset($GLOBALS['TYPO3_REQUEST']);
        $german  = $this->get(SiteFinder::class)->getSiteByIdentifier('main')->getLanguageById(1);
        $request = (new ServerRequest('http://localhost/de/api/link-articles/7800'))->withAttribute('tca_api.language', $german);

        $url = $this->get(TypoLinkProcessor::class)->process(
            't3://page?uid=900',
            new ColumnDefinition(groups: null),
            ['serializedRow' => [], 'rawRow' => [], 'request' => $request],
        );

        self::assertSame('http://localhost/de/ueber-uns', $url);
    }

    public static function fallbackChainProvider(): \Generator
    {
        yield 'strict language, page translated into its fallback' => [3, 't3://page?uid=900', 'http://localhost/de-at/ueber-uns'];
        yield 'strict language, no translated fallback' => [3, 't3://page?uid=903', null];
        yield 'fallback language, no translated fallback' => [4, 't3://page?uid=903', null];
        yield 'fallback to the default language of a page hidden in it' => [1, 't3://page?uid=904', null];
        yield 'fallback to a translation of a page hidden in the default language' => [2, 't3://page?uid=905', 'http://localhost/de-ch/laden'];
        yield 'disabled language on the target site is skipped' => [3, 't3://page?uid=911', 'http://other.localhost/de/kontakt'];
        yield 'fallback translation that exists only in a workspace' => [4, 't3://page?uid=907', null];
    }

    #[Test]
    #[DataProvider('fallbackChainProvider')]
    public function pageLinkFollowsTheFallbackChainLikeTheFrontend(int $languageId, string $link, ?string $expected): void
    {
        unset($GLOBALS['TYPO3_REQUEST']);
        $language = $this->get(SiteFinder::class)->getSiteByIdentifier('main')->getLanguageById($languageId);
        $request  = (new ServerRequest('http://localhost/api/link-articles/7800'))->withAttribute('tca_api.language', $language);

        $url = $this->get(TypoLinkProcessor::class)->process(
            $link,
            new ColumnDefinition(groups: null),
            ['serializedRow' => [], 'rawRow' => [], 'request' => $request],
        );

        self::assertSame($expected, $url);
    }

    public static function previewProvider(): \Generator
    {
        yield 'draft fallback translation in its workspace' => [1, false, 4, 't3://page?uid=907', 'http://localhost/de-li/veranstaltungen'];
        yield 'hidden fallback translation' => [0, false, 4, 't3://page?uid=920', null];
        yield 'hidden fallback translation with hidden pages shown' => [0, true, 4, 't3://page?uid=920', 'http://localhost/de-li/neuigkeiten'];
        yield 'fallback translation, live' => [0, false, 3, 't3://page?uid=922', 'http://localhost/de-at/stellen'];
        yield 'fallback translation deleted in the workspace' => [1, false, 3, 't3://page?uid=922', null];
        yield 'fallback translation hidden in the workspace' => [1, false, 3, 't3://page?uid=925', null];
        yield 'fallback translation hidden in the workspace with hidden pages shown' => [1, true, 3, 't3://page?uid=925', 'http://localhost/de-at/blog-de'];
        yield 'fallback translation of a hidden page' => [0, false, 3, 't3://page?uid=928', null];
        yield 'fallback translation of a page hidden live' => [0, false, 3, 't3://page?uid=930', null];
        yield 'fallback translation of a page visible in the workspace' => [1, false, 3, 't3://page?uid=930', 'http://localhost/de-at/presse'];
    }

    #[Test]
    #[DataProvider('previewProvider')]
    public function pageLinkFollowsThePreviewContext(int $workspaceId, bool $includeHiddenPages, int $languageId, string $link, ?string $expected): void
    {
        unset($GLOBALS['TYPO3_REQUEST']);
        $this->get(Context::class)->setAspect('workspace', new WorkspaceAspect($workspaceId));
        $this->get(Context::class)->setAspect('visibility', new VisibilityAspect($includeHiddenPages));
        $language = $this->get(SiteFinder::class)->getSiteByIdentifier('main')->getLanguageById($languageId);
        $request  = (new ServerRequest('http://localhost/api/link-articles/7800'))->withAttribute('tca_api.language', $language);

        $url = $this->get(TypoLinkProcessor::class)->process(
            $link,
            new ColumnDefinition(groups: null),
            ['serializedRow' => [], 'rawRow' => [], 'request' => $request],
        );

        self::assertSame($expected, $url);
    }

    #[Test]
    public function availabilityFollowsAVisibilityChangeWithinTheRequest(): void
    {
        $context  = $this->get(Context::class);
        $resolver = $this->get(LinkLanguageResolver::class);
        $language = $this->get(SiteFinder::class)->getSiteByIdentifier('main')->getLanguageById(4);
        $request  = new ServerRequest('http://localhost/api/link-articles/7800');

        $context->setAspect('visibility', new VisibilityAspect(false, false, false, true));
        self::assertTrue($resolver->isPageAvailable(935, $language, $request));
        $context->setAspect('visibility', new VisibilityAspect());
        self::assertFalse($resolver->isPageAvailable(935, $language, $request));
    }

    #[Test]
    public function hidingTheLinkedTranslationRefreshesTheCachedResponse(): void
    {
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/be_users.csv');
        $GLOBALS['LANG'] = $this->get(LanguageServiceFactory::class)
            ->createFromUserPreferences($this->setUpBackendUser(2));
        $this->registerResource('link-articles', [
            'general' => [
                'table' => 'tx_myext_domain_model_article',
                'resourceName' => 'link-articles',
                'resourceType' => 'Article',
                'operations' => ['show'],
            ],
            'columns' => ['article_url' => ['groups' => ['show']]],
            'cache' => ['enabled' => true, 'lifetime' => 3600],
        ]);
        $this->executeApiRequest('/de/api/link-articles/7801');
        $cached = $this->executeApiRequest('/de/api/link-articles/7800');
        self::assertSame('http://localhost/de/ueber-uns', $this->decodeResponseBody($cached)['article_url']);

        $dataHandler = $this->get(DataHandler::class);
        $dataHandler->start(['pages' => [901 => ['hidden' => 1]]], []);
        $dataHandler->process_datamap();

        $response = $this->executeApiRequest('/de/api/link-articles/7800');
        self::assertSame('MISS', $response->getHeaderLine('X-TCA-API-Cache'));
        self::assertSame('http://localhost/de/about', $this->decodeResponseBody($response)['article_url']);
        self::assertSame('HIT', $this->executeApiRequest('/de/api/link-articles/7801')->getHeaderLine('X-TCA-API-Cache'));
    }

    #[Test]
    public function routeProcessorKeepsTheConfiguredLanguageWithoutRequestLanguage(): void
    {
        unset($GLOBALS['TYPO3_REQUEST']);

        $url = $this->get(RouteEnhancerProcessor::class)->process(
            null,
            ColumnDefinition::fromArray(['route' => ['pid' => 911, 'parameters' => ['_language' => 1]]]),
            ['serializedRow' => [], 'rawRow' => []],
        );

        self::assertSame('http://other.localhost/de/kontakt', $url);
    }

    #[Test]
    public function routeProcessorReadsLanguageFromContextRequest(): void
    {
        unset($GLOBALS['TYPO3_REQUEST']);
        $german  = $this->get(SiteFinder::class)->getSiteByIdentifier('main')->getLanguageById(1);
        $request = (new ServerRequest('http://localhost/de/api/link-articles/7800'))->withAttribute('tca_api.language', $german);

        $url = $this->get(RouteEnhancerProcessor::class)->process(
            null,
            ColumnDefinition::fromArray(['route' => ['pid' => 911]]),
            ['serializedRow' => [], 'rawRow' => [], 'request' => $request],
        );

        self::assertSame('http://other.localhost/de/kontakt', $url);
    }
}
