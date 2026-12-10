<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApi\Tests\Functional\Api\Preview;

use MaikSchneider\TcaApi\Tests\Functional\ApiFunctionalTestCase;
use Psr\Http\Message\ResponseInterface;
use TYPO3\TestingFramework\Core\Functional\Framework\Frontend\InternalRequest;
use TYPO3\TestingFramework\Core\Functional\Framework\Frontend\InternalRequestContext;

/**
 * Translations in a preview under fallbackType free (German and French), on top of the
 * Preview/preview.csv records, see PreviewLanguageTest for the translations.
 */
final class PreviewFreeLanguageTest extends ApiFunctionalTestCase
{
    protected array $coreExtensionsToLoad = ['workspaces'];

    protected array $testExtensionsToLoad = [
        'tca_api',
        __DIR__ . '/../../Fixtures/Extensions/test_preview',
    ];

    protected array $pathsToLinkInTestInstance = [
        'typo3conf/ext/tca_api/Tests/Functional/Fixtures/Sites_MultiLanguage_Free' => 'typo3conf/sites',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/pages.csv');
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/be_users.csv');
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/sys_workspace.csv');
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/Preview/preview.csv');
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/Preview/preview_language.csv');

        $this->registerResource('preview-items', [
            'general' => [
                'table'        => 'tx_testpreview_item',
                'resourceName' => 'preview-items',
                'resourceType' => 'PreviewItem',
                'operations'   => ['list', 'show'],
                'storagePid'   => 1,
                'preview'      => true,
            ],
            'columns' => [
                'title' => ['groups' => ['list', 'show']],
            ],
            'order' => [
                'allowed' => ['uid'],
                'default' => ['uid' => 'asc'],
            ],
        ]);
    }

    public function testLiveListsTranslatedRecordsOnly(): void
    {
        $body = $this->decodeResponseBody($this->request('/de/api/preview-items', false));

        self::assertSame([1 => 'Live DE', 8 => 'Deleted DE'], array_column($body['hydra:member'], 'title', 'uid'));
    }

    public function testPreviewListsRecordsTranslatedInTheWorkspace(): void
    {
        $body = $this->decodeResponseBody($this->request('/de/api/preview-items', true));

        self::assertSame([1 => 'Live DE in workspace', 6 => 'Changed DE new in workspace'], array_column($body['hydra:member'], 'title', 'uid'));
    }

    /** The translation of record 1 is deleted in the workspace. */
    public function testPreviewDropsARecordWhoseTranslationIsDeletedInTheWorkspace(): void
    {
        $live = $this->decodeResponseBody($this->request('/fr/api/preview-items?itemsPerPage=1', false));
        $preview = $this->decodeResponseBody($this->request('/fr/api/preview-items?itemsPerPage=1', true));

        self::assertSame([1], array_column($live['hydra:member'], 'uid'));
        self::assertSame(2, $live['hydra:totalItems']);
        self::assertSame([6], array_column($preview['hydra:member'], 'uid'));
        self::assertSame(1, $preview['hydra:totalItems']);
        self::assertSame(404, $this->request('/fr/api/preview-items/1', true)->getStatusCode());
    }

    /** Record 13 and its translation 40 are moved to page 1 in the workspace (pointers 14 and 41). */
    public function testPreviewListsATranslatedRecordMovedInTheWorkspace(): void
    {
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/Preview/preview_language_moved.csv');

        $live = $this->decodeResponseBody($this->request('/de/api/preview-items', false));
        $preview = $this->decodeResponseBody($this->request('/de/api/preview-items', true));

        self::assertArrayNotHasKey(13, array_column($live['hydra:member'], 'title', 'uid'));
        self::assertSame('Moved here DE', array_column($preview['hydra:member'], 'title', 'uid')[13] ?? null);
        self::assertSame(3, $preview['hydra:totalItems']);
    }

    private function request(string $path, bool $preview): ResponseInterface
    {
        $request = new InternalRequest('http://localhost' . $path);
        if ($preview) {
            $request = $request->withAddedHeader('X-TCA-API-Preview', '1');
        }

        return $this->executeFrontendSubRequest($request, (new InternalRequestContext())->withBackendUserId(2)->withWorkspaceId(1));
    }
}
