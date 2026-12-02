<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApi\Serializer\Processing;

use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;
use TYPO3\CMS\Core\Database\Query\Restriction\FrontendGroupRestriction;
use TYPO3\CMS\Core\Database\Query\Restriction\FrontendRestrictionContainer;
use TYPO3\CMS\Core\Database\Query\Restriction\WorkspaceRestriction;
use TYPO3\CMS\Core\Domain\Repository\PageRepository;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\Entity\SiteLanguage;
use TYPO3\CMS\Core\Type\Bitmask\PageTranslationVisibility;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Picks the language a generated page link uses: the request language, mapped
 * to the site of the target page.
 */
final readonly class LinkLanguageResolver
{
    /**
     * Per request, so a collection linking the same page reads it once.
     *
     * @var \WeakMap<ServerRequestInterface, array<string, array{?int, list<int>}>>
     */
    private \WeakMap $pageLanguages;

    public function __construct(
        private ConnectionPool $connectionPool,
        private Context $context,
    ) {
        $this->pageLanguages = new \WeakMap();
    }

    /**
     * The request of a column processor's context, else the global request for
     * callers that serialize without passing one.
     *
     * @param array<string, mixed> $context
     */
    public static function contextRequest(array $context): ?ServerRequestInterface
    {
        $request = $context['request'] ?? $GLOBALS['TYPO3_REQUEST'] ?? null;

        return $request instanceof ServerRequestInterface ? $request : null;
    }

    /**
     * Whether the page can be linked in the language, as the frontend decides:
     * the page itself must be visible, an untranslated page is served only if
     * it is not set to hide if not translated, and the first fallback language
     * that is the default language or has a translation of the page applies,
     * unless that is the default language and the page is hidden in it.
     */
    public function isPageAvailable(int $pageId, SiteLanguage $language, ServerRequestInterface $request): bool
    {
        if ($language->getLanguageId() <= 0) {
            return true;
        }
        [$l18nConfiguration, $translatedLanguageIds] = $this->pageLanguages($pageId, $request);
        if ($l18nConfiguration === null) {
            return false;
        }
        if (\in_array($language->getLanguageId(), $translatedLanguageIds, true)) {
            return true;
        }

        $visibility = new PageTranslationVisibility($l18nConfiguration);
        if ($visibility->shouldHideTranslationIfNoTranslatedRecordExists()) {
            return false;
        }

        foreach ($language->getFallbackLanguageIds() as $fallbackLanguageId) {
            if ($fallbackLanguageId === 0) {
                return !$visibility->shouldBeHiddenInDefaultLanguage();
            }
            if (\in_array($fallbackLanguageId, $translatedLanguageIds, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Returns the target site's enabled language with the id of the request
     * language, else the first of its fallback languages the target site has
     * enabled, else the target site's default language. Null when the request
     * has no language.
     */
    public function resolve(Site $targetSite, ?ServerRequestInterface $request): ?SiteLanguage
    {
        $requestLanguage = $this->requestLanguage($request);
        if ($requestLanguage === null) {
            return null;
        }

        $languages = $targetSite->getLanguages();
        foreach ([$requestLanguage->getLanguageId(), ...$requestLanguage->getFallbackLanguageIds()] as $languageId) {
            if (isset($languages[$languageId])) {
                return $languages[$languageId];
            }
        }

        return $targetSite->getDefaultLanguage();
    }

    public function requestLanguage(?ServerRequestInterface $request): ?SiteLanguage
    {
        if ($request === null) {
            return null;
        }
        // The API dispatcher's language honours the X-Locale header; the
        // frontend SiteResolver's attribute is the fallback.
        foreach (['tca_api.language', 'language'] as $attribute) {
            $language = $request->getAttribute($attribute);
            if ($language instanceof SiteLanguage) {
                return $language;
            }
        }
        return null;
    }

    /**
     * @return array{?int, list<int>} The l18n_cfg of the page, null if the page
     *     itself is not available, and the ids of the languages it is
     *     translated into
     */
    private function pageLanguages(int $pageId, ServerRequestInterface $request): array
    {
        $workspaceId = (int)$this->context->getPropertyFromAspect('workspace', 'id', 0);
        $includeHiddenPages = (int)$this->context->getPropertyFromAspect('visibility', 'includeHiddenPages', false);
        $includeScheduledRecords = (int)$this->context->getPropertyFromAspect('visibility', 'includeScheduledRecords', false);
        $key = $workspaceId . ':' . $includeHiddenPages . ':' . $includeScheduledRecords . ':' . $pageId;
        $pages = $this->pageLanguages[$request] ?? [];
        if (isset($pages[$key])) {
            return $pages[$key];
        }

        // Same restrictions and overlays as PageRepository: in a workspace,
        // versionOL() decides visibility from the workspace version
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable('pages');
        if ($workspaceId > 0) {
            $queryBuilder->getRestrictions()
                ->removeAll()
                ->add(GeneralUtility::makeInstance(DeletedRestriction::class))
                ->add(GeneralUtility::makeInstance(WorkspaceRestriction::class, $workspaceId));
        } else {
            $queryBuilder->setRestrictions(GeneralUtility::makeInstance(FrontendRestrictionContainer::class, $this->context));
            $queryBuilder->getRestrictions()->removeByType(FrontendGroupRestriction::class);
        }
        $rows = $queryBuilder
            ->select('*')
            ->from('pages')
            ->where($queryBuilder->expr()->or(
                $queryBuilder->expr()->eq('uid', $queryBuilder->createNamedParameter($pageId, Connection::PARAM_INT)),
                $queryBuilder->expr()->eq('l10n_parent', $queryBuilder->createNamedParameter($pageId, Connection::PARAM_INT)),
            ))
            ->executeQuery()
            ->fetchAllAssociative();

        $pageRepository = GeneralUtility::makeInstance(PageRepository::class, $this->context);
        $l18nConfiguration = null;
        $translatedLanguageIds = [];
        foreach ($rows as $row) {
            $pageRepository->versionOL('pages', $row);
            if (!\is_array($row)) {
                continue;
            }
            if ((int)$row['uid'] === $pageId) {
                $l18nConfiguration = (int)$row['l18n_cfg'];
            } else {
                $translatedLanguageIds[] = (int)$row['sys_language_uid'];
            }
        }
        $pages[$key] = [$l18nConfiguration, $translatedLanguageIds];
        $this->pageLanguages[$request] = $pages;

        return $pages[$key];
    }
}
