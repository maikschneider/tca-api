<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApi\Tests\Functional\Api\Security;

use MaikSchneider\TcaApi\Tests\Functional\ApiFunctionalTestCase;

/**
 * Records restricted to frontend user groups (TCA enablecolumns fe_group) are
 * served only to members of those groups, as the frontend renders them, on
 * every read and from the response cache alike.
 *
 * Records (tt_content, pid 1):
 *   780 → no restriction
 *   781 → fe_group 1 (Editors)
 *   782 → fe_group -2 (any logged-in user)
 * fe_users 20 is in group 1, fe_users 21 in group 2.
 */
final class FrontendGroupRestrictionTest extends ApiFunctionalTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/pages.csv');
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/fe_groups.csv');
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/fe_users_with_groups.csv');

        $connection = $this->getConnectionPool()->getConnectionForTable('tt_content');
        foreach ([780 => '', 781 => '1', 782 => '-2'] as $uid => $feGroup) {
            $connection->insert('tt_content', [
                'uid' => $uid, 'pid' => 1, 'CType' => 'header', 'header' => 'Element ' . $uid, 'fe_group' => $feGroup, 'sorting' => $uid,
            ]);
        }
    }

    private function registerContent(bool $cached = false): void
    {
        $this->registerResource('fg-content', [
            'general' => [
                'table'        => 'tt_content',
                'resourceName' => 'fg-content',
                'resourceType' => 'Content',
                'operations'   => ['list', 'show'],
            ],
            'columns' => ['header' => ['groups' => ['list', 'show']]],
            'cache'   => ['enabled' => $cached],
            'order'   => ['allowed' => ['uid'], 'default' => ['uid' => 'asc']],
        ]);
    }

    /** @return list<int> */
    private function uids(array $body): array
    {
        return array_column($body['hydra:member'] ?? [], 'uid');
    }

    public function testAnonymousCallerSeesOnlyUnrestrictedRecords(): void
    {
        $this->registerContent();

        $body = $this->decodeResponseBody($this->executeApiRequest('/_api/fg-content'));

        self::assertSame([780], $this->uids($body));
        self::assertSame(1, $body['hydra:totalItems']);
        self::assertSame(404, $this->executeApiRequest('/_api/fg-content/781')->getStatusCode());
        self::assertSame(404, $this->executeApiRequest('/_api/fg-content/782')->getStatusCode());
    }

    public function testGroupMemberSeesTheRecordsOfItsGroups(): void
    {
        $this->registerContent();

        self::assertSame([780, 781, 782], $this->uids($this->decodeResponseBody($this->executeApiRequestAs('/_api/fg-content', 20))));
        self::assertSame(200, $this->executeApiRequestAs('/_api/fg-content/781', 20)->getStatusCode());
    }

    public function testMemberOfAnotherGroupDoesNotSeeTheRecord(): void
    {
        $this->registerContent();

        self::assertSame([780, 782], $this->uids($this->decodeResponseBody($this->executeApiRequestAs('/_api/fg-content', 21))));
        self::assertSame(404, $this->executeApiRequestAs('/_api/fg-content/781', 21)->getStatusCode());
    }

    public function testCachedResponseOfAGroupMemberIsNotServedToAnonymousCallers(): void
    {
        $this->registerContent(cached: true);

        $member    = $this->decodeResponseBody($this->executeApiRequestAs('/_api/fg-content', 20));
        $anonymous = $this->decodeResponseBody($this->executeApiRequest('/_api/fg-content'));

        self::assertSame([780, 781, 782], $this->uids($member));
        self::assertSame([780], $this->uids($anonymous));
    }
}
