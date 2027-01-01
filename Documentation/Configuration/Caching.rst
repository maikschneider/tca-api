..  _caching:

=======
Caching
=======

TCA_API supports tag-based HTTP response caching for ``list`` and ``show``
operations. When enabled, responses are stored in a TYPO3 cache and served
from there on subsequent identical requests — bypassing the database query and
serialization entirely.

Configuration
=============

Add a ``cache`` section to any resource definition:

..  code-block:: php

    return [
        'general' => [
            'table'        => 'tx_myext_domain_model_article',
            'resourceName' => 'articles',
            'resourceType' => 'Article',
            'operations'   => ['list', 'show'],
        ],
        'cache' => [
            'enabled'            => true,
            'lifetime'           => 3600,          // seconds; default: 86400
            'parametersToIgnore' => ['preview'],   // bypass cache when ?preview=… present
            'varyByParameters'   => ['path', 'depth'],
        ],
    ];

.. list-table::
   :header-rows: 1
   :widths: 25 10 15 50

   * - Key
     - Required
     - Default
     - Description
   * - ``enabled``
     - No
     - ``false``
     - Enable caching for this resource.
   * - ``lifetime``
     - No
     - ``86400``
     - Cache TTL in seconds. Shortened to the next ``starttime`` or
       ``endtime`` of the served records (see :ref:`caching-scheduled-records`)
       and by listeners (see :ref:`caching-limit-lifetime`).
   * - ``parametersToIgnore``
     - No
     - ``[]``
     - Query parameters that bypass the cache entirely when present in the
       request (top-level or nested under ``filters[…]``). Useful for preview
       or debug parameters.
   * - ``varyByParameters``
     - No
     - ``[]``
     - Additional top-level query parameters included in the response cache key.
       An array of non-empty strings, validated when the definition loads.
   * - ``enabledSetting``
     - No
     - *(none)*
     - Name of a boolean site setting. The cache is used only on sites where
       it is ``true``; without the key, ``enabled`` decides on every site. See
       :ref:`cache-enabled-setting`.

Vary by additional parameters
=============================

By default the query inputs used for the key are ``page``, ``itemsPerPage``,
``order``, ``fields`` and resolved filters. Custom handlers and
``AfterOperationEvent`` listeners may read other parameters. List those names
in ``cache.varyByParameters`` so their responses are cached separately:
``?path=/about`` and ``?path=/access`` then each produce a MISS followed by
HITs for the same value.

Only the named top-level parameters are added; unrelated parameters continue
to behave as before. Names and nested map keys are sorted recursively; list
order and scalar values are preserved. A missing parameter differs from an
empty string or ``'0'``. Omitting ``varyByParameters`` or setting it to ``[]``
leaves existing keys unchanged. ``parametersToIgnore`` still takes precedence:
a parameter listed there bypasses caching even if it also appears in
``varyByParameters``.

Cache flow
==========

For every ``GET`` request to a cached resource the dispatcher:

1. Builds a cache key from the site, resolved read pages, operation, resource
   name, UID, sorted query parameters, and the resolved language id (see
   :ref:`languages`). Different sites, storage scopes and locales never share
   a cache entry. Invalid storage-page settings fail before a cache hit.
2. Checks the ``tca_api`` TYPO3 cache.
3. **HIT** — returns the stored response body with ``X-TCA-API-Cache: HIT``
   header.
4. **MISS** — runs the handler, serializes records (tagging each one as
   ``{table}_{uid}``), stores the response, and returns it with
   ``X-TCA-API-Cache: MISS`` and ``X-Cache-Tags`` headers.

Only responses with status ``200`` are stored. Any other status, e.g. a
``404`` for a missing record or a ``400`` for an unsortable ``order``, is
returned as is, without ``X-TCA-API-Cache`` and cache tag headers, and the
next request runs the handler again.

Response headers
----------------

.. list-table::
   :header-rows: 1
   :widths: 30 70

   * - Header
     - Value
   * - ``X-TCA-API-Cache``
     - ``HIT`` or ``MISS`` (``200`` and ``304`` responses only)
   * - ``ETag``
     - Changes with the response body, see :ref:`caching-conditional-requests`
   * - ``X-Cache-Tags``
     - Space-separated list of tags for the records in this response,
       e.g. ``tx_myext_domain_model_article_1 tx_myext_domain_model_article_2``

