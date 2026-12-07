<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApi\Tests\Functional\Api\Preview;

use MaikSchneider\TcaApi\Filter\ExactFilter;
use MaikSchneider\TcaApi\Tests\Functional\ApiFunctionalTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\ResponseInterface;
use TYPO3\TestingFramework\Core\Functional\Framework\Frontend\InternalRequest;
use TYPO3\TestingFramework\Core\Functional\Framework\Frontend\InternalRequestContext;

/**
 * Preview reads (`X-TCA-API-Preview`) on resources with `general.preview`.
 *
 * Fixture (Preview/preview.csv), storage page 1, workspace 1:
 * 1 live, 2 hidden, 3 scheduled, 4 expired, 5 for frontend group 1 only,
 * 6 changed in the workspace (version 7), 8 deleted there (9), 10 new there,
 * 11 moved from page 1 to 341 (pointer 12), 13 moved from 341 to page 1 (pointer 14),
 * 15 new in workspace 2. Tags over MM (version 7 swaps tag 101 for the new tag 103),
 * inline children of 1: 201 live, 202 hidden, 203 new, 204 deleted, 206 changed.
 */
final class PreviewTest extends ApiFunctionalTestCase
{
    protected array $coreExtensionsToLoad = ['workspaces'];

    protected array $testExtensionsToLoad = [
        'tca_api',
        __DIR__ . '/../../Fixtures/Extensions/test_preview',
        __DIR__ . '/../../Fixtures/Extensions/test_authenticator',
    ];

    private const ITEMS = [
        'general' => [
            'table'        => 'tx_testpreview_item',
            'resourceName' => 'preview-items',
            'resourceType' => 'PreviewItem',
            'operations'   => ['list', 'show'],
            'storagePid'   => 1,
            'preview'      => true,
        ],
        'columns' => [
            'title'    => ['groups' => ['list', 'show']],
            'tags'     => ['groups' => ['list', 'show'], 'embed' => true],
            'children' => ['groups' => ['list', 'show'], 'embed' => true],
        ],
        'order' => [
            'allowed' => ['uid'],
            'default' => ['uid' => 'asc'],
        ],
        'filters' => [
            'tags.title' => ExactFilter::class,
        ],
    ];

    private const TAGS = [
        'general' => [
            'table'        => 'tx_testpreview_tag',
            'resourceName' => 'preview-tags',
            'resourceType' => 'PreviewTag',
            'operations'   => ['list', 'show'],
            'storagePid'   => 1,
            'preview'      => true,
        ],
        'columns' => [
            'title' => ['groups' => ['list', 'show']],
            'items' => ['groups' => ['show'], 'embed' => ['columns' => ['title']]],
        ],
    ];

    private const CHILDREN = [
        'general' => [
            'table'        => 'tx_testpreview_child',
            'resourceName' => 'preview-children',
            'resourceType' => 'PreviewChild',
            'operations'   => [],
        ],
        'columns' => [
            'title' => ['groups' => ['list', 'show']],
        ],
    ];

    private const EDITOR_KEY = ['X-Test-Auth' => 'be:340', 'X-Test-Scopes' => 'preview-items:read,preview-items:preview'];

    /** Items with every relation kind and a relation-path filter on each (fixture Preview/preview_relations.csv). */
    private const RELATION_ITEMS = [
        'general' => ['resourceName' => 'relation-items', 'resourceType' => 'RelationItem'] + self::ITEMS['general'],
        'columns' => [
            'title'    => ['groups' => ['list', 'show']],
            'children' => ['groups' => ['list', 'show'], 'embed' => true],
            'featured' => ['groups' => ['list', 'show'], 'embed' => true],
        ],
        'order' => self::ITEMS['order'],
        'filters' => [
            'tags.title'     => ExactFilter::class,
            'children.title' => ExactFilter::class,
            'featured.title' => ExactFilter::class,
            'main_tag.title' => ExactFilter::class,
            'tags.items.title' => ExactFilter::class,
        ],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/pages.csv');
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/be_users.csv');
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/sys_workspace.csv');
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/Preview/preview.csv');

        $this->registerResource('preview-items', self::ITEMS);
        $this->registerResource('preview-tags', self::TAGS);
        $this->registerResource('preview-children', self::CHILDREN);
    }

    public function testLiveListContainsNoWorkspaceRows(): void
    {
        $body = $this->decodeResponseBody($this->executeApiRequest('/_api/preview-items'));

        self::assertSame([1, 6, 8, 11], array_column($body['hydra:member'], 'uid'));
        self::assertSame(4, $body['hydra:totalItems']);
        self::assertSame('Changed', $body['hydra:member'][1]['title']);
        self::assertArrayNotHasKey('previewState', $body['hydra:member'][0]);
    }

