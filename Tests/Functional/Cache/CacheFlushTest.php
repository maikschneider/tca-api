<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApi\Tests\Functional\Cache;

use MaikSchneider\TcaApi\Tests\Functional\ApiFunctionalTestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Cache\Event\CacheFlushEvent;
use TYPO3\CMS\Core\Cache\Frontend\FrontendInterface;

/**
 * cache:flush dispatches CacheFlushEvent with the groups some cache declares
 * (or the one passed via --group), never with the implicit default group.
 */
final class CacheFlushTest extends ApiFunctionalTestCase
{
    public function testFlushOfAllGroupsFlushesTheCache(): void
    {
        // As in cache:flush, where the cache isn't instantiated when the groups are collected.
        $groups = $this->get(CacheManager::class)->getCacheGroups();
        $this->apiCache()->set('entry', 'body');

        $this->flush($groups);

        self::assertFalse($this->apiCache()->has('entry'));
    }

    public function testFlushOfPagesGroupFlushesTheCache(): void
    {
        $this->apiCache()->set('entry', 'body');

        $this->flush(['pages']);

        self::assertFalse($this->apiCache()->has('entry'));
    }

    public function testFlushOfSystemGroupKeepsTheCache(): void
    {
        $this->apiCache()->set('entry', 'body');

        $this->flush(['system']);

        self::assertTrue($this->apiCache()->has('entry'));
    }

    /**
     * @param string[] $groups
     */
    private function flush(array $groups): void
    {
        $this->get(EventDispatcherInterface::class)->dispatch(new CacheFlushEvent($groups));
    }

    private function apiCache(): FrontendInterface
    {
        return $this->get(CacheManager::class)->getCache('tca_api');
    }
}
