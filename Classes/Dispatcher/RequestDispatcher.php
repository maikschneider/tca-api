<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApi\Dispatcher;

use MaikSchneider\TcaApi\Cache\CacheTagCollector;
use MaikSchneider\TcaApi\Configuration\ApiDefinition;
use MaikSchneider\TcaApi\Configuration\StoragePidResolver;
use MaikSchneider\TcaApi\DataAccess\DataRepository;
use MaikSchneider\TcaApi\Enum\AccessRole;
use MaikSchneider\TcaApi\Event\BeforeOperationEvent;
use MaikSchneider\TcaApi\Exception\StoragePidResolutionException;
use MaikSchneider\TcaApi\Filter\FilterValueException;
use MaikSchneider\TcaApi\Http\EntityTag;
use MaikSchneider\TcaApi\OpenApi\HydraApiDocumentationBuilder;
use MaikSchneider\TcaApi\OpenApi\HydraEntrypointBuilder;
use MaikSchneider\TcaApi\OpenApi\OpenApiBuilder;
use MaikSchneider\TcaApi\Registry\ApiRegistry;
use MaikSchneider\TcaApi\Registry\HandlerRegistry;
use MaikSchneider\TcaApi\Security\AccessController;
use MaikSchneider\TcaApi\Security\Authentication\AuthenticatorChain;
use MaikSchneider\TcaApi\Security\Authentication\Principal;
use MaikSchneider\TcaApi\Security\PreviewAspect;
use MaikSchneider\TcaApi\Security\PreviewAuthorizer;
use MaikSchneider\TcaApi\Serializer\HydraResponseBuilder;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Core\Cache\Frontend\FrontendInterface;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Context\VisibilityAspect;
use TYPO3\CMS\Core\Context\WorkspaceAspect;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\Entity\SiteLanguage;
use TYPO3\CMS\Core\Site\Entity\SiteSettings;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Core\Utility\PathUtility;

final class RequestDispatcher
{
    private const DEFAULT_ITEMS_PER_PAGE = 20;
    private const RESOURCE_ENTRYPOINT = '';
    private const RESOURCE_DOCS = 'docs.jsonld';
    private const RESOURCE_OPENAPI = 'openapi.json';
    private const RESOURCE_SWAGGER_UI = 'swagger-ui';

    /** Request header asking for a preview of a resource with general.preview; its value must be "1" or "true". */
    public const PREVIEW_HEADER = 'X-TCA-API-Preview';

    /** Request attribute the handlers see: true while the request previews. */
    public const PREVIEW_ATTRIBUTE = 'tca_api.preview';

    public function __construct(
        private readonly ResponseFactoryInterface $responseFactory,
        private readonly AccessController $accessController,
        private readonly AuthenticatorChain $authenticatorChain,
        private readonly HydraResponseBuilder $hydraResponseBuilder,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly DataRepository $dataRepository,
        private readonly ApiRegistry $apiRegistry,
        private readonly HandlerRegistry $handlerRegistry,
        private readonly OpenApiBuilder $openApiBuilder,
        private readonly HydraEntrypointBuilder $hydraEntrypointBuilder,
        private readonly HydraApiDocumentationBuilder $hydraApiDocumentationBuilder,
        private readonly CacheTagCollector $cacheTagCollector,
        private readonly FrontendInterface $cache,
        private readonly Context $context,
        private readonly PreviewAuthorizer $previewAuthorizer,
    ) {
    }