    public function testLiveRelationsContainNoWorkspaceRows(): void
    {
        $item = $this->decodeResponseBody($this->executeApiRequest('/_api/preview-items/1'));
        $changed = $this->decodeResponseBody($this->executeApiRequest('/_api/preview-items/6'));

        self::assertSame([101], array_column($item['tags'], 'uid'));
        self::assertSame([201, 204, 206], array_column($item['children'], 'uid'));
        self::assertSame('Changed child', $item['children'][2]['title']);
        self::assertSame([101], array_column($changed['tags'], 'uid'));
    }

    public function testPreviewListShowsHiddenScheduledAndWorkspaceRecords(): void
    {
        $response = $this->preview('/_api/preview-items');
        $body = $this->decodeResponseBody($response);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame([1, 2, 3, 4, 6, 10, 13], array_column($body['hydra:member'], 'uid'));
        self::assertSame(7, $body['hydra:totalItems']);
        self::assertSame('Changed in workspace', $body['hydra:member'][4]['title']);
        // TYPO3 13.4 replaces the header for backend sessions with its own no-store variant.
        self::assertStringContainsString('no-store', $response->getHeaderLine('Cache-Control'));
    }

    /**
     * @return array<string, array{int, int, list<int>}>
     */
    public static function pages(): array
    {
        return [
            'first page' => [1, 7, [1, 2, 3]],
            'middle page' => [2, 7, [4, 6, 10]],
            'last page' => [3, 7, [13]],
        ];
    }

    #[DataProvider('pages')]
    public function testPreviewPagesTheOverlaidResult(int $page, int $total, array $uids): void
    {
        $body = $this->decodeResponseBody($this->preview('/_api/preview-items', ['page' => $page, 'itemsPerPage' => 3]));

        self::assertSame($uids, array_column($body['hydra:member'], 'uid'));
        self::assertSame($total, $body['hydra:totalItems']);
    }

    /**
     * @return array<string, array{int, array<string, mixed>}>
     */
    public static function previewStates(): array
    {
        return [
            'live'      => [1, ['hidden' => false, 'starttime' => null, 'endtime' => null, 'versionState' => 'live']],
            'hidden'    => [2, ['hidden' => true, 'starttime' => null, 'endtime' => null, 'versionState' => 'live']],
            'scheduled' => [3, ['hidden' => false, 'starttime' => '2100-01-01T00:00:00+00:00', 'endtime' => null, 'versionState' => 'live']],
            'expired'   => [4, ['hidden' => false, 'starttime' => null, 'endtime' => '2000-01-01T00:00:00+00:00', 'versionState' => 'live']],
            'changed'   => [6, ['hidden' => false, 'starttime' => null, 'endtime' => null, 'versionState' => 'changed']],
            'new'       => [10, ['hidden' => false, 'starttime' => null, 'endtime' => null, 'versionState' => 'new']],
            'moved'     => [13, ['hidden' => false, 'starttime' => null, 'endtime' => null, 'versionState' => 'moved']],
        ];
    }

    #[DataProvider('previewStates')]
    public function testPreviewItemCarriesItsState(int $uid, array $state): void
    {
        $response = $this->preview('/_api/preview-items/' . $uid);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame($uid, $this->decodeResponseBody($response)['uid']);
        self::assertEquals($state, $this->decodeResponseBody($response)['previewState']);
    }

    /**
     * @return array<string, array{int}>
     */
    public static function recordsOutsideThePreview(): array
    {
        return [
            'frontend group only' => [5],
            'deleted in workspace' => [8],
            'moved away' => [11],
            'move pointer uid' => [14],
            'version uid' => [7],
            'other workspace' => [15],
        ];
    }

    #[DataProvider('recordsOutsideThePreview')]
    public function testPreviewItemNotInThePreviewIsNotFound(int $uid): void
    {
        self::assertSame(404, $this->preview('/_api/preview-items/' . $uid)->getStatusCode());
    }

    public function testRecordVisibleOnlyInPreview(): void
    {
        self::assertSame(404, $this->executeApiRequest('/_api/preview-items/10')->getStatusCode());
        self::assertSame(404, $this->executeApiRequestAsBackendUser('/_api/preview-items/2', 2)->getStatusCode());
        self::assertSame(404, $this->request('/_api/preview-items/10', ['X-TCA-API-Preview' => '0'], 2, 1)->getStatusCode());
        self::assertSame(200, $this->preview('/_api/preview-items/10')->getStatusCode());
        self::assertSame(200, $this->preview('/_api/preview-items/2')->getStatusCode());
    }

