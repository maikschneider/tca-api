<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApi\Tests\Functional\DataAccess;

use MaikSchneider\TcaApi\Configuration\ApiDefinition;
use MaikSchneider\TcaApi\DataAccess\DataRepository;
use MaikSchneider\TcaApi\Security\PreviewAspect;
use MaikSchneider\TcaApi\Tests\Functional\ApiFunctionalTestCase;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Context\VisibilityAspect;
use TYPO3\CMS\Core\Context\WorkspaceAspect;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Add-ons read through DataRepository without the API's preview authorization, so a
 * preview must check backend read access per record there too: a definition without
 * storage pids reads the whole table.
 */
final class DataRepositoryPreviewTest extends ApiFunctionalTestCase
{
    protected array $coreExtensionsToLoad = ['workspaces'];

    protected array $testExtensionsToLoad = [
        'tca_api',
        __DIR__ . '/../Fixtures/Extensions/test_preview',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__ . '/../Fixtures/pages.csv');
        $this->importCSVDataSet(__DIR__ . '/../Fixtures/be_users.csv');
        $this->importCSVDataSet(__DIR__ . '/../Fixtures/sys_workspace.csv');
        $this->importCSVDataSet(__DIR__ . '/../Fixtures/Preview/preview.csv');
        $this->importCSVDataSet(__DIR__ . '/../Fixtures/Preview/preview_relations.csv');
    }

    #[Test]
    public function previewOfAnUnreadableTableReadsLive(): void
    {
        $this->previewAs(340);

        $uids = $this->childUids();

        self::assertContains(201, $uids);
        self::assertNotContains(202, $uids);
        self::assertNull($this->findChild(202));
    }

    #[Test]
    public function previewOfRecordsOnAnUnreadablePageReadsLive(): void
    {
        $this->previewAs(344);

        $uids = $this->childUids();

        self::assertContains(202, $uids);
        self::assertContains(217, $uids);
        self::assertNotContains(216, $uids);
        self::assertNotNull($this->findChild(202));
        self::assertNotNull($this->findChild(217));
        self::assertNull($this->findChild(216));
    }

    #[Test]
    public function previewOfAnAdminReadsEveryPage(): void
    {
        $this->previewAs(342);

        self::assertContains(216, $this->childUids());
        self::assertNotNull($this->findChild(216));
    }

    #[Test]
    public function previewPagesMatchTheCheckedRecords(): void
    {
        $this->previewAs(344);
        $repository = $this->get(DataRepository::class);

        $paged = [];
        for ($offset = 0; $offset < 20; $offset += 3) {
            $page = $repository->findCollection('tx_testpreview_child', [], 3, $offset, ['t.uid' => 'ASC'], $this->definition());
            $paged = [...$paged, ...array_map(intval(...), array_column($page, 'uid'))];
        }

        self::assertSame($this->childUids(), $paged);
    }

    #[Test]
    public function liveLookupIgnoringEnableFieldsSkipsWorkspaceRecords(): void
    {
        $definition = ApiDefinition::fromArray([
            'general' => ['table' => 'tx_testpreview_item', 'resourceName' => 'preview-items', 'resourceType' => 'PreviewItem', 'operations' => ['list'], 'storagePid' => 1],
            'columns' => ['title' => ['groups' => ['list']]],
        ]);
        $repository = $this->get(DataRepository::class);

        self::assertNotNull($repository->findById('tx_testpreview_item', 2, $definition, ignoreEnableFields: true));
        self::assertNull($repository->findById('tx_testpreview_item', 7, $definition, ignoreEnableFields: true));
        self::assertNull($repository->findById('tx_testpreview_item', 10, $definition, ignoreEnableFields: true));
    }

    private function previewAs(int $backendUserUid): void
    {
        $user = GeneralUtility::makeInstance(BackendUserAuthentication::class);
        $user->setBeUserByUid($backendUserUid);
        $user->fetchGroupData();
        $context = GeneralUtility::makeInstance(Context::class);
        $context->setAspect('visibility', new VisibilityAspect(includeHiddenPages: true, includeHiddenContent: true, includeScheduledRecords: true));
        $context->setAspect('workspace', new WorkspaceAspect(0));
        $context->setAspect(PreviewAspect::NAME, new PreviewAspect($user));
    }

    /** @return list<int> */
    private function childUids(): array
    {
        $repository = $this->get(DataRepository::class);
        $uids = array_map(intval(...), array_column($repository->findCollection('tx_testpreview_child', [], 0, 0, ['t.uid' => 'ASC'], $this->definition()), 'uid'));
        self::assertSame(\count($uids), $repository->count('tx_testpreview_child', [], $this->definition()));

        return $uids;
    }

    /** @return array<string, mixed>|null */
    private function findChild(int $uid): ?array
    {
        return $this->get(DataRepository::class)->findById('tx_testpreview_child', $uid, $this->definition());
    }

    private function definition(): ApiDefinition
    {
        return ApiDefinition::fromArray([
            'general' => ['table' => 'tx_testpreview_child', 'resourceName' => 'preview-children', 'resourceType' => 'PreviewChild', 'operations' => ['list']],
            'columns' => ['title' => ['groups' => ['list']]],
        ]);
    }
}