..  _caching-conditional-requests:

Conditional requests
====================

Responses of a cached resource carry an ``ETag``. A client that sends it back
as ``If-None-Match`` gets ``304 Not Modified`` without a body as long as the
response is unchanged, so it doesn't download it again:

..  code-block:: bash

    curl -i https://example.org/_api/articles
    # 200, ETag: W/"3c1232606ef4bc35a8c375a516dea32c"

    curl -i -H 'If-None-Match: W/"3c1232606ef4bc35a8c375a516dea32c"' \
        https://example.org/_api/articles
    # 304, no body

Access is checked before, as for every request. Responses of resources
without ``cache``, previews and errors have no ``ETag``.

Apache with the :file:`.htaccess` of TYPO3
------------------------------------------

The :file:`.htaccess` TYPO3 creates removes the ``ETag`` of every response.
Keep it for the API by replacing its line ``Header unset ETag`` with:

..  code-block:: apache

    Header unset ETag "expr=-z resp('X-TCA-API-Cache')"

``FileETag None`` below that line can stay: it only concerns static files.

Apache with compression and a shared cache
------------------------------------------

Apache appends ``-gzip`` or ``-br`` to the ``ETag`` of a compressed ``200``,
but usually not to that of the ``304``. The API recognizes both, so clients
need no change. A CDN or reverse proxy may not match the ``304`` to its stored
response, though. To send the same ``ETag`` on both, turn the suffix off in the
server or virtual host configuration. The directives are not allowed in
:file:`.htaccess`, and ``DeflateAlterETag`` needs Apache 2.4.58 or later:

..  code-block:: apache

    <IfModule mod_deflate.c>
        DeflateAlterETag NoChange
    </IfModule>
    <IfModule mod_brotli.c>
        BrotliAlterETag NoChange
    </IfModule>

Apache also leaves ``Accept-Encoding`` out of the ``Vary`` header of the
``304``. Add it in :file:`.htaccess`, below the ``Header unset ETag`` line:

..  code-block:: apache

    Header merge Vary Accept-Encoding "expr=-n resp('X-TCA-API-Cache')"

..  _caching-scheduled-records:

Scheduled records
=================

Like the TYPO3 page cache, an entry expires when a record of the resource's
table starts or ends. If the table has a ``starttime`` or ``endtime`` field
in ``ctrl.enablecolumns``, the entry lifetime on a cache miss is capped at the
next future value:

*   ``list``: of all records the request selects, ignoring their time window:
    the same storage pages, record types, language and filters, on every
    page of the result. Hidden and deleted records don't count.
*   ``show``: of the record itself.
*   On a non-default language, the translations in that language count too.

This costs one query per cache miss. Tables without these fields and cache
hits run no extra query. Related records (embedded relations, file references)
are not taken into account; limit the lifetime for them yourself, see below.

..  _caching-limit-lifetime:

Limiting the lifetime
=====================

Every entry is stored with ``lifetime``, capped at the next transition of the
resource's own records (see :ref:`caching-scheduled-records`). When a response
also changes at a time tca-api doesn't know, e.g. when the categories an
``articles`` resource embeds have a ``starttime``, a listener or operation
handler can shorten the lifetime of the entry it contributes to via
``CacheTagCollector::limitLifetime()``:

..  code-block:: php

    use MaikSchneider\TcaApi\Cache\CacheTagCollector;
    use MaikSchneider\TcaApi\Event\AfterOperationEvent;
    use TYPO3\CMS\Core\Attribute\AsEventListener;
    use TYPO3\CMS\Core\Database\Connection;
    use TYPO3\CMS\Core\Database\ConnectionPool;
    use TYPO3\CMS\Core\Database\Query\Restriction\StartTimeRestriction;

    #[AsEventListener('myext/limit-api-cache-lifetime')]
    final class LimitApiCacheLifetime
    {
        public function __construct(
            private readonly CacheTagCollector $cacheTagCollector,
            private readonly ConnectionPool $connectionPool,
        ) {}

        public function __invoke(AfterOperationEvent $event): void
        {
            if ($event->getConfig()->resourceName !== 'articles'
                || !$this->cacheTagCollector->isActive()
            ) {
                return;
            }

            $nextStarttime = $this->findNextStarttime('sys_category');
            if ($nextStarttime !== null) {
                $this->cacheTagCollector->limitLifetime($nextStarttime - $GLOBALS['EXEC_TIME']);
            }
        }

        private function findNextStarttime(string $table): ?int
        {
            $queryBuilder = $this->connectionPool->getQueryBuilderForTable($table);
            $queryBuilder->getRestrictions()->removeByType(StartTimeRestriction::class);
            $next = $queryBuilder
                ->selectLiteral($queryBuilder->expr()->min('starttime'))
                ->from($table)
                ->where($queryBuilder->expr()->gt(
                    'starttime',
                    $queryBuilder->createNamedParameter($GLOBALS['SIM_ACCESS_TIME'], Connection::PARAM_INT),
                ))
                ->executeQuery()
                ->fetchOne();

            return $next === null || $next === false ? null : (int)$next;
        }
    }

*   The entry is stored with the smaller of ``lifetime`` and the smallest
    limit of the request; a limit can't extend ``lifetime``.
*   A limit below ``1`` skips storing the response.
*   Calls outside a cache miss of ``list`` or ``show`` (cache disabled, cache
    hit, write operations) are ignored.
*   Without a call the lifetime is unchanged.

Cache invalidation
==================

Cache entries are invalidated automatically from two sources:

*   **TYPO3 backend edits** — the ``tca_api`` cache is in the cache group
    ``pages``, so DataHandler flushes it like the page cache: whenever a record is
    created, updated, or deleted through the backend, all cached responses tagged
    with the affected table (``{table}``) or record (``{table}_{uid}``) are
    flushed. Clear-cache commands with explicit tags
    (``TCEMAIN.clearCacheCmd = cacheTag:…``) flush those tags too.
*   **API write operations** (``POST``, ``PUT``, ``PATCH``, ``DELETE``) — each
    write dispatches an ``AfterWriteEvent`` and ``WriteCacheInvalidationListener``
    flushes the affected tags: ``create`` flushes the table tag (``{table}``);
    ``update`` and ``delete`` flush both the table tag (``{table}``) and the
    record tag (``{table}_{uid}``). Writing a record via the API and reading it
    back immediately returns the fresh state.

..  note::

    Like the TYPO3 page cache, an entry is flushed by the records it contains,
    not by records that join it later. A response listing the reverse side of
    a relation, e.g. a category with its ``items``, is not flushed when an
    editor links another record to that category, because the change is
    written to the other record. Flush such responses with a clear-cache
    command on the storage page of the linking records:

    ..  code-block:: typoscript

        TCEMAIN.clearCacheCmd = cacheTag:sys_category

    or use a short ``lifetime`` for the resource.

Cache backend
=============

The extension registers the ``tca_api`` cache in the cache group ``pages``, so
``typo3 cache:flush``, ``cache:flush --group=pages`` and "Flush frontend caches"
in the backend empty it. Groups you set in ``cacheConfigurations['tca_api']``
are kept; without ``pages`` among them, backend edits no longer invalidate
cached responses and you have to flush the cache yourself. The backend
defaults to TYPO3's ``Typo3DatabaseBackend`` (tables
``cf_tca_api`` / ``cf_tca_api_tags``). For production use, configure a faster
backend in :file:`config/system/settings.php` (or :file:`LocalConfiguration.php`):

..  code-block:: php

    $GLOBALS['TYPO3_CONF_VARS']['SYS']['caching']['cacheConfigurations']['tca_api'] = [
        'backend'  => \TYPO3\CMS\Core\Cache\Backend\FileBackend::class,
        'frontend' => \TYPO3\CMS\Core\Cache\Frontend\VariableFrontend::class,
        'options'  => ['defaultLifetime' => 86400],
    ];

A Redis or Memcached backend can further reduce response times for
high-traffic deployments.