    /**
     * Without the header a backend session in a workspace reads live, like everyone else.
     */
    public function testBackendSessionWithoutHeaderReadsLive(): void
    {
        $body = $this->decodeResponseBody($this->request('/_api/preview-items', [], 2, 1));

        self::assertSame([1, 6, 8, 11], array_column($body['hydra:member'], 'uid'));
        self::assertSame('Changed', $body['hydra:member'][1]['title']);
    }

    /**
     * A visibility aspect set before the API, as the admin panel's preview module sets it,
     * must not reach a live read or the shared response cache.
     */
    public function testVisibilitySetBeforeTheApiDoesNotReachLiveReads(): void
    {
        $this->registerCachedItems();

        $response = $this->request('/_api/cached-items', ['X-Test-Show-Hidden' => '1'], 2);

        self::assertSame([1, 6, 8, 11], array_column($this->decodeResponseBody($response)['hydra:member'], 'uid'));
        $cached = $this->executeApiRequest('/_api/cached-items');
        self::assertSame('HIT', $cached->getHeaderLine('X-TCA-API-Cache'));
        self::assertSame([1, 6, 8, 11], array_column($this->decodeResponseBody($cached)['hydra:member'], 'uid'));
    }

    public function testPreviewRelationsFollowTheWorkspace(): void
    {
        $item = $this->decodeResponseBody($this->preview('/_api/preview-items/1'));
        $changed = $this->decodeResponseBody($this->preview('/_api/preview-items/6'));

        self::assertSame([101, 102], array_column($item['tags'], 'uid'));
        self::assertArrayNotHasKey('previewState', $item['tags'][1]);
        self::assertSame([201, 202, 203, 206], array_column($item['children'], 'uid'));
        self::assertSame('Changed child in workspace', $item['children'][3]['title']);
        self::assertSame([103], array_column($changed['tags'], 'uid'));
    }

    /**
     * Versions 209 and 211 hand a child to the other item, version 213 makes a child
     * featured (foreign_match_fields) and 215 takes it back: the destination finds them.
     */
    public function testPreviewChildrenFollowTheParentOfTheirVersion(): void
    {
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/Preview/preview_relations.csv');
        $this->registerResource('relation-items', self::RELATION_ITEMS);
        $children = fn (ResponseInterface $response, string $column = 'children'): array => array_column($this->decodeResponseBody($response)[$column], 'uid');

        self::assertSame([201, 204, 206, 210, 212, 214, 217], $children($this->executeApiRequest('/_api/relation-items/1')));
        self::assertSame([208], $children($this->executeApiRequest('/_api/relation-items/6')));
        self::assertSame([214], $children($this->executeApiRequest('/_api/relation-items/1'), 'featured'));

        self::assertSame([201, 202, 203, 206, 208, 212, 214, 216, 217], $children($this->preview('/_api/relation-items/1')));
        self::assertSame([210], $children($this->preview('/_api/relation-items/6')));
        self::assertSame([212], $children($this->preview('/_api/relation-items/1'), 'featured'));
    }

    /**
     * @return array<string, array{string, string, list<int>, list<int>}>
     */
    public static function relationPathFilters(): array
    {
        return [
            'mm link added in the workspace' => ['tags.title', 'New tag', [], [6]],
            'mm link removed in the workspace' => ['tags.title', 'Visible tag', [1, 6], [1, 13]],
            'child handed to another parent' => ['children.title', 'Moves to item 6', [1], [6]],
            'child made featured' => ['featured.title', 'Becomes featured', [], [1]],
            'child no longer featured' => ['featured.title', 'Stops being featured', [1], []],
            'foreign key changed' => ['main_tag.title', 'Visible tag', [28], [30]],
            'foreign key to a hidden record' => ['main_tag.title', 'Hidden tag', [], [28]],
        ];
    }

    /**
     * A relation-path filter matches the relations the preview embeds.
     *
     * @param list<int> $live
     * @param list<int> $preview
     */
    #[DataProvider('relationPathFilters')]
    public function testRelationPathFilterFollowsTheWorkspaceRelations(string $path, string $value, array $live, array $preview): void
    {
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/Preview/preview_relations.csv');
        $this->registerResource('relation-items', self::RELATION_ITEMS);
        $query = ['filters' => [$path => $value]];

        $liveBody = $this->decodeResponseBody($this->executeApiRequest('/_api/relation-items', $query));
        $previewBody = $this->decodeResponseBody($this->preview('/_api/relation-items', $query));

        self::assertSame($live, array_column($liveBody['hydra:member'], 'uid'));
        self::assertSame($preview, array_column($previewBody['hydra:member'], 'uid'));
        self::assertSame(\count($preview), $previewBody['hydra:totalItems']);
    }

