<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApi\Tests\Functional\Api\Language;

use MaikSchneider\TcaApi\Configuration\ColumnDefinition;
use MaikSchneider\TcaApi\Serializer\Processing\RichTextProcessor;
use MaikSchneider\TcaApi\Tests\Functional\ApiFunctionalTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Core\SystemEnvironmentBuilder;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Site\SiteFinder;

/**
 * Rich text links follow the language of the API request like the frontend.
 * Sites and pages: see TypoLinkLanguageTest.
 */
final class RichTextLanguageTest extends ApiFunctionalTestCase
{
    protected array $testExtensionsToLoad = [
        'tca_api',
        __DIR__ . '/../../Fixtures/Extensions/test_richtext',
    ];

    protected array $pathsToLinkInTestInstance = [
        'typo3conf/ext/tca_api/Tests/Functional/Fixtures/Sites_LinkLanguage' => 'typo3conf/sites',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/pages.csv');
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/pages_link_language.csv');
        $this->getConnectionPool()->getConnectionForTable('tx_myext_domain_model_article')->insert('tx_myext_domain_model_article', [
            'uid' => 1,
            'pid' => 1,
            'title' => 'Rich text links',
            'teaser' => '<a href="t3://page?uid=900">about</a> <a href="t3://page?uid=902">imprint</a> <a href="t3://page?uid=911">contact</a>',
        ]);
        $this->registerResource('richtext-articles', [
            'general' => [
                'table' => 'tx_myext_domain_model_article',
                'resourceName' => 'richtext-articles',
                'resourceType' => 'RichTextArticle',
                'operations' => ['show'],
            ],
            'columns' => ['teaser' => ['groups' => ['show']]],
        ]);
    }

    public static function requestLanguageProvider(): \Generator
    {
        yield 'default language' => [
            '/api/richtext-articles/1',
            [],
            '<a href="http://localhost/about">about</a> <a href="http://localhost/imprint">imprint</a> <a href="http://other.localhost/contact">contact</a>',
        ];
        yield 'German, untranslated page hidden if not translated is unwrapped' => [
            '/de/api/richtext-articles/1',
            [],
            '<a href="http://localhost/de/ueber-uns">about</a> imprint <a href="http://other.localhost/de/kontakt">contact</a>',
        ];
        yield 'German via X-Locale' => [
            '/api/richtext-articles/1',
            ['X-Locale' => '1'],
            '<a href="http://localhost/de/ueber-uns">about</a> imprint <a href="http://other.localhost/de/kontakt">contact</a>',
        ];
    }

    /**
     * @param array<string, string> $headers
     */
    #[Test]
    #[DataProvider('requestLanguageProvider')]
    public function linksFollowRequestLanguage(string $path, array $headers, string $expected): void
    {
        $response = $headers === [] ? $this->executeApiRequest($path) : $this->executeApiRequestWithHeaders($path, $headers);

        self::assertSame($expected, $this->decodeResponseBody($response)['teaser']);
    }

    public static function fallbackChainProvider(): \Generator
    {
        yield 'strict language, page translated into its fallback' => [3, 900, '<a href="http://localhost/de-at/ueber-uns">link</a>'];
        yield 'strict language, no translated fallback' => [3, 903, 'link'];
        // The frontend typolink links these, although the page is not served in the
        // language; TypoLinkProcessor for type=link columns returns null instead.
        yield 'fallback language, no translated fallback, linked like the frontend typolink' => [4, 903, '<a href="http://localhost/de-li/team">link</a>'];
        yield 'page hidden in the default language, linked like the frontend typolink' => [1, 904, '<a href="http://localhost/de/internal">link</a>'];
        yield 'fallback to a translation of a page hidden in the default language' => [2, 905, '<a href="http://localhost/de-ch/laden">link</a>'];
        yield 'untranslated page, German falls back to the default language' => [1, 903, '<a href="http://localhost/de/team">link</a>'];
    }

    #[Test]
    #[DataProvider('fallbackChainProvider')]
    public function linksFollowTheFallbackChainOfTheRequestLanguage(int $languageId, int $pageId, string $expected): void
    {
        $site = $this->get(SiteFinder::class)->getSiteByIdentifier('main');
        $request = (new ServerRequest('http://localhost/api/richtext-articles/1'))
            ->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_FE)
            ->withAttribute('site', $site)
            ->withAttribute('language', $site->getLanguageById($languageId));

        $html = $this->get(RichTextProcessor::class)->process(
            '<a href="t3://page?uid=' . $pageId . '">link</a>',
            new ColumnDefinition(groups: null),
            ['serializedRow' => [], 'rawRow' => [], 'request' => $request],
        );

        self::assertSame($expected, $html);
    }
}
