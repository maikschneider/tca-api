<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApi\Tests\Functional\Api\Serialization;

use MaikSchneider\TcaApi\Configuration\ColumnDefinition;
use MaikSchneider\TcaApi\Serializer\Processing\RichTextProcessor;
use MaikSchneider\TcaApi\Tests\Functional\ApiFunctionalTestCase;
use TYPO3\CMS\Core\Core\SystemEnvironmentBuilder;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Information\Typo3Version;
use TYPO3\CMS\Core\Log\LogLevel;
use TYPO3\CMS\Core\Log\Writer\FileWriter;
use TYPO3\CMS\Core\Site\Entity\Site;

/**
 * The test_failing_page_record fixture throws while TYPO3 creates the record of
 * page 2, which the page link builder does for every page link since TYPO3 14.
 */
final class RichTextFailingLinkTest extends ApiFunctionalTestCase
{
    private const ARTICLE_TABLE = 'tx_myext_domain_model_article';
    private const LOG_FILE = 'typo3temp/var/log/richtext-failing-link.log';

    protected array $testExtensionsToLoad = [
        'tca_api',
        __DIR__ . '/../../Fixtures/Extensions/test_richtext',
        __DIR__ . '/../../Fixtures/Extensions/test_failing_page_record',
    ];

    protected array $pathsToLinkInTestInstance = [
        'typo3conf/ext/tca_api/Tests/Functional/Fixtures/Sites' => 'typo3conf/sites',
    ];

    protected function setUp(): void
    {
        $this->configurationToUseInTestInstance['LOG']['MaikSchneider']['TcaApi']['Serializer']['Processing']['RichTextProcessor']['writerConfiguration'] = [
            LogLevel::WARNING => [FileWriter::class => ['logFile' => self::LOG_FILE]],
        ];
        parent::setUp();
        if ((new Typo3Version())->getMajorVersion() < 14) {
            self::markTestSkipped('The page link builder creates no page record before TYPO3 14.');
        }
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/pages.csv');
        $this->getConnectionPool()->getConnectionForTable('pages')
            ->insert('pages', ['uid' => 2, 'pid' => 1, 'title' => 'Failing', 'slug' => '/failing', 'doktype' => 1, 'perms_everybody' => 1]);
    }

    public function testFailingLinkLeavesTheRestOfTheField(): void
    {
        $this->getConnectionPool()->getConnectionForTable(self::ARTICLE_TABLE)->insert(self::ARTICLE_TABLE, [
            'uid' => 1,
            'pid' => 1,
            'title' => 'Rich text',
            'teaser' => '<p><a href="t3://page?uid=1">home</a>, <a href="t3://page?uid=2" class="internal">failing</a> and <a href="t3://page?uid=1">home again</a></p>',
        ]);
        $this->registerResource('richtext-articles', [
            'general' => [
                'table' => self::ARTICLE_TABLE,
                'resourceName' => 'richtext-articles',
                'resourceType' => 'RichTextArticle',
            ],
            'columns' => ['teaser' => ['groups' => ['show']]],
        ]);

        $response = $this->executeApiRequest('/_api/richtext-articles/1');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(
            '<p><a href="http://localhost/">home</a>, failing and <a href="http://localhost/">home again</a></p>',
            $this->decodeResponseBody($response)['teaser'],
        );
        $log = (string)file_get_contents($this->instancePath . '/' . self::LOG_FILE);
        self::assertStringContainsString('[WARNING]', $log);
        self::assertStringContainsString('"table":"' . self::ARTICLE_TABLE . '"', $log);
        self::assertStringContainsString('"uid":1', $log);
        self::assertStringContainsString('"column":"teaser"', $log);
        self::assertStringContainsString('"link":"t3://page?uid=2"', $log);
        self::assertStringContainsString('Setup array has not been initialized.', $log);
    }

    public function testFailingLinkIsRethrownWhenTheRequestedSiteIsInDebugMode(): void
    {
        $GLOBALS['TYPO3_REQUEST'] = $this->requestForSite(debugMode: false);

        $this->expectExceptionCode(1700841298);

        $this->processFailingLink($this->requestForSite(debugMode: true));
    }

    public function testFailingLinkIsUnwrappedWhenTheRequestedSiteIsNotInDebugMode(): void
    {
        $GLOBALS['TYPO3_REQUEST'] = $this->requestForSite(debugMode: true);

        self::assertSame(
            '<a href="http://localhost/">home</a> failing',
            $this->processFailingLink($this->requestForSite(debugMode: false)),
        );
    }

    private function processFailingLink(ServerRequest $request): mixed
    {
        return $this->get(RichTextProcessor::class)->process(
            '<a href="t3://page?uid=1">home</a> <a href="t3://page?uid=2">failing</a>',
            new ColumnDefinition(groups: null),
            ['serializedRow' => [], 'rawRow' => ['uid' => 1], 'request' => $request, 'table' => self::ARTICLE_TABLE, 'column' => 'teaser'],
        );
    }

    private function requestForSite(bool $debugMode): ServerRequest
    {
        $site = new Site('main', 1, [
            'base' => 'http://localhost/',
            'languages' => [['languageId' => 0, 'title' => 'English', 'locale' => 'en_US', 'base' => '/']],
            'settings' => ['tca_api' => ['debugMode' => $debugMode]],
        ]);

        return (new ServerRequest('http://localhost/_api/richtext-articles/1'))
            ->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_FE)
            ->withAttribute('site', $site)
            ->withAttribute('language', $site->getDefaultLanguage());
    }
}