    /**
     * Editor 340 may read items only: tags and children stay live, also in filters.
     */
    public function testPreviewReadsTablesTheEditorMayNotReadAsLive(): void
    {
        $headers = self::EDITOR_KEY + ['X-TCA-API-Preview' => '1'];

        $item = $this->decodeResponseBody($this->request('/_api/preview-items/1', $headers));
        $filtered = $this->decodeResponseBody($this->request('/_api/preview-items', $headers, 0, 0, ['filters' => ['tags.title' => 'Hidden tag']]));

        self::assertSame([201, 204, 206], array_column($item['children'], 'uid'));
        self::assertSame([101], array_column($item['tags'], 'uid'));
        self::assertSame(0, $filtered['hydra:totalItems']);
    }

    /**
     * Editor 345 previews workspace 1 but may read items only: the children keep their
     * live parent and content.
     */
    public function testWorkspacePreviewReadsTablesTheEditorMayNotReadAsLive(): void
    {
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/Preview/preview_relations.csv');
        $this->getConnectionPool()->getConnectionForTable('sys_workspace')->update('sys_workspace', ['members' => 'be_users_345'], ['uid' => 1]);
        $headers = ['X-Test-Auth' => 'be:345', 'X-Test-Scopes' => 'preview-items:read,preview-items:preview', 'X-TCA-API-Preview' => '1'];

        $changed = $this->decodeResponseBody($this->request('/_api/preview-items/6', $headers));
        $item = $this->decodeResponseBody($this->request('/_api/preview-items/1', $headers));

        self::assertSame('Changed in workspace', $changed['title']);
        self::assertSame([208], array_column($changed['children'], 'uid'));
        self::assertSame([201, 204, 206, 210, 212, 214, 217], array_column($item['children'], 'uid'));
        self::assertSame('Changed child', $item['children'][2]['title']);
    }

    /**
     * Editor 344 may read children and tags, but not on the locked page 343: hidden
     * records there stay hidden, visible ones stay, in embeddings and filters. Tags are
     * read from both pages here.
     */
    public function testPreviewReadsPagesTheEditorMayNotReadAsLive(): void
    {
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/Preview/preview_relations.csv');
        $this->registerResource('relation-items', self::RELATION_ITEMS);
        $this->registerResource('preview-tags', ['general' => ['readStoragePids' => [1, 343]] + self::TAGS['general']] + self::TAGS);
        $headers = [
            'X-Test-Auth' => 'be:344',
            'X-Test-Scopes' => 'relation-items:read,relation-items:preview,preview-items:read,preview-items:preview',
            'X-TCA-API-Preview' => '1',
        ];

        $item = $this->decodeResponseBody($this->request('/_api/relation-items/1', $headers));
        $tagged = $this->decodeResponseBody($this->request('/_api/preview-items/1', $headers));
        $hidden = ['filters' => ['children.title' => 'Hidden on a locked page']];

        self::assertSame([201, 202, 204, 206, 210, 212, 214, 217], array_column($item['children'], 'uid'));
        self::assertSame([101, 102, 106], array_column($tagged['tags'], 'uid'));
        self::assertSame(0, $this->decodeResponseBody($this->request('/_api/relation-items', $headers, 0, 0, $hidden))['hydra:totalItems']);
        self::assertSame(1, $this->decodeResponseBody($this->preview('/_api/relation-items', $hidden))['hydra:totalItems']);
    }

    /**
     * Editor 346 previews workspace 1 but may read tags only: the items of a tag keep
     * their live links, and a link only a version holds doesn't count.
     */
    public function testWorkspacePreviewKeepsLiveLinksOfRecordsTheEditorMayNotRead(): void
    {
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/Preview/preview_relations.csv');
        $this->getConnectionPool()->getConnectionForTable('sys_workspace')->update('sys_workspace', ['members' => 'be_users_346'], ['uid' => 1]);
        $headers = ['X-Test-Auth' => 'be:346', 'X-Test-Scopes' => 'preview-tags:read,preview-tags:preview', 'X-TCA-API-Preview' => '1'];

        $visible = $this->decodeResponseBody($this->request('/_api/preview-tags/101', $headers));
        $new = $this->decodeResponseBody($this->request('/_api/preview-tags/103', $headers));

        self::assertSame([1, 6], array_column($visible['items'], 'uid'));
        self::assertSame('Changed', $visible['items'][1]['title']);
        self::assertSame([], $new['items']);
    }

    /**
     * Records between the hops of a path follow the preview too: tag 102 is hidden and
     * read live for editor 340, so item 30 linked only to it doesn't match.
     */
    public function testRelationPathFilterChecksTheRecordsBetweenItsHops(): void
    {
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/Preview/preview_relations.csv');
        $this->registerResource('relation-items', self::RELATION_ITEMS);
        $headers = ['X-Test-Auth' => 'be:340', 'X-Test-Scopes' => 'relation-items:read,relation-items:preview', 'X-TCA-API-Preview' => '1'];

        $body = $this->decodeResponseBody($this->request('/_api/relation-items', $headers, 0, 0, ['filters' => ['tags.items.title' => 'Live']]));

        self::assertSame([1, 6], array_column($body['hydra:member'], 'uid'));
    }

