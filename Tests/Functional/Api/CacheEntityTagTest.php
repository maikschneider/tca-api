<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApi\Tests\Functional\Api;

use MaikSchneider\TcaApi\Enum\AccessRole;
use MaikSchneider\TcaApi\Tests\Functional\ApiFunctionalTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\ResponseInterface;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\TestingFramework\Core\Functional\Framework\Frontend\InternalRequest;

final class CacheEntityTagTest extends ApiFunctionalTestCase
{
    private const TABLE = 'tx_myext_domain_model_article';
    private const COLLECTION = '/_api/cached-articles';
    private const ITEM = '/_api/cached-articles/1';

    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__ . '/../Fixtures/pages.csv');
        $this->importCSVDataSet(__DIR__ . '/../Fixtures/articles.csv');
        $this->flushResponseCache();
    }

    #[DataProvider('paths')]
    public function testMissAndHitCarryTheSameEntityTag(string $path): void
    {
        $this->registerArticles();

        $miss = $this->executeApiRequest($path);
        $hit = $this->executeApiRequest($path);

        self::assertSame('HIT', $hit->getHeaderLine('X-TCA-API-Cache'));
        self::assertNotSame('', $miss->getHeaderLine('ETag'));
        self::assertSame($miss->getHeaderLine('ETag'), $hit->getHeaderLine('ETag'));
    }

    #[DataProvider('paths')]
    public function testUnchangedResponseIsNotSentAgain(string $path): void
    {
        $this->registerArticles();
        $entityTag = $this->executeApiRequest($path)->getHeaderLine('ETag');

        $hit = $this->requestIfNoneMatch($path, $entityTag);
        $this->flushResponseCache();
        $miss = $this->requestIfNoneMatch($path, $entityTag);

        foreach (['HIT' => $hit, 'MISS' => $miss] as $cacheStatus => $response) {
            self::assertSame(304, $response->getStatusCode());
            self::assertSame($cacheStatus, $response->getHeaderLine('X-TCA-API-Cache'));
            self::assertSame($entityTag, $response->getHeaderLine('ETag'));
            self::assertSame('', $response->getHeaderLine('Content-Type'));
            self::assertSame('', (string)$response->getBody());
        }
    }

    /** @return iterable<string, array{string}> */
    public static function paths(): iterable
    {
        yield 'list' => [self::COLLECTION];
        yield 'show' => [self::ITEM];
    }

    public function testChangedResponseIsSentWithANewEntityTag(): void
    {
        $this->registerArticles();
        $entityTag = $this->executeApiRequest(self::ITEM)->getHeaderLine('ETag');
        $this->get(ConnectionPool::class)->getConnectionForTable(self::TABLE)
            ->update(self::TABLE, ['title' => 'Changed'], ['uid' => 1]);
        $this->flushResponseCache();

        $response = $this->requestIfNoneMatch(self::ITEM, $entityTag);

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('Changed', (string)$response->getBody());
        self::assertNotSame($entityTag, $response->getHeaderLine('ETag'));
    }

    public function testUncachedResourceIgnoresConditionalRequests(): void
    {
        $this->registerArticles(['cache' => ['enabled' => false]]);

        $response = $this->requestIfNoneMatch(self::COLLECTION, '*');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('', $response->getHeaderLine('ETag'));
    }

    public function testConditionalRequestDoesNotBypassAccessControl(): void
    {
        $this->registerArticles(['security' => ['list' => AccessRole::FE_USER]]);

        self::assertSame(403, $this->requestIfNoneMatch(self::COLLECTION, '*')->getStatusCode());
    }

    private function requestIfNoneMatch(string $path, string $entityTag): ResponseInterface
    {
        return $this->executeFrontendSubRequest(
            (new InternalRequest($this->apiHost . $path))->withHeader('If-None-Match', $entityTag),
        );
    }

    private function registerArticles(array $overrides = []): void
    {
        $this->registerResource('cached-articles', array_merge([
            'general' => [
                'table' => self::TABLE,
                'resourceName' => 'cached-articles',
                'resourceType' => 'Article',
                'operations' => ['list', 'show'],
            ],
            'columns' => [
                'title' => ['type' => 'string', 'groups' => ['list', 'show']],
            ],
            'cache' => ['enabled' => true],
        ], $overrides));
    }

    private function flushResponseCache(): void
    {
        $this->get(CacheManager::class)->getCache('tca_api')->flush();
    }
}
