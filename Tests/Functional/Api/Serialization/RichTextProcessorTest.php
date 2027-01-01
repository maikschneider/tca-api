<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApi\Tests\Functional\Api\Serialization;

use MaikSchneider\TcaApi\Serializer\Processing\RichTextProcessor;
use MaikSchneider\TcaApi\Tests\Functional\ApiFunctionalTestCase;

/**
 * The test_richtext fixture adds a rich text column (teaser) and a plain text
 * column (plain_notes) to articles.
 */
final class RichTextProcessorTest extends ApiFunctionalTestCase
{
    private const ARTICLE_TABLE = 'tx_myext_domain_model_article';

    protected array $testExtensionsToLoad = [
        'tca_api',
        __DIR__ . '/../../Fixtures/Extensions/test_richtext',
    ];

    protected array $pathsToLinkInTestInstance = [
        'typo3conf/ext/tca_api/Tests/Functional/Fixtures/Sites' => 'typo3conf/sites',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/pages.csv');
    }

    public function testPageLinkResolvesAndKeepsAnchorAttributes(): void
    {
        $this->insertArticle(['teaser' => '<p>See <a href="t3://page?uid=1" title="Home" class="internal">home</a>.</p>']);
        $this->registerArticleResource();

        self::assertSame(
            '<p>See <a href="http://localhost/" title="Home" class="internal">home</a>.</p>',
            $this->fetchArticle()['teaser'],
        );
    }

    public function testEncodedQueryStringStaysEncoded(): void
    {
        $this->insertArticle(['teaser' => '<a href="t3://page?uid=1&amp;foo=bar#top">home</a>']);
        $this->registerArticleResource();

        self::assertMatchesRegularExpression(
            '#^<a href="http://localhost/\\?foo=bar&amp;cHash=[0-9a-f]+\\#top">home</a>$#',
            $this->fetchArticle()['teaser'],
        );
    }

    public function testLinkToMissingPageIsUnwrapped(): void
    {
        $this->insertArticle(['teaser' => '<p>Gone: <a href="t3://page?uid=999">old page</a></p>']);
        $this->registerArticleResource();

        self::assertSame('<p>Gone: old page</p>', $this->fetchArticle()['teaser']);
    }

    public function testLinksWithoutTypolinkStayAsStored(): void
    {
        $html = '<p><a href="https://example.com/?a=1&amp;b=2">external</a> <a href="mailto:info@example.com">mail</a> <a href="#top">anchor</a></p>';
        $this->insertArticle(['teaser' => $html]);
        $this->registerArticleResource();

        self::assertSame($html, $this->fetchArticle()['teaser']);
    }

    public function testFileLinkResolves(): void
    {
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/sys_file.csv');
        $this->insertArticle(['teaser' => '<a href="t3://file?uid=2">document</a>']);
        $this->registerArticleResource();

        self::assertSame('<a href="http://localhost/fileadmin/user_upload/document.pdf">document</a>', $this->fetchArticle()['teaser']);
    }

    public function testLinkToMissingFileIsUnwrapped(): void
    {
        $this->insertArticle(['teaser' => '<p><a href="t3://file?uid=999">file</a></p>']);
        $this->registerArticleResource();

        self::assertSame('<p>file</p>', $this->fetchArticle()['teaser']);
    }

    public function testLinkToFolderInMissingStorageIsUnwrapped(): void
    {
        $this->insertArticle(['teaser' => '<p><a href="t3://folder?storage=999&amp;identifier=/missing/">folder</a></p>']);
        $this->registerArticleResource();

        self::assertSame('<p>folder</p>', $this->fetchArticle()['teaser']);
    }

    public function testStoredTargetWinsOverThePageTarget(): void
    {
        $this->getConnectionPool()->getConnectionForTable('pages')->update('pages', ['target' => '_top'], ['uid' => 1]);
        $this->insertArticle(['teaser' => '<a href="t3://page?uid=1" target="_blank">home</a> <a href="t3://page?uid=1">top</a>']);
        $this->registerArticleResource();

        self::assertSame(
            '<a href="http://localhost/" target="_blank">home</a> <a href="http://localhost/" target="_top">top</a>',
            $this->fetchArticle()['teaser'],
        );
    }

    public function testRecordLinkStaysAsStored(): void
    {
        $html = '<a href="t3://record?identifier=news&amp;uid=1">news</a>';
        $this->insertArticle(['teaser' => $html]);
        $this->registerArticleResource();

        self::assertSame($html, $this->fetchArticle()['teaser']);
    }

    public function testMarkupAroundLinksStaysAsStored(): void
    {
        $html = '<p>Grüße&nbsp;aus <a href="t3://page?uid=1"><strong>Dresden</strong></a><br>&amp; &lt;mehr&gt; <img src="/a.png" alt="Logo"></p><ul><li>eins</li></ul>';
        $this->insertArticle(['teaser' => $html]);
        $this->registerArticleResource();

        self::assertSame(
            str_replace('t3://page?uid=1', 'http://localhost/', $html),
            $this->fetchArticle()['teaser'],
        );
    }