    /**
     * Item 13 is moved to page 1, so the preview selects it through its move pointer 14;
     * a negated filter must not keep it either.
     */
    public function testNegatedRelationPathFilterMatchesAMovedRecord(): void
    {
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/Preview/preview_relations.csv');
        $this->registerResource('negated-items', [
            'general' => ['resourceName' => 'negated-items', 'resourceType' => 'NegatedItem'] + self::ITEMS['general'],
            'columns' => ['title' => ['groups' => ['list', 'show']]],
            'order' => self::ITEMS['order'],
            'filters' => ['tags.title' => [ExactFilter::class, ['negate' => true]]],
        ]);

        $body = $this->decodeResponseBody($this->preview('/_api/negated-items', ['filters' => ['tags.title' => 'Visible tag']]));

        self::assertContains(10, array_column($body['hydra:member'], 'uid'));
        self::assertNotContains(13, array_column($body['hydra:member'], 'uid'));
        self::assertNotContains(1, array_column($body['hydra:member'], 'uid'));
    }

    /**
     * Editor 349 previews workspace 1 and may read items, children and tags, but not on
     * the locked page 343: a child its version moves there stays at its live place, and
     * the versions of item 32 there don't change its relations.
     */
    public function testWorkspacePreviewKeepsRecordsOnPagesTheEditorMayNotReadLive(): void
    {
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/Preview/preview_relations.csv');
        $this->getConnectionPool()->getConnectionForTable('sys_workspace')->update('sys_workspace', ['members' => 'be_users_349'], ['uid' => 1]);
        $this->registerResource('relation-items', self::RELATION_ITEMS);
        $headers = ['X-Test-Auth' => 'be:349', 'X-Test-Scopes' => 'relation-items:read,relation-items:preview', 'X-TCA-API-Preview' => '1'];

        $item = $this->decodeResponseBody($this->request('/_api/relation-items/30', $headers));
        $filtered = $this->decodeResponseBody($this->request('/_api/relation-items', $headers, 0, 0, ['filters' => ['tags.items.title' => 'Locked item']]));

        self::assertSame([218], array_column($item['children'], 'uid'));
        self::assertSame([1, 13], array_column($filtered['hydra:member'], 'uid'));
        self::assertSame([218], array_column($this->decodeResponseBody($this->preview('/_api/relation-items/30'))['children'], 'uid'));
        self::assertSame([6], array_column($this->decodeResponseBody($this->preview('/_api/relation-items', ['filters' => ['tags.items.title' => 'Locked item']]))['hydra:member'], 'uid'));

        // Item 34 is moved from the locked page into the storage page.
        self::assertNotContains(34, array_column($this->decodeResponseBody($this->request('/_api/relation-items', $headers))['hydra:member'], 'uid'));
        self::assertContains(34, array_column($this->decodeResponseBody($this->preview('/_api/relation-items'))['hydra:member'], 'uid'));
    }

    /**
     * Items embedded without a storage page restriction: the MM links of item 32 on the
     * locked page stay live for editor 349, although its version 33 has links of its own.
     */
    public function testWorkspacePreviewKeepsLiveLinksOfRecordsOnPagesTheEditorMayNotRead(): void
    {
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/Preview/preview_relations.csv');
        $this->getConnectionPool()->getConnectionForTable('sys_workspace')->update('sys_workspace', ['members' => 'be_users_349'], ['uid' => 1]);
        $general = ['operations' => []] + self::ITEMS['general'];
        unset($general['storagePid']);
        $this->registerResource('preview-items', ['general' => $general, 'columns' => ['title' => ['groups' => ['list', 'show']]]]);
        $headers = ['X-Test-Auth' => 'be:349', 'X-Test-Scopes' => 'preview-tags:read,preview-tags:preview', 'X-TCA-API-Preview' => '1'];
        $items = function (int $tag) use ($headers): array {
            $uids = array_column($this->decodeResponseBody($this->request('/_api/preview-tags/' . $tag, $headers))['items'], 'uid');
            sort($uids);
            return $uids;
        };

        self::assertSame([1, 13, 32], $items(101));
        self::assertSame([6], $items(103));
    }

