<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApi\Serializer\Processing;

use MaikSchneider\TcaApi\Cache\CacheTagCollector;
use MaikSchneider\TcaApi\Configuration\ColumnDefinition;
use Masterminds\HTML5;
use Psr\Log\LoggerInterface;
use TYPO3\CMS\Core\LinkHandling\LinkService;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Frontend\ContentObject\ContentObjectRenderer;
use TYPO3\CMS\Frontend\Typolink\LinkFactory;
use TYPO3\CMS\Frontend\Typolink\UnableToLinkException;

/**
 * Resolves the typolinks (t3://…) that the RTE stores in anchor hrefs, so API
 * clients receive the URLs the frontend renders.
 *
 * Works like the core's <f:transform.html>: the HTML is parsed with the core's
 * HTML5 parser and every typolink goes through the LinkFactory, which applies
 * the request language and page visibility. A link the LinkFactory cannot build,
 * e.g. to a deleted page or a page unavailable in the request language, is
 * unwrapped to its content like the frontend does. So is a link whose building
 * throws, e.g. in a RecordCreationEvent listener: the failure is logged as a
 * warning and the rest of the field stays intact.
 */
final readonly class RichTextProcessor implements ColumnProcessorInterface
{
    public function __construct(
        private HTML5 $htmlParser,
        private LinkFactory $linkFactory,
        private LinkService $linkService,
        private CacheTagCollector $cacheTagCollector,
        private ProcessorGuard $processorGuard,
        private LoggerInterface $logger,
    ) {
    }

    public function process(mixed $value, ColumnDefinition $config, array $context): mixed
    {
        $request = LinkLanguageResolver::contextRequest($context);
        if (!\is_string($value) || !str_contains($value, 't3://') || $request === null) {
            return $value;
        }

        $contentObjectRenderer = GeneralUtility::makeInstance(ContentObjectRenderer::class);
        $contentObjectRenderer->setRequest($request);

        $fragment = $this->htmlParser->parseFragment($value);
        $document = $fragment->ownerDocument;
        $root = $document->createElement('div');
        $document->appendChild($root);
        $root->appendChild($fragment);

        foreach (iterator_to_array($root->getElementsByTagName('a')) as $anchor) {
            if (str_starts_with($anchor->getAttribute('href'), 't3://')) {
                $this->resolveAnchor($anchor, $contentObjectRenderer, $context);
            }
        }

        return $this->htmlParser->saveHTML($root->childNodes);
    }

    private function resolveAnchor(\DOMElement $anchor, ContentObjectRenderer $contentObjectRenderer, array $context): void
    {
        $typolink = $anchor->getAttribute('href');
        try {
            $linkDetails = $this->linkService->resolve($typolink);
        } catch (\Exception) {
            $linkDetails = [];
        }

        // Record links are configured in the frontend TypoScript (config.recordLinks),
        // which API requests don't load, so they would always fail to resolve.
        if (($linkDetails['type'] ?? null) === LinkService::TYPE_RECORD) {
            return;
        }
        if (($linkDetails['type'] ?? null) === LinkService::TYPE_PAGE) {
            $this->cacheTagCollector->addPageLinkTags((int)($linkDetails['pageuid'] ?? 0));
        }

        try {
            $linkResult = $this->linkFactory->create(
                '',
                ['parameter' => $typolink, 'forceAbsoluteUrl' => true],
                $contentObjectRenderer,
            );
        } catch (UnableToLinkException) {
            $this->unwrap($anchor);

            return;
        } catch (\Throwable $throwable) {
            // Building a link runs project code (e.g. RecordCreationEvent listeners),
            // so one failing link must not cost the whole field.
            if ($this->processorGuard->isDebugMode(LinkLanguageResolver::contextRequest($context))) {
                throw $throwable;
            }
            $this->logger->warning('TCA API rich text link could not be built', [
                'table'     => $context['table'] ?? null,
                'uid'       => $context['rawRow']['uid'] ?? null,
                'column'    => $context['column'] ?? null,
                'link'      => $typolink,
                'exception' => $throwable::class,
                'message'   => $throwable->getMessage(),
                'file'      => $throwable->getFile(),
                'line'      => $throwable->getLine(),
            ]);
            $this->unwrap($anchor);

            return;
        }
        // LinkService falls back to the raw URL for a typolink it cannot resolve,
        // e.g. a folder in a removed storage, so the "resolved" link is still t3://.
        $url = $linkResult->getUrl();
        if ($url === '' || str_starts_with($url, 't3://')) {
            $this->unwrap($anchor);

            return;
        }

        $anchor->setAttribute('href', $url);
        // Attributes the editor stored (e.g. target, title) win over those the link builder derives.
        foreach (array_filter($linkResult->getAttributes()) as $name => $attributeValue) {
            if (!$anchor->hasAttribute($name)) {
                $anchor->setAttribute($name, (string)$attributeValue);
            }
        }
    }

    private function unwrap(\DOMElement $anchor): void
    {
        $parent = $anchor->parentNode;
        while ($anchor->firstChild !== null) {
            $parent?->insertBefore($anchor->firstChild, $anchor);
        }
        $parent?->removeChild($anchor);
    }
}
