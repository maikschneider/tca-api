<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApi\Tests\Functional\Api\Preview;

use MaikSchneider\TcaApi\Tests\Functional\ApiFunctionalTestCase;
use Psr\Http\Message\ResponseInterface;
use TYPO3\TestingFramework\Core\Functional\Framework\Frontend\InternalRequest;
use TYPO3\TestingFramework\Core\Functional\Framework\Frontend\InternalRequestContext;

/**
 * Translations in a preview: German (fallback to the default language) on top of
 * the Preview/preview.csv records. Translation 20 of record 1 is changed in
 * workspace 1 (version 21), record 6 gets a new translation there (22), and
 * record 8, deleted in the workspace, keeps a live translation (23). French
 * (strict) translates records 1 and 6; the one of record 1 is deleted in workspace 1.
 */
final class PreviewLanguageTest extends ApiFunctionalTestCase
{
    protected array $coreExtensionsToLoad = ['workspaces'];

    protected array $testExtensionsToLoad = [
        'tca_api',
        __DIR__ . '/../../Fixtures/Extensions/test_preview',
    ];

    protected array $pathsToLinkInTestInstance = [
        'typo3conf/ext/tca_api/Tests/Functional/Fixtures/Sites_MultiLanguage' => 'typo3conf/sites',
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

    public function testLiveTranslations(): void
    {
        $body = $this->decodeResponseBody($this->request('/de/api/preview-items', false));

        self::assertSame(
            [1 => 'Live DE', 6 => 'Changed', 8 => 'Deleted DE', 11 => 'Moved away'],
            array_column($body['hydra:member'], 'title', 'uid'),
        );
    }

    public function testPreviewOverlaysTranslationsWithTheirWorkspaceVersions(): void
    {
        $body = $this->decodeResponseBody($this->request('/de/api/preview-items', true));
        $titles = array_column($body['hydra:member'], 'title', 'uid');

        self::assertSame('Live DE in workspace', $titles[1]);
        self::assertSame('Changed DE new in workspace', $titles[6]);
        self::assertArrayNotHasKey(8, $titles);
        self::assertSame('New in workspace', $titles[10]);
    }

    /**
     * French uses strict fallback: the translation of record 1 is deleted in the
     * workspace, so record 1 leaves the result before the page is cut.
     */
    public function testPreviewPaginatesAfterTheStrictLanguageOverlay(): void
    {
        $live = $this->decodeResponseBody($this->request('/fr/api/preview-items?itemsPerPage=1', false));
        $preview = $this->decodeResponseBody($this->request('/fr/api/preview-items?itemsPerPage=1', true));

        self::assertSame([1], array_column($live['hydra:member'], 'uid'));
        self::assertSame(2, $live['hydra:totalItems']);
        self::assertSame([6], array_column($preview['hydra:member'], 'uid'));
        self::assertSame(1, $preview['hydra:totalItems']);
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