    /**
     * Page records carry their own permissions: editor 344 may show page 1 but not the
     * hidden page 344 below it, so the preview leaves that one hidden, also in counts.
     */
    public function testPreviewChecksThePermissionsOfEachPage(): void
    {
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/Preview/preview_relations.csv');
        $this->registerResource('preview-pages', [
            'general' => ['table' => 'pages', 'resourceName' => 'preview-pages', 'resourceType' => 'PreviewPage', 'operations' => ['list', 'show'], 'storagePid' => 1, 'preview' => true],
            'columns' => ['title' => ['groups' => ['list', 'show']]],
            'order' => self::ITEMS['order'],
        ]);
        $headers = ['X-Test-Auth' => 'be:344', 'X-Test-Scopes' => 'preview-pages:read,preview-pages:preview', 'X-TCA-API-Preview' => '1'];

        $admin = $this->decodeResponseBody($this->preview('/_api/preview-pages'));
        $editor = $this->decodeResponseBody($this->request('/_api/preview-pages', $headers, 0, 0, ['itemsPerPage' => 1]));

        self::assertContains(344, array_column($admin['hydra:member'], 'uid'));
        self::assertContains(345, array_column($admin['hydra:member'], 'uid'));
        self::assertSame($admin['hydra:totalItems'] - 1, $editor['hydra:totalItems']);
        self::assertSame(404, $this->request('/_api/preview-pages/344', $headers)->getStatusCode());
        self::assertSame(200, $this->request('/_api/preview-pages/345', $headers)->getStatusCode());
    }

    public function testPreviewReverseMmFollowsTheWorkspace(): void
    {
        $live = $this->decodeResponseBody($this->executeApiRequest('/_api/preview-tags/101'));
        $preview = $this->decodeResponseBody($this->preview('/_api/preview-tags/101'));
        $newTag = $this->decodeResponseBody($this->preview('/_api/preview-tags/103'));

        self::assertSame([1, 6], array_column($live['items'], 'uid'));
        self::assertSame([1], array_column($preview['items'], 'uid'));
        self::assertSame([6], array_column($newTag['items'], 'uid'));
        self::assertSame('Changed in workspace', $newTag['items'][0]['title']);
    }

    public function testRelationPathFilterFollowsThePreview(): void
    {
        $filter = ['filters' => ['tags.title' => 'Hidden tag']];

        self::assertSame(0, $this->decodeResponseBody($this->executeApiRequest('/_api/preview-items', $filter))['hydra:totalItems']);
        self::assertSame([1], array_column($this->decodeResponseBody($this->preview('/_api/preview-items', $filter))['hydra:member'], 'uid'));
    }

    public function testPreviewScopesRecordTypesByTheVersion(): void
    {
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/Preview/preview_versions.csv');
        $this->registerResource('special-items', [
            'general' => ['resourceName' => 'special-items', 'recordTypes' => ['special']] + self::ITEMS['general'],
            'columns' => ['title' => ['groups' => ['list', 'show']]],
        ]);

        $live = $this->decodeResponseBody($this->executeApiRequest('/_api/special-items'));
        $preview = $this->decodeResponseBody($this->preview('/_api/special-items'));

        self::assertSame([18], array_column($live['hydra:member'], 'uid'));
        self::assertSame([16], array_column($preview['hydra:member'], 'uid'));
        self::assertSame(1, $preview['hydra:totalItems']);
        self::assertSame(404, $this->preview('/_api/special-items/18')->getStatusCode());
    }

    /**
     * As in PageRepository, the frontend groups of the version decide, not those of the live record.
     */
    public function testPreviewChecksFrontendGroupsOnTheVersion(): void
    {
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/Preview/preview_versions.csv');

        $live = array_column($this->decodeResponseBody($this->executeApiRequest('/_api/preview-items'))['hydra:member'], 'uid');
        $preview = array_column($this->decodeResponseBody($this->preview('/_api/preview-items'))['hydra:member'], 'uid');

        self::assertContains(26, $live);
        self::assertNotContains(24, $live);
        self::assertContains(24, $preview);
        self::assertNotContains(26, $preview);
        self::assertNotContains(5, $preview);
        self::assertSame(200, $this->preview('/_api/preview-items/24')->getStatusCode());
        self::assertSame(404, $this->preview('/_api/preview-items/26')->getStatusCode());
    }

    public function testPreviewKeepsRepeatedMmLinks(): void
    {
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/Preview/preview_versions.csv');

        $live = $this->decodeResponseBody($this->executeApiRequest('/_api/preview-items/1'));
        $preview = $this->decodeResponseBody($this->preview('/_api/preview-items/1'));

        self::assertSame([101, 101], array_column($live['tags'], 'uid'));
        self::assertSame([101, 102, 101], array_column($preview['tags'], 'uid'));
    }