    public function dispatch(ServerRequestInterface $request, SiteSettings $siteSettings): ResponseInterface
    {
        $authentication = $this->authenticatorChain->authenticate($request);
        if ($authentication->principal === null) {
            return $this->unauthorized($authentication->challenge, $authentication->reason);
        }

        $ctx = new RequestContext($siteSettings, $request);
        $method = strtoupper($request->getMethod());
        $request = $request
            ->withAttribute(Principal::REQUEST_ATTRIBUTE, $authentication->principal)
            ->withAttribute('tca_api.language', $ctx->language)
            ->withAttribute('tca_api.language_id', $ctx->language?->getLanguageId());

        if ($ctx->resource === self::RESOURCE_OPENAPI) {
            if ($method !== 'GET') {
                return $this->methodNotAllowed();
            }

            $role = AccessRole::tryFrom((string)$siteSettings->get('tca_api.openApiExposed', 'PUBLIC'));
            if ($role === null || !$this->accessController->isAllowed($role, $request)) {
                return $this->notFound();
            }

            return $this->serveOpenApiSpec($ctx);
        }

        if ($ctx->resource === self::RESOURCE_SWAGGER_UI) {
            if ($method !== 'GET') {
                return $this->methodNotAllowed();
            }

            $role = AccessRole::tryFrom((string)$siteSettings->get('tca_api.swaggerUiEnabled', 'NONE'));
            if ($role === null || !$this->accessController->isAllowed($role, $request)) {
                return $this->notFound();
            }

            return $this->serveSwaggerUi($ctx);
        }

        if ($ctx->resource === self::RESOURCE_ENTRYPOINT) {
            if ($method !== 'GET') {
                return $this->methodNotAllowed();
            }
            return $this->serveHydraEntrypoint($ctx);
        }

        if ($ctx->resource === self::RESOURCE_DOCS) {
            if ($method !== 'GET') {
                return $this->methodNotAllowed();
            }
            return $this->serveHydraApiDocumentation($ctx);
        }

        if (!$ctx->isResourceAllowed($ctx->resource)) {
            return $this->notFound();
        }

        $config = $this->apiRegistry->get($ctx->resource);
        if ($config === null || !$ctx->isDefinitionEnabled($config)) {
            return $this->notFound();
        }

        // Records are read live unless the request previews; a backend session's
        // workspace or visibility (e.g. the admin panel's "show hidden records") alone
        // must not reach the output or the response cache.
        $aspects = [
            'workspace' => $this->context->getAspect('workspace'),
            'visibility' => $this->context->getAspect('visibility'),
            PreviewAspect::NAME => $this->context->hasAspect(PreviewAspect::NAME) ? $this->context->getAspect(PreviewAspect::NAME) : new PreviewAspect(),
        ];
        $this->context->setAspect('workspace', new WorkspaceAspect(0));
        $this->context->setAspect('visibility', new VisibilityAspect());
        try {
            return $this->dispatchResource($request, $ctx, $config, $method, $siteSettings);
        } finally {
            foreach ($aspects as $name => $aspect) {
                $this->context->setAspect($name, $aspect);
            }
        }
    }

    private function dispatchResource(ServerRequestInterface $request, RequestContext $ctx, ApiDefinition $config, string $method, SiteSettings $siteSettings): ResponseInterface
    {
        $operation = $this->resolveOperation($method, $ctx->uid, $config);
        if ($operation === null) {
            return $this->methodNotAllowed();
        }

        if ($operation !== 'userinfo' && !$config->hasOperation($operation)) {
            return $this->methodNotAllowed($operation);
        }

        try {
            $existingRecord = $this->resolveExistingRecord($operation, $ctx->uid, $config);
        } catch (StoragePidResolutionException $e) {
            return $this->internalError($e, $siteSettings);
        }
        if ($existingRecord === false) {
            return $this->notFound();
        }

        $accessError = $this->checkAccess($operation, $request, $config, $existingRecord, $siteSettings);
        if ($accessError !== null) {
            return $accessError;
        }

        $previewRequested = \in_array($operation, ['list', 'show'], true) && $config->preview && $this->isPreviewRequested($request);
        if (!$previewRequested) {
            return $this->executeOperation($request, $ctx, $config, $method, $operation, $existingRecord, $siteSettings, false);
        }

        // Preview responses carry unpublished records, and their errors (403, 500) must not
        // stand in for the live response either: no shared cache may keep them.
        return $this->executePreview($request, $ctx, $config, $method, $operation, $existingRecord, $siteSettings)
            ->withHeader('Cache-Control', 'private, no-store');
    }

