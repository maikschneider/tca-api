<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApi\Tests\Functional\Api\Security;

use MaikSchneider\TcaApi\Enum\AccessRole;
use MaikSchneider\TcaApi\Tests\Functional\ApiFunctionalTestCase;
use Psr\Http\Message\ResponseInterface;
use TYPO3\CMS\Core\Http\Stream;
use TYPO3\TestingFramework\Core\Functional\Framework\Frontend\InternalRequest;
use TYPO3\TestingFramework\Core\Functional\Framework\Frontend\InternalRequestContext;

/**
 * Update and delete write the record with the requested uid, whatever the
 * request's language. Access is therefore decided on that record: owning a
 * translation of it grants nothing.
 *
 * Fixture data (inserted in setUp):
 *   Article 900 → default language, owned by fe_users 2
 *   Article 901 → translation (language 1) of 900, owned by fe_users 1
 */
final class OwnershipLanguageTest extends ApiFunctionalTestCase
{
    protected array $pathsToLinkInTestInstance = [
        'typo3conf/ext/tca_api/Tests/Functional/Fixtures/Sites_MultiLanguage' => 'typo3conf/sites',
    ];

    private const ARTICLE_TABLE = 'tx_myext_domain_model_article';

    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/pages.csv');
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/fe_users.csv');

        $connection = $this->getConnectionPool()->getConnectionForTable(self::ARTICLE_TABLE);
        $connection->insert(self::ARTICLE_TABLE, ['uid' => 900, 'pid' => 1, 'title' => 'Owned by 2', 'fe_user_id' => 2, 'sys_language_uid' => 0, 'l18n_parent' => 0]);
        $connection->insert(self::ARTICLE_TABLE, ['uid' => 901, 'pid' => 1, 'title' => 'Translated by 1', 'fe_user_id' => 1, 'sys_language_uid' => 1, 'l18n_parent' => 900]);

        $this->registerResource('owned-articles', [
            'general' => [
                'table'        => self::ARTICLE_TABLE,
                'resourceName' => 'owned-articles',
                'resourceType' => 'Article',
                'operations'   => ['list', 'show', 'update', 'delete'],
                'storagePid'   => 1,
            ],
            'columns'   => ['title' => ['groups' => ['list', 'show', 'update']]],
            'ownership' => ['column' => 'fe_user_id'],
            'security'  => ['update' => AccessRole::OWNER, 'delete' => AccessRole::OWNER],
        ]);
    }

    private function writeAs(string $method, string $path, int $feUserId, array $data, ?string $locale): ResponseInterface
    {
        $body = new Stream('php://temp', 'rw');
        $body->write(json_encode($data, JSON_THROW_ON_ERROR));
        $body->rewind();

        $request = (new InternalRequest('http://localhost' . $path))
            ->withMethod($method)
            ->withAddedHeader('Content-Type', 'application/json')
            ->withBody($body);
        if ($locale !== null) {
            $request = $request->withAddedHeader('X-Locale', $locale);
        }

        return $this->executeFrontendSubRequest($request, (new InternalRequestContext())->withFrontendUserId($feUserId));
    }

    /** @return array<string, mixed> */
    private function article(int $uid): array
    {
        $row = $this->getConnectionPool()->getConnectionForTable(self::ARTICLE_TABLE)
            ->select(['title', 'deleted'], self::ARTICLE_TABLE, ['uid' => $uid])
            ->fetchAssociative();
        self::assertIsArray($row, sprintf('Article %d is gone.', $uid));

        return $row;
    }

    public function testOwnerOfATranslationCannotUpdateTheRecord(): void
    {
        $response = $this->writeAs('PATCH', '/api/owned-articles/900', 1, ['title' => 'Changed'], '1');

        self::assertSame(403, $response->getStatusCode());
        self::assertSame('Owned by 2', $this->article(900)['title']);
    }

    public function testOwnerOfATranslationCannotDeleteTheRecord(): void
    {
        $response = $this->writeAs('DELETE', '/api/owned-articles/900', 1, [], '1');

        self::assertSame(403, $response->getStatusCode());
        self::assertSame(0, (int)$this->article(900)['deleted']);
    }

    public function testOwnerUpdatesTheRecordInAnyLanguage(): void
    {
        $response = $this->writeAs('PATCH', '/api/owned-articles/900', 2, ['title' => 'Changed'], '1');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('Changed', $this->article(900)['title']);
    }
}
