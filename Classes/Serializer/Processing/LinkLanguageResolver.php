<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApi\Serializer\Processing;

use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\Entity\SiteLanguage;
use TYPO3\CMS\Core\Type\Bitmask\PageTranslationVisibility;

/**
 * Picks the language a generated page link uses: the request language, mapped
 * to the site of the target page.
 */
final readonly class LinkLanguageResolver
{
    public function __construct(private ConnectionPool $connectionPool)
    {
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
     * an untranslated page is served only if it is not set to hide if not
     * translated and a fallback language is the default language or has a
     * translation of the page.
     */
    public function isPageAvailable(int $pageId, SiteLanguage $language): bool
    {
        if ($language->getLanguageId() <= 0 || $this->isTranslated($pageId, [$language->getLanguageId()])) {
            return true;
        }

        $queryBuilder = $this->connectionPool->getQueryBuilderForTable('pages');
        $l18nConfiguration = $queryBuilder
            ->select('l18n_cfg')
            ->from('pages')
            ->where($queryBuilder->expr()->eq('uid', $queryBuilder->createNamedParameter($pageId, Connection::PARAM_INT)))
            ->executeQuery()
            ->fetchOne();
        if ((new PageTranslationVisibility((int)$l18nConfiguration))->shouldHideTranslationIfNoTranslatedRecordExists()) {
            return false;
        }

        $fallbackLanguageIds = $language->getFallbackLanguageIds();

        return \in_array(0, $fallbackLanguageIds, true)
            || ($fallbackLanguageIds !== [] && $this->isTranslated($pageId, $fallbackLanguageIds));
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
     * @param array<mixed> $languageIds
     */
    private function isTranslated(int $pageId, array $languageIds): bool
    {
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable('pages');

        return (int)$queryBuilder
            ->count('uid')
            ->from('pages')
            ->where(
                $queryBuilder->expr()->eq('l10n_parent', $queryBuilder->createNamedParameter($pageId, Connection::PARAM_INT)),
                $queryBuilder->expr()->in('sys_language_uid', $queryBuilder->createNamedParameter($languageIds, Connection::PARAM_INT_ARRAY)),
            )
            ->executeQuery()
            ->fetchOne() > 0;
    }
}