    private function executePreview(ServerRequestInterface $request, RequestContext $ctx, ApiDefinition $config, string $method, string $operation, array $existingRecord, SiteSettings $siteSettings): ResponseInterface
    {
        try {
            $previewAspect = $this->previewAuthorizer->authorize($request, $config);
        } catch (StoragePidResolutionException $e) {
            return $this->internalError($e, $siteSettings);
        }
        if ($previewAspect === null) {
            return $this->forbidden('preview', $siteSettings);
        }

        $this->context->setAspect('visibility', new VisibilityAspect(includeHiddenPages: true, includeHiddenContent: true, includeScheduledRecords: true));
        $this->context->setAspect('workspace', new WorkspaceAspect($previewAspect->workspaceId()));
        $this->context->setAspect(PreviewAspect::NAME, $previewAspect);

        return $this->executeOperation($request->withAttribute(self::PREVIEW_ATTRIBUTE, true), $ctx, $config, $method, $operation, $existingRecord, $siteSettings, true);
    }

    private function executeOperation(ServerRequestInterface $request, RequestContext $ctx, ApiDefinition $config, string $method, string $operation, array $existingRecord, SiteSettings $siteSettings, bool $preview): ResponseInterface
    {
        $beforeOperationEvent = new BeforeOperationEvent($operation, $request, $config);
        $this->eventDispatcher->dispatch($beforeOperationEvent);

        if ($beforeOperationEvent->isPropagationStopped()) {
            return $this->forbidden($operation, $siteSettings);
        }

        $request = $this->withRequestAttributes($request, $method, $ctx->uid, $operation, $config, $siteSettings, $ctx->language)
            ->withAttribute('tca_api.existing_record', $existingRecord)
            // Relations to resources outside this list render as uids, not IRIs this site would answer with 404.
            ->withAttribute('tca_api.allowed_resources', $ctx->servedResourceNames($this->apiRegistry->getAll()));

        // ── Cache: check for hit on cacheable read operations ────────────
        // A preview neither reads nor writes the cache, whatever its status.
        $cacheKey = null;
        if (!$preview && $ctx->isCacheEnabled($config) && \in_array($operation, ['list', 'show'], true)) {
            try {
                $cacheKey = $this->buildCacheKey($operation, $config, $request);
            } catch (StoragePidResolutionException $e) {
                return $this->internalError($e, $siteSettings);
            }
        }

        if ($cacheKey !== null) {
            $cached = $this->cache->get($cacheKey);
            if ($cached !== false) {
                $response = $this->responseFactory->createResponse(200)
                    ->withHeader('Content-Type', 'application/ld+json')
                    ->withHeader('X-TCA-API-Cache', 'HIT');
                $response->getBody()->write((string)$cached);
                return $this->answerConditionally($request, $response, (string)$cached);
            }
        }

        // ── Activate cache tag collection for cache-miss path ────────────
        if ($cacheKey !== null) {
            $this->cacheTagCollector->activate();
            $this->cacheTagCollector->addTag($config->table);
        }

        $response = null;
        try {
            foreach ($this->handlerRegistry->getHandlers() as $handler) {
                if ($handler->supports($request, $operation, $config)) {
                    $response = $handler->handle($request, $config);
                    break;
                }
            }
        } catch (FilterValueException $e) {
            $this->cacheTagCollector->reset();
            return $this->hydraResponseBuilder->buildError(400, $e->getMessage(), 'Bad Request');
        } catch (\RuntimeException $e) {
            $this->cacheTagCollector->reset();
            return $this->internalError($e, $siteSettings);
        }

        if ($response === null) {
            $this->cacheTagCollector->reset();
            return $this->methodNotAllowed($operation);
        }

        // A hit is replayed as 200, so any other status must not be stored.
        if ($cacheKey !== null && $response->getStatusCode() !== 200) {
            $this->cacheTagCollector->reset();
            return $response;
        }

        // ── Cache: store response and attach tags on miss ────────────────
        if ($cacheKey !== null) {
            $body = (string)$response->getBody();
            $tags = $this->cacheTagCollector->getTags();
            $lifetime = min($config->cache->lifetime, $this->cacheTagCollector->getLifetimeLimit() ?? $config->cache->lifetime);
            $this->cacheTagCollector->reset();

            if ($lifetime > 0) {
                $this->cache->set($cacheKey, $body, $tags, $lifetime);
            }

            $response = $response->withHeader('X-TCA-API-Cache', 'MISS');
            if ($tags !== []) {
                $response = $response->withHeader('X-Cache-Tag-Count', (string)\count($tags));
                $joined = implode(',', $tags);
                if (\strlen($joined) <= 4096) {
                    $response = $response->withHeader('X-Cache-Tags', $joined);
                }
            }

            return $this->answerConditionally($request, $response, $body);
        }

        return $response;
    }