    public function testHeaderIsIgnoredOnAResourceWithoutPreview(): void
    {
        $this->registerResource('live-items', ['general' => ['preview' => false, 'resourceName' => 'live-items'] + self::ITEMS['general']] + self::ITEMS);

        $withHeader = $this->preview('/_api/live-items');
        $withoutHeader = $this->request('/_api/live-items', [], 2, 1);

        self::assertSame(200, $withHeader->getStatusCode());
        self::assertSame((string)$withoutHeader->getBody(), (string)$withHeader->getBody());
        self::assertSame($withoutHeader->getHeaderLine('Cache-Control'), $withHeader->getHeaderLine('Cache-Control'));
    }

    public function testOpenApiDocumentsTheHeaderAndThePreviewState(): void
    {
        $this->registerResource('live-items', ['general' => ['preview' => false, 'resourceName' => 'live-items', 'resourceType' => 'LiveItem'] + self::ITEMS['general']] + self::ITEMS);

        $spec = $this->decodeResponseBody($this->executeApiRequest('/_api/openapi.json'));
        $headers = static fn (array $operation): array => array_column(array_filter($operation['parameters'], static fn (array $p): bool => $p['in'] === 'header'), 'name');

        self::assertSame(['X-TCA-API-Preview'], $headers($spec['paths']['/_api/preview-items']['get']));
        self::assertSame(['X-TCA-API-Preview'], $headers($spec['paths']['/_api/preview-items/{uid}']['get']));
        self::assertSame([], $headers($spec['paths']['/_api/live-items']['get']));
        self::assertSame(['$ref' => '#/components/schemas/PreviewState'], $spec['components']['schemas']['PreviewItemRead']['properties']['previewState']);
        self::assertArrayNotHasKey('previewState', $spec['components']['schemas']['LiveItemRead']['properties']);
        self::assertSame(['live', 'new', 'changed', 'moved'], $spec['components']['schemas']['PreviewState']['properties']['versionState']['enum']);
    }

    public function testEmptyPreviewList(): void
    {
        $this->registerResource('empty-items', ['general' => ['storagePid' => 342, 'resourceName' => 'empty-items'] + self::ITEMS['general']] + self::ITEMS);

        $body = $this->decodeResponseBody($this->preview('/_api/empty-items'));

        self::assertSame([], $body['hydra:member']);
        self::assertSame(0, $body['hydra:totalItems']);
    }

    /**
     * @return array<string, array{array<string, string>}>
     */
    public static function principalsWithoutPreview(): array
    {
        return [
            'anonymous' => [[]],
            'frontend user' => [['X-Test-Auth' => 'fe:1']],
            'service key' => [['X-Test-Auth' => 'service:ci', 'X-Test-Scopes' => 'preview-items:read,preview-items:preview']],
            'backend key without scopes' => [['X-Test-Auth' => 'be:342']],
            'backend key with read only' => [['X-Test-Auth' => 'be:342', 'X-Test-Scopes' => 'preview-items:read']],
            'backend key with all access' => [['X-Test-Auth' => 'be:342', 'X-Test-Scopes' => 'preview-items:*']],
            'backend key with another resource' => [['X-Test-Auth' => 'be:342', 'X-Test-Scopes' => 'preview-items:read,preview-tags:preview']],
            'editor without table access' => [['X-Test-Auth' => 'be:341', 'X-Test-Scopes' => 'preview-items:read,preview-items:preview']],
            'editor without the storage page' => [['X-Test-Auth' => 'be:343', 'X-Test-Scopes' => 'preview-items:read,preview-items:preview']],
        ];
    }

    #[DataProvider('principalsWithoutPreview')]
    public function testPreviewWithoutPermittedPrincipalIsForbidden(array $headers): void
    {
        $response = $this->request('/_api/preview-items/2', $headers + ['X-TCA-API-Preview' => '1']);

        self::assertSame(403, $response->getStatusCode());
    }

    /**
     * A key bound to a backend user previews that user's workspace (be_users.workspace_id).
     */
    public function testBackendKeyWithPreviewScopePreviewsItsUsersWorkspace(): void
    {
        $response = $this->request('/_api/preview-items', [
            'X-Test-Auth' => 'be:342',
            'X-Test-Scopes' => 'preview-items:read,*:preview',
            'X-TCA-API-Preview' => 'true',
        ]);

        self::assertSame([1, 2, 3, 4, 6, 10, 13], array_column($this->decodeResponseBody($response)['hydra:member'], 'uid'));
        self::assertSame('private, no-store', $response->getHeaderLine('Cache-Control'));
    }

    /**
     * The editor may read the table on page 1, but isn't a member of workspace 1:
     * core falls back to live, so the preview shows hidden records only.
     */
    public function testEditorWithReadAccessPreviewsLiveWhenNotInTheWorkspace(): void
    {
        $body = $this->decodeResponseBody($this->request('/_api/preview-items', self::EDITOR_KEY + ['X-TCA-API-Preview' => '1']));

        self::assertSame([1, 2, 3, 4, 6, 8, 11], array_column($body['hydra:member'], 'uid'));
        self::assertSame('Changed', $body['hydra:member'][4]['title']);
    }

