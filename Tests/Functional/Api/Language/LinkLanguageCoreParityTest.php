<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApi\Tests\Functional\Api\Language;

use MaikSchneider\TcaApi\Serializer\Processing\LinkLanguageResolver;
use MaikSchneider\TcaApi\Tests\Functional\ApiFunctionalTestCase;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Context\LanguageAspectFactory;
use TYPO3\CMS\Core\Context\VisibilityAspect;
use TYPO3\CMS\Core\Context\WorkspaceAspect;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Domain\Repository\PageRepository;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Site\Entity\SiteLanguage;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Type\Bitmask\PageTranslationVisibility;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Compares the link availability check with the decision of the frontend for
 * every fixture page, non-default site language and preview context, so a core
 * update that changes the rules fails here.
 */
final class LinkLanguageCoreParityTest extends ApiFunctionalTestCase
{
    protected array $pathsToLinkInTestInstance = [
        'typo3conf/ext/tca_api/Tests/Functional/Fixtures/Sites_LinkLanguage' => 'typo3conf/sites',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/pages.csv');
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/pages_link_language.csv');
    }

    #[Test]
    public function availabilityMatchesTheFrontend(): void
    {
        $context  = $this->get(Context::class);
        $resolver = $this->get(LinkLanguageResolver::class);
        $mismatches = [];
        $checked = 0;

        foreach ([0, 1] as $workspaceId) {
            foreach ([false, true] as $includeHiddenPages) {
                foreach ([false, true] as $includeScheduledRecords) {
                    $context->setAspect('workspace', new WorkspaceAspect($workspaceId));
                    $context->setAspect('visibility', new VisibilityAspect($includeHiddenPages, false, false, $includeScheduledRecords));
                    // PageRepository caches per request and assumes a fixed context
                    $this->get(CacheManager::class)->getCache('runtime')->flush();
                    $pageRepository = GeneralUtility::makeInstance(PageRepository::class, $context);

                    foreach ($this->basePageIds() as $pageId) {
                        $site = $this->get(SiteFinder::class)->getSiteByPageId($pageId);
                        foreach ($site->getLanguages() as $language) {
                            if ($language->getLanguageId() === 0) {
                                continue;
                            }
                            $actual   = $resolver->isPageAvailable($pageId, $language, new ServerRequest('http://localhost/'));
                            $expected = $this->frontendServes($pageRepository, $pageId, $language);
                            $checked++;
                            if ($actual !== $expected) {
                                $mismatches[] = \sprintf(
                                    'page %d, %s language %d, workspace %d, hidden pages %s, scheduled %s: resolver %s, frontend %s',
                                    $pageId,
                                    $site->getIdentifier(),
                                    $language->getLanguageId(),
                                    $workspaceId,
                                    var_export($includeHiddenPages, true),
                                    var_export($includeScheduledRecords, true),
                                    var_export($actual, true),
                                    var_export($expected, true),
                                );
                            }
                        }
                    }
                }
            }
        }

        self::assertGreaterThan(100, $checked);
        self::assertSame([], $mismatches);
    }

    /**
     * The page and language checks of PageInformationFactory, without the
     * group access check that link generation leaves to the frontend.
     */
    private function frontendServes(PageRepository $pageRepository, int $pageId, SiteLanguage $language): bool
    {
        $page = $pageRepository->getPage($pageId, true);
        if ($page === []) {
            return false;
        }
        $languageAspect = LanguageAspectFactory::createFromSiteLanguage($language);
        $visibility = new PageTranslationVisibility((int)$page['l18n_cfg']);
        $overlay = $pageRepository->getPageOverlay($page, $languageAspect);
        $overlaidLanguageId = (int)($overlay['sys_language_uid'] ?? 0);
        $contentId = $languageAspect->getContentId();

        if ($overlaidLanguageId !== $languageAspect->getId()) {
            if ($visibility->shouldHideTranslationIfNoTranslatedRecordExists()) {
                return false;
            }
            foreach ($languageAspect->getFallbackChain() as $fallback) {
                if ($fallback === 0 || $fallback === '0') {
                    $contentId = 0;
                    break;
                }
                if ($fallback === 'pageNotFound') {
                    return false;
                }
                if ((int)$fallback === $overlaidLanguageId) {
                    $contentId = (int)$fallback;
                    break;
                }
            }
        }

        return !($contentId === 0 && $visibility->shouldBeHiddenInDefaultLanguage());
    }

    /**
     * @return list<int>
     */
    private function basePageIds(): array
    {
        $queryBuilder = $this->get(ConnectionPool::class)->getQueryBuilderForTable('pages');
        $queryBuilder->getRestrictions()->removeAll();

        return array_map('intval', $queryBuilder
            ->select('uid')
            ->from('pages')
            ->where(
                $queryBuilder->expr()->eq('sys_language_uid', 0),
                $queryBuilder->expr()->eq('t3ver_oid', 0),
                $queryBuilder->expr()->eq('t3ver_wsid', 0),
                $queryBuilder->expr()->eq('deleted', 0),
            )
            ->orderBy('uid')
            ->executeQuery()
            ->fetchFirstColumn());
    }
}