    private function answerConditionally(ServerRequestInterface $request, ResponseInterface $response, string $body): ResponseInterface
    {
        $entityTag = EntityTag::forBody($body);
        $response = $response->withHeader('ETag', (string)$entityTag);
        if (!$entityTag->isListedIn($request->getHeaderLine('If-None-Match'))) {
            return $response;
        }

        return $response
            ->withStatus(304)
            ->withoutHeader('Content-Type')
            ->withoutHeader('Content-Length')
            ->withBody($this->responseFactory->createResponse()->getBody());
    }

    private function isPreviewRequested(ServerRequestInterface $request): bool
    {
        return \in_array(strtolower(trim($request->getHeaderLine(self::PREVIEW_HEADER))), ['1', 'true'], true);
    }

    private function resolveOperation(string $method, ?int $uid, ApiDefinition $config): ?string
    {
        if ($config->isUserInfo()) {
            return $method === 'GET' ? 'userinfo' : null;
        }

        return match ($method) {
            'GET'          => $uid !== null ? 'show' : 'list',
            'POST'         => $uid === null ? 'create' : null,
            'PUT', 'PATCH' => $uid !== null ? 'update' : null,
            'DELETE'       => $uid !== null ? 'delete' : null,
            default        => null,
        };
    }

    /**
     * Returns the existing record for update/delete, an empty array when no lookup is needed,
     * or false when the record does not exist (→ 404).
     *
     * The record is read without a language overlay: update and delete write the
     * record with this uid, so access (e.g. OWNER) is decided on that record, not
     * on a translation that may belong to someone else. Its frontend user groups
     * restrict reading it, not writing it: the write role decides.
     */
    private function resolveExistingRecord(string $operation, ?int $uid, ApiDefinition $config): array|false
    {
        if ($uid === null || !\in_array($operation, ['update', 'delete'], true)) {
            return [];
        }

        return $this->dataRepository->findById($config->table, $uid, $config, ignoreFrontendGroups: true) ?? false;
    }

    private function checkAccess(string $operation, ServerRequestInterface $request, ApiDefinition $config, array $existingRecord, SiteSettings $siteSettings): ?ResponseInterface
    {
        if ($operation === 'userinfo') {
            if (!Principal::fromRequest($request)->isFrontendUser()
                || !$this->accessController->isOperationInScope($request, $config->resourceName, 'userinfo')
            ) {
                return $this->forbidden('userinfo', $siteSettings);
            }
            return null;
        }

        $requiredRole = $config->securityRole($operation);
        if (!$this->accessController->isAllowed($requiredRole, $request, $existingRecord, $config)
            || !$this->accessController->isOperationInScope($request, $config->resourceName, $operation)
        ) {
            return $this->forbidden($operation, $siteSettings);
        }

        return null;
    }

    private function withRequestAttributes(ServerRequestInterface $request, string $method, ?int $uid, string $operation, ApiDefinition $config, SiteSettings $siteSettings, ?SiteLanguage $language): ServerRequestInterface
    {
        $params = $request->getQueryParams();
        $defaultItemsPerPage = (int)$siteSettings->get('tca_api.defaultItemsPerPage', self::DEFAULT_ITEMS_PER_PAGE);
        $itemsPerPage = max(1, (int)($params['itemsPerPage'] ?? $config->itemsPerPage ?? $defaultItemsPerPage));
        if ($config->maxItemsPerPage !== null) {
            $itemsPerPage = min($itemsPerPage, $config->maxItemsPerPage);
        }
        $filters = $this->resolveFilterParams($params, $config);

        return $request
            ->withAttribute('tca_api.uid', $uid)
            ->withAttribute('tca_api.operation', $operation)
            ->withAttribute('tca_api.fields', \is_array($params['fields'] ?? null) ? $params['fields'] : [])
            ->withAttribute('tca_api.page', max(1, (int)($params['page'] ?? 1)))
            ->withAttribute('tca_api.items_per_page', $itemsPerPage)
            ->withAttribute('tca_api.filters', $filters)
            ->withAttribute('tca_api.order', \is_array($params['order'] ?? null) ? $params['order'] : [])
            ->withAttribute('tca_api.language', $language)
            ->withAttribute('tca_api.language_id', $language?->getLanguageId())
            ->withAttribute('tca_api.partial', $method === 'PATCH');
    }