    public function testOnlyTheHrefAttributeIsResolved(): void
    {
        $html = '<a data-href="t3://page?uid=999" href="https://example.com/">external</a>';
        $this->insertArticle(['teaser' => $html]);
        $this->registerArticleResource();

        self::assertSame($html, $this->fetchArticle()['teaser']);
    }

    public function testAnchorsWithoutHrefValueStayAsStored(): void
    {
        $html = '<p><a id="top">anchor</a> <a href>empty</a> <a href="t3://page?uid=999">gone</a></p>';
        $this->insertArticle(['teaser' => $html]);
        $this->registerArticleResource();

        $equivalentSpellings = [
            '<p><a id="top">anchor</a> <a href>empty</a> gone</p>',
            '<p><a id="top">anchor</a> <a href="">empty</a> gone</p>',
        ];
        self::assertContains($this->fetchArticle()['teaser'], $equivalentSpellings);
    }

    public function testSingleQuotedHrefAfterQuotedAngleBracketResolves(): void
    {
        $this->insertArticle(['teaser' => "<a title=\"a > b\" href='t3://page?uid=1'>home</a>"]);
        $this->registerArticleResource();

        self::assertSame('<a title="a > b" href="http://localhost/">home</a>', $this->fetchArticle()['teaser']);
    }

    public function testClosingTagWithWhitespaceResolves(): void
    {
        $this->insertArticle(['teaser' => '<a href="t3://page?uid=1">home</a >']);
        $this->registerArticleResource();

        self::assertSame('<a href="http://localhost/">home</a>', $this->fetchArticle()['teaser']);
    }

    public function testUnquotedHrefGetsQuoted(): void
    {
        $this->insertArticle(['teaser' => '<a href=t3://page?uid=1 class=internal>home</a>']);
        $this->registerArticleResource();

        self::assertSame('<a href="http://localhost/" class="internal">home</a>', $this->fetchArticle()['teaser']);
    }

    public function testLargeLinkTextResolves(): void
    {
        $linkText = str_repeat('x', 1_100_000);
        $this->insertArticle(['teaser' => '<a href="t3://page?uid=1">' . $linkText . '</a>']);
        $this->registerArticleResource();

        self::assertSame('<a href="http://localhost/">' . $linkText . '</a>', $this->fetchArticle()['teaser']);
    }

    public function testLinkedPagesTagTheCachedResponse(): void
    {
        $this->insertArticle(['teaser' => '<a href="t3://page?uid=1">home</a> <a href="t3://page?uid=999">gone</a>']);
        $this->registerArticleResource(cache: true);

        $tags = explode(',', $this->executeApiRequest('/_api/richtext-articles/1')->getHeaderLine('X-Cache-Tags'));

        self::assertContains('pages_1', $tags);
        self::assertContains('pageId_1', $tags);
        self::assertContains('pages_999', $tags);
        self::assertContains('pageId_999', $tags);
    }

    public function testPlainTextColumnIsNotProcessed(): void
    {
        $this->insertArticle(['plain_notes' => '<a href="t3://page?uid=1">home</a>']);
        $this->registerArticleResource();

        self::assertSame('<a href="t3://page?uid=1">home</a>', $this->fetchArticle()['plain_notes']);
    }

    public function testOpenApiDescribesExplicitProcessorAsNullableString(): void
    {
        $this->registerArticleResource(['processor' => RichTextProcessor::class]);

        $spec = $this->decodeResponseBody($this->executeApiRequest('/_api/openapi.json'));

        self::assertSame(
            ['oneOf' => [['type' => 'string'], ['type' => 'null']]],
            $spec['components']['schemas']['RichTextArticleRead']['properties']['teaser'],
        );
    }

    /**
     * @param array<string, string> $values
     */
    private function insertArticle(array $values): void
    {
        $this->getConnectionPool()->getConnectionForTable(self::ARTICLE_TABLE)
            ->insert(self::ARTICLE_TABLE, ['uid' => 1, 'pid' => 1, 'title' => 'Rich text'] + $values);
    }

    /**
     * Declares its columns: default-mode column discovery is cached per table for the
     * whole PHP process, so the fixture's columns would be missing after other tests.
     *
     * @param array<string, mixed> $teaserConfig
     */
    private function registerArticleResource(array $teaserConfig = [], bool $cache = false): void
    {
        $this->registerResource('richtext-articles', [
            'general' => [
                'table' => self::ARTICLE_TABLE,
                'resourceName' => 'richtext-articles',
                'resourceType' => 'RichTextArticle',
            ],
            'columns' => [
                'teaser' => ['groups' => ['show']] + $teaserConfig,
                'plain_notes' => ['groups' => ['show']],
            ],
            'cache' => ['enabled' => $cache, 'lifetime' => 3600],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function fetchArticle(): array
    {
        $response = $this->executeApiRequest('/_api/richtext-articles/1');
        self::assertSame(200, $response->getStatusCode());

        return $this->decodeResponseBody($response);
    }
}