    public function testResourceWithoutStoragePidIsPreviewedByAdminsOnly(): void
    {
        $general = self::ITEMS['general'];
        unset($general['storagePid']);
        $this->registerResource('all-items', ['general' => ['resourceName' => 'all-items'] + $general] + self::ITEMS);

        self::assertSame(403, $this->request('/_api/all-items', ['X-Test-Scopes' => 'all-items:read,all-items:preview'] + self::EDITOR_KEY + ['X-TCA-API-Preview' => '1'])->getStatusCode());
        self::assertSame(200, $this->preview('/_api/all-items')->getStatusCode());
    }

    public function testPreviewNeitherReadsNorWritesTheResponseCache(): void
    {
        $this->registerCachedItems();

        $live = $this->executeApiRequest('/_api/cached-items');
        self::assertSame('MISS', $live->getHeaderLine('X-TCA-API-Cache'));
        self::assertSame(1, $this->countCacheRows());

        $preview = $this->preview('/_api/cached-items');
        self::assertSame('', $preview->getHeaderLine('X-TCA-API-Cache'));
        self::assertSame(7, $this->decodeResponseBody($preview)['hydra:totalItems']);
        self::assertSame(1, $this->countCacheRows());

        $hit = $this->executeApiRequest('/_api/cached-items');
        self::assertSame('HIT', $hit->getHeaderLine('X-TCA-API-Cache'));
        self::assertSame((string)$live->getBody(), (string)$hit->getBody());
    }

    /**
     * @return array<string, array{0: string, 1: array<string, string>, 2: int, 3?: string}>
     */
    public static function previewOutcomes(): array
    {
        $key = ['X-Test-Auth' => 'be:342', 'X-Test-Scopes' => 'cached-items:read,cached-items:preview'];

        return [
            'found' => ['/_api/cached-items/2', $key, 200],
            'not found' => ['/_api/cached-items/8', $key, 404],
            'forbidden' => ['/_api/cached-items/1', [], 403],
            'storage pid error' => ['/_api/cached-items/1', ['X-Test-Auth' => 'be:340', 'X-Test-Scopes' => 'cached-items:read,cached-items:preview'], 500],
            'forbidden before the storage pid error' => ['/_api/cached-items/1', ['X-Test-Auth' => 'be:341', 'X-Test-Scopes' => 'cached-items:read,cached-items:preview'], 403, '{$missing.storagePid}'],
        ];
    }

    #[DataProvider('previewOutcomes')]
    public function testNoPreviewOutcomeIsCached(string $path, array $headers, int $status, int|string|null $storagePid = null): void
    {
        $this->registerCachedItems($storagePid ?? ($status === 500 ? '{$missing.storagePid}' : 1));

        $response = $this->request($path, $headers + ['X-TCA-API-Preview' => '1']);

        self::assertSame($status, $response->getStatusCode());
        self::assertSame('', $response->getHeaderLine('X-TCA-API-Cache'));
        self::assertSame('private, no-store', $response->getHeaderLine('Cache-Control'));
        self::assertSame(0, $this->countCacheRows());
    }

    private function registerCachedItems(int|string $storagePid = 1): void
    {
        $this->registerResource('cached-items', [
            'general' => ['resourceName' => 'cached-items', 'storagePid' => $storagePid] + self::ITEMS['general'],
            'cache' => ['enabled' => true, 'lifetime' => 3600],
        ] + self::ITEMS);
    }

    private function countCacheRows(): int
    {
        return $this->getConnectionPool()->getConnectionForTable('cache_tca_api')->count('*', 'cache_tca_api', []);
    }

    private function preview(string $path, array $queryParams = []): ResponseInterface
    {
        return $this->request($path, ['X-TCA-API-Preview' => '1'], 2, 1, $queryParams);
    }

    /**
     * @param array<string, string> $headers
     */
    private function request(string $path, array $headers = [], int $backendUserId = 0, int $workspaceId = 0, array $queryParams = []): ResponseInterface
    {
        $uri = 'http://localhost' . $path . ($queryParams !== [] ? '?' . http_build_query($queryParams) : '');
        $request = new InternalRequest($uri);
        foreach ($headers as $name => $value) {
            $request = $request->withAddedHeader($name, $value);
        }

        $context = new InternalRequestContext();
        if ($backendUserId > 0) {
            $context = $context->withBackendUserId($backendUserId)->withWorkspaceId($workspaceId);
        }

        return $this->executeFrontendSubRequest($request, $context);
    }
}