    private function resolveFilterParams(array $params, ApiDefinition $config): array
    {
        $filters = \is_array($params['filters'] ?? null) ? $params['filters'] : [];

        foreach ($config->filters as $column => $filterDef) {
            if (!$filterDef->isPrivate && !isset($filters[$column]) && isset($params[$column])) {
                $filters[$column] = $params[$column];
            }
        }

        return $filters;
    }

    private function serveHydraEntrypoint(RequestContext $ctx): ResponseInterface
    {
        $body = $this->hydraEntrypointBuilder->build($ctx);
        $response = $this->responseFactory->createResponse(200)
            ->withHeader('Content-Type', 'application/ld+json')
            ->withHeader('Link', $ctx->linkHeader());
        $response->getBody()->write(json_encode($body, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        return $response;
    }

    private function serveHydraApiDocumentation(RequestContext $ctx): ResponseInterface
    {
        $doc = $this->hydraApiDocumentationBuilder->build($ctx);
        $response = $this->responseFactory->createResponse(200)
            ->withHeader('Content-Type', 'application/ld+json');
        $response->getBody()->write(json_encode($doc, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        return $response;
    }

    private function serveOpenApiSpec(RequestContext $ctx): ResponseInterface
    {
        $spec     = $this->openApiBuilder->build($ctx);
        $response = $this->responseFactory->createResponse(200)
            ->withHeader('Content-Type', 'application/json');
        $response->getBody()->write((string)json_encode($spec, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        return $response;
    }

    private function serveSwaggerUi(RequestContext $ctx): ResponseInterface
    {
        $openApiUrl = json_encode($ctx->prefix . '/openapi.json');
        $cssUrl     = PathUtility::getPublicResourceWebPath('EXT:tca_api/Resources/Public/SwaggerUI/swagger-ui.css');
        $jsUrl      = PathUtility::getPublicResourceWebPath('EXT:tca_api/Resources/Public/SwaggerUI/swagger-ui-bundle.js');

        $html = <<<HTML
            <!DOCTYPE html>
            <html lang="en">
            <head>
                <meta charset="UTF-8">
                <meta name="viewport" content="width=device-width, initial-scale=1.0">
                <title>API Documentation</title>
                <link rel="stylesheet" href="{$cssUrl}">
                <style>
                    body { margin: 0; }
                    .swagger-ui .topbar { display: none; }
                </style>
            </head>
            <body>
            <div id="swagger-ui"></div>
            <script src="{$jsUrl}"></script>
            <script>
                // Sites under sub-paths share one origin and Swagger UI's origin-wide
                // authorization key, so credentials are kept per documentation page.
                try {
                    var server = location.origin + location.pathname;
                    if (localStorage.getItem('tca-api-authorized-server') !== server) {
                        localStorage.removeItem('authorized');
                        localStorage.setItem('tca-api-authorized-server', server);
                    }
                } catch (e) {}
                SwaggerUIBundle({
                    url: {$openApiUrl},
                    dom_id: '#swagger-ui',
                    presets: [SwaggerUIBundle.presets.apis],
                    layout: 'BaseLayout',
                    deepLinking: true,
                    persistAuthorization: true
                });
            </script>
            </body>
            </html>
            HTML;

        $response = $this->responseFactory->createResponse(200)
            ->withHeader('Content-Type', 'text/html; charset=utf-8');
        $response->getBody()->write($html);
        return $response;
    }

    /**
     * Generate a deterministic cache key from site, read scope, operation, resource, language and relevant query parameters.
     *
     * Returns null when an ignored parameter is present in the request (= bypass caching).
     */
    private function buildCacheKey(string $operation, ApiDefinition $config, ServerRequestInterface $request): ?string
    {
        $queryParams = $request->getQueryParams();
        $ignoredParams = $config->cache->parametersToIgnore;

        // If any ignored parameter is present, bypass caching entirely
        foreach ($ignoredParams as $ignored) {
            if (isset($queryParams[$ignored]) || (isset($queryParams['filters']) && \is_array($queryParams['filters']) && isset($queryParams['filters'][$ignored]))) {
                return null;
            }
        }

        // Build a deterministic set of relevant parameters
        $relevant = [];
        foreach (['page', 'itemsPerPage', 'order', 'fields'] as $key) {
            if (isset($queryParams[$key])) {
                $relevant[$key] = $queryParams[$key];
            }
        }

        // Use the already-resolved filters (covers both ?filters[x]=v and top-level ?x=v)
        $resolvedFilters = (array)$request->getAttribute('tca_api.filters', []);
        if ($resolvedFilters !== []) {
            ksort($resolvedFilters);
            $relevant['filters'] = $resolvedFilters;
        }

        ksort($relevant);

        $uid = $request->getAttribute('tca_api.uid');
        $uidPart = $uid !== null ? ':' . $uid : '';
        $languageId = $request->getAttribute('tca_api.language_id');
        $languagePart = \is_int($languageId) ? ':language:' . $languageId : ':language:none';

        $site = $request->getAttribute('site');
        $sitePart = $site instanceof Site ? 'site:' . $site->getIdentifier() . ':' : '';

        // Site-setting changes do not flush the response cache.
        $pids = StoragePidResolver::readPids($config);
        if ($pids !== null) {
            sort($pids, SORT_NUMERIC);
        }
        $pidPart = ':pids:' . json_encode($pids, JSON_THROW_ON_ERROR);

        // Relations to resources outside tca_api.allowedResources render differently.
        $allowed = (array)$request->getAttribute('tca_api.allowed_resources', []);
        sort($allowed);
        $allowedPart = ':allowed:' . json_encode($allowed, JSON_THROW_ON_ERROR);

        // Records restricted to frontend user groups are read only by their members.
        $groups = GeneralUtility::makeInstance(Context::class)->getPropertyFromAspect('frontend.user', 'groupIds', [0, -1]);
        $groups = array_map(intval(...), \is_array($groups) ? $groups : []);
        sort($groups, SORT_NUMERIC);
        $groupPart = ':groups:' . implode(',', array_unique($groups));

        $varyParameters = $this->normaliseCacheParameters(array_intersect_key($queryParams, array_flip($config->cache->varyByParameters)));
        $varyPart = $varyParameters !== [] ? ':vary:' . serialize($varyParameters) : '';

        return md5($sitePart . $operation . ':' . $config->resourceName . $uidPart . $languagePart . $pidPart . $allowedPart . $groupPart . ':' . json_encode($relevant, JSON_THROW_ON_ERROR) . $varyPart);
    }

    private function normaliseCacheParameters(array $parameters): array
    {
        if (!array_is_list($parameters)) {
            ksort($parameters, SORT_STRING);
        }
        foreach ($parameters as &$value) {
            if (\is_array($value)) {
                $value = $this->normaliseCacheParameters($value);
            }
        }
        unset($value);

        return $parameters;
    }

    private function internalError(\RuntimeException $e, SiteSettings $siteSettings): ResponseInterface
    {
        $description = (bool)$siteSettings->get('tca_api.debugMode', false)
            ? $e->getMessage()
            : 'An internal error occurred';

        return $this->hydraResponseBuilder->buildError(500, $description, 'Internal Server Error');
    }

    private function notFound(): ResponseInterface
    {
        return $this->hydraResponseBuilder->buildError(404, 'Resource not found', 'Not Found');
    }

    private function methodNotAllowed(?string $operation = null): ResponseInterface
    {
        $description = $operation !== null
            ? sprintf("Operation '%s' is not available on this resource", $operation)
            : 'Method not allowed';

        return $this->hydraResponseBuilder->buildError(405, $description, 'Method Not Allowed');
    }

    private function unauthorized(string $challenge, string $reason): ResponseInterface
    {
        $response = $this->hydraResponseBuilder->buildError(401, $reason, 'Unauthorized');

        return $challenge !== '' ? $response->withHeader('WWW-Authenticate', $challenge) : $response;
    }

    private function forbidden(string $operation, SiteSettings $siteSettings): ResponseInterface
    {
        $description = (bool)$siteSettings->get('tca_api.debugMode', false)
            ? 'Insufficient permissions for operation: ' . $operation
            : 'Access Denied';

        return $this->hydraResponseBuilder->buildError(403, $description, 'Access Denied');
    }
}
