<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApi\Tests\Functional\Cache;

use MaikSchneider\TcaApi\Tests\Functional\ApiFunctionalTestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Cache\Event\CacheFlushEvent;
use TYPO3\CMS\Core\Cache\Frontend\FrontendInterface;

final class CacheFlushCustomGroupsTest extends ApiFunctionalTestCase
{
    protected array $configurationToUseInTestInstance = [
        'SYS' => [
            'caching' => [
                'cacheConfigurations' => [
                    'tca_api' => ['groups' => ['system']],
                ],
            ],
        ],
    ];

    public function testGroupsConfiguredByTheIntegratorAreKept(): void
    {
        $this->apiCache()->set('entry', 'body');

        $this->flush(['pages']);
        self::assertTrue($this->apiCache()->has('entry'));

        $this->flush(['system']);
        self::assertFalse($this->apiCache()->has('entry'));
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
