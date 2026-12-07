..  _resource-definition:

===================
Resource Definition
===================

Resources are defined as PHP files placed in any active extension's
:file:`Configuration/TcaApi/` directory. **No manual registration is needed** —
the extension auto-discovers all :file:`*.php` files from every active package's
:file:`Configuration/TcaApi/` directory at boot time and caches the result.

Each file returns a PHP array with the resource configuration.

To modify a resource defined by a third-party package, place an override file
in :file:`Configuration/TcaApi/Overrides/` — see :ref:`configuration-overrides`.

Cache section
=============

The optional ``cache`` section enables response caching for ``list`` and
``show``. ``varyByParameters`` adds query inputs read by custom handlers or
listeners to the cache key:

..  code-block:: php

    'cache' => [
        'enabled'          => true,
        'varyByParameters' => ['path', 'depth'],
    ],

``varyByParameters`` defaults to ``[]`` and must be an array of non-empty
strings; invalid values fail when the definition loads. The named top-level
query parameters are normalised with sorted map keys, preserving list order
and distinguishing missing from empty values. Without this option, keys stay
unchanged. ``enabledSetting`` switches the cache per site, see
:ref:`cache-enabled-setting`. See :ref:`caching` for all cache options and
bypass behaviour.

General section
===============

The ``general`` key defines the basic resource properties:

..  code-block:: php

    return [
        'general' => [
            'table'        => 'tx_myext_domain_model_article',
            'resourceName' => 'articles',
            'resourceType' => 'Article',
            // operations defaults to ['list', 'show'] — omit for read-only resources
            'itemsPerPage' => 20,
            'storagePid'   => 1,
        ],
    ];

.. list-table::
   :header-rows: 1
   :widths: 20 80

   * - Key
     - Description
   * - ``table``
     - TYPO3 database table name.
   * - ``resourceName``
     - URL slug used in ``/_api/{resourceName}``.
   * - ``resourceType``
     - JSON-LD ``@type`` value.
   * - ``type``
     - Set to ``'userinfo'`` to create a :ref:`userinfo endpoint <userinfo>`.
   * - ``operations``
     - Array of enabled operations: ``list``, ``show``, ``create``, ``update``,
       ``delete``. Defaults to ``['list', 'show']`` when omitted. ``[]`` makes an
       :ref:`embed-only resource <embed-access>` without an endpoint.
   * - ``itemsPerPage``
     - Default page size for list operations (overrides the global site setting).
   * - ``maxItemsPerPage``
     - Upper limit for ``itemsPerPage``; when set, the requested page size is
       clamped to this value. No limit when omitted.
   * - ``storagePid``
     - Page ID for newly created records, or a ``{$site.setting}``
       placeholder resolved per site (see :ref:`site-storage-pages`). Also
       constrains reads to this page unless ``readStoragePids`` is set. When
       omitted, reads are not pid-constrained and writes target page 0. Any
       other value fails at boot.
   * - ``readStoragePids``
     - Widens the read-side pid constraint independently of ``storagePid``.
       Accepts an array (``[42, 17, 5]``) or comma-separated list
       (``'42,17,5'``) — reads then use ``pid IN (...)`` — or the sentinel
       ``'*'`` to read from all pages regardless of the write target. Entries
       may be ``{$site.setting}`` placeholders. When omitted, reads fall back
       to ``storagePid``. This is the complete read set: list the write page
       explicitly if it should also be readable.
   * - ``recordTypes``
     - Scopes the resource to record types of the table's TCA ``ctrl.type``
       field (``CType``, ``doktype``, …). Accepts an array
       (``['textmedia', 'header']``), a comma-separated list or ``'*'`` for
       every type in ``$TCA[table]['types']``. In default mode each record then
       exposes only its type's columns; the options form
       (``['include' => …, 'schema' => 'table']``) keeps all table columns.
       When omitted, the resource serves records of every type with all
       columns — see :ref:`record-types`.
   * - ``writeMode``
     - Write execution strategy. ``acting_user`` (default) — DataHandler runs
       under the authenticated user identity, preserving the actor for audit
       purposes. ``system_admin`` — uses a synthetic backend-admin context,
       bypassing all TYPO3 ACL boundaries. Only enable for fully trusted,
       internal-only APIs.
   * - ``group``
     - OpenAPI tag grouping this resource's operations in Swagger UI. A string
       (``'Editorial'``) or an array with a ``name`` and optional
       ``description``. Defaults to ``resourceType`` — see
       :ref:`endpoint-grouping`.
   * - ``enabledSetting``
     - Name of a boolean site setting (``'myext.enabled'``) that enables the
       resource per site. Sites where the setting is not ``true`` don't serve
       or document the resource. When omitted, every site serves it — see
       :ref:`enabled-setting`.
   * - ``preview``
     - ``true`` lets ``list`` and ``show`` answer preview requests: hidden and
       scheduled records and workspace versions for permitted backend users.
       Default ``false`` — see :ref:`preview`.

Write mode
==========

By default, write operations (create, update, delete) run under the
**acting-user** context — TYPO3's DataHandler preserves the caller's identity
for audit purposes. Set ``writeMode`` to ``system_admin`` to bypass TYPO3 ACL
checks entirely. Only use this for trusted, back-channel APIs.

..  code-block:: php

    'general' => [
        'table'        => 'tx_myext_domain_model_article',
        'resourceName' => 'articles',
        'resourceType' => 'Article',
        'operations'   => ['create', 'update', 'delete'],
        'writeMode'    => 'system_admin',   // default: 'acting_user'
    ],

..  warning::

    ``system_admin`` mode bypasses all TYPO3 access-control restrictions on
    writes. Never use it for public-facing endpoints.

Storage pages (read vs. write)
==============================

``storagePid`` is the **single write target** — newly created records land
there. By default it also constrains reads to that one page. To read from
several pages while still writing into one, add ``readStoragePids``:

..  code-block:: php

    'general' => [
        'table'           => 'tx_myext_domain_model_article',
        'resourceName'    => 'articles',
        'resourceType'    => 'Article',
        'operations'      => ['list', 'show', 'create'],
        'storagePid'      => 42,            // writes go here
        'readStoragePids' => [42, 17, 5],   // reads span these pages
    ],

Use the sentinel ``'*'`` to read from every page regardless of the write
target:

..  code-block:: php

    'storagePid'      => 42,    // writes go here
    'readStoragePids' => '*',   // reads ignore pid entirely

``readStoragePids`` is the complete read set — it does **not** implicitly
include ``storagePid``. List the write page explicitly if it should be
readable too.

..  _site-storage-pages:

Storage pages per site
----------------------

When one resource serves several sites that keep their records on their own
page, point ``storagePid`` and ``readStoragePids`` at a site setting. The
``{$…}`` placeholder is resolved from the settings of the site that receives
the request:

..  code-block:: php

    'general' => [
        'table'           => 'tx_myext_entry',
        'resourceName'    => 'entries',
        'resourceType'    => 'Entry',
        'storagePid'      => '{$myext.storagePid}',
        'readStoragePids' => ['{$myext.storagePid}', '{$myext.sharedPid}'],
    ],

..  code-block:: yaml
    :caption: config/sites/tenant-a/config.yaml

    settings:
      myext:
        storagePid: 12
        sharedPid: 3

The resolved pid scopes every operation: ``list`` and ``show`` read only the
site's pages, ``update`` and ``delete`` of another site's record answer
``404``, and ``create`` stores the record, its inline-created relations and
its file references on the site's page.

A placeholder fails closed. When the setting is missing, empty, boolean, negative or
not an integer, the request answers ``500`` (the message names the setting
when ``tca_api.debugMode`` is on) and no query runs without the pid
constraint.

Response caching includes the site and its resolved read pages. Changing a
storage-page setting cannot reuse a response from the previous scope, and
an invalid setting fails even when a response was previously cached.

..  _enabled-setting:

Enabling a resource per site
============================

Resource definitions are registered for every site. An extension can ship
resources that only some sites serve: it names a boolean site setting in
``enabledSetting`` and defines that setting in its site set, ``false`` by
default:

..  code-block:: php
    :caption: EXT:my_ext/Configuration/TcaApi/Events.php

    'general' => [
        'table'          => 'tx_myext_event',
        'resourceName'   => 'events',
        'resourceType'   => 'Event',
        'enabledSetting' => 'myext.api.enabled',
    ],

..  code-block:: yaml
    :caption: EXT:my_ext/Configuration/Sets/MyExt/settings.definitions.yaml

    settings:
      myext.api.enabled:
        label: 'Serve the events API'
        type: bool
        default: false

A site opts in by depending on the set and setting the value to ``true``,
in the backend settings editor or in its configuration:

..  code-block:: yaml
    :caption: config/sites/main/settings.yaml

    myext:
      api:
        enabled: true

On a site where the setting is ``false`` or not defined (the site doesn't use
the set), the resource doesn't exist:

*   Every operation answers ``404`` with the body of an unknown resource,
    before a record is read, an event is dispatched or the response cache is
    consulted.
*   OpenAPI, the Hydra entrypoint and documentation, ``tca-api:openapi`` and
    the backend module leave it out.
*   Relations to it render the uid instead of an IRI, as for resources outside
    ``tca_api.allowedResources`` (see :ref:`site-settings`).

``enabledSetting`` adds to ``tca_api.allowedResources``: a resource must pass
both. Only the boolean ``true`` enables a resource, so declare the setting with
``type: bool``. An :ref:`override <configuration-overrides>` can set
``enabledSetting`` on a resource of another extension.

..  _cache-enabled-setting:

Enabling the response cache per site
====================================

``cache.enabled`` applies to every site. To let each site decide, name a
boolean site setting in ``cache.enabledSetting``:

..  code-block:: php
    :caption: EXT:my_ext/Configuration/TcaApi/Events.php

    'cache' => [
        'enabled'        => true,
        'enabledSetting' => 'myext.api.cache',
    ],

..  code-block:: yaml
    :caption: EXT:my_ext/Configuration/Sets/MyExt/settings.definitions.yaml

    settings:
      myext.api.cache:
        label: 'Cache API responses'
        type: bool
        default: false

The response cache is used where ``cache.enabled`` is ``true`` and the setting
is ``true``. Where the setting is ``false`` or not defined, ``list`` and
``show`` neither read nor store cache entries and send no ``X-TCA-API-Cache``
header. As with ``general.enabledSetting``, only the boolean ``true`` counts,
and the value must be a setting name; invalid values fail when the definition
loads. Without the key, ``cache.enabled`` decides on every site.

..  _record-types:

Record types
============

Tables with a TCA ``ctrl.type`` field — ``tt_content.CType``, ``pages.doktype``
— hold records of several types. ``recordTypes`` limits a resource to some of
them:

..  code-block:: php

    'general' => [
        'table'        => 'tt_content',
        'resourceName' => 'content',
        'resourceType' => 'Content',
        'operations'   => ['list', 'show', 'create', 'update'],
        'recordTypes'  => ['textmedia', 'header'],
    ],

The scope applies to every operation, not only to ``list``: a record of
another type answers ``404`` on ``show``, ``update`` and ``delete``, exactly
like a record on another page. A filter on the type column cannot do that,
because filters only narrow collections.

On writes:

*   A resource with **one** record type sets the type field on ``create``
    itself. A client may omit it; a different value is a ``422``.
*   A resource with **several** record types requires the type field on
    ``create`` and rejects values outside the list with ``422``
    (``INVALID_RECORD_TYPE``).
*   ``update`` cannot move a record to a type outside the list.

The OpenAPI schema describes the type field as an ``enum`` of the allowed
types. Unknown types, tables without ``ctrl.type`` and foreign-field types
(``'type' => 'local_field:foreign_field'``) fail at boot.

..  note::

    References are not scoped: a column referencing records of the table
    renders their IRI or uid regardless of ``recordTypes``, as it does for
    ``storagePid``. An embedded record is: one outside the related
    resource's pages or record types renders as a reference instead, see
    :ref:`embed-access`.

Relations into a scoped resource
--------------------------------

A reference to a related record carries its uid, not its type, so the API
cannot tell whether a resource scoped to record types serves it. A relation
that resolves its resource on its own therefore prefers a resource of the
table that serves every type. When all of them are scoped, it renders the
related records by uid (and embeds them without ``@id``) instead of linking
to an IRI that may answer ``404``.

To link anyway, name the resource on the relation column. Records of a type
the resource doesn't serve then answer ``404`` behind their link:

..  code-block:: php

    'columns' => [
        'shortcut' => ['resourceName' => 'web-pages'],
    ],

Recipe: pages
-------------

``pages.doktype`` works like ``CType``. Most page types are not content for
an API: sysfolders (``254``), the recycler (``255``), spacers (``199``) and
backend user sections (``6``). Scope a pages resource to the types a frontend
renders:

..  code-block:: php

    'general' => [
        'table'        => 'pages',
        'resourceName' => 'pages',
        'resourceType' => 'Page',
        'recordTypes'  => [1, 3, 4],   // standard, link, shortcut
    ],

Pages of other types answer ``404``, also on ``show`` by uid. Each page
exposes the fields of its type: a link page carries its URL (``link``, or
``url`` before TYPO3 v14) resolved like any typolink field, and a shortcut
page carries ``shortcut_mode`` and ``shortcut`` as a link to the target page.

Columns per record type
-----------------------

In default mode (no column declares ``groups``), each record exposes only the
columns of **its type's form** — the fields in the type's ``showitem``, with
palettes unpacked, in the same order. A ``header`` content element has no
``bodytext`` or ``assets``, a ``textmedia`` element does. System fields that
palettes carry (``hidden``, ``starttime``, ``sys_language_uid``, …) stay hidden
as everywhere else. The type field is always included, even for a type whose
form does not show it.

The type's ``columnsOverrides`` apply as well. A ``required`` or ``max`` set
for one type is validated only for records of that type, and FlexForm and
field processing use the type's configuration.

*   A collection over several types returns each item with its own columns.
*   On writes, columns outside the target type's form are ignored — the type
    being created or switched to, otherwise the record's current type.
*   The OpenAPI ``Read`` schema of a multi-type resource is a ``oneOf`` over
    one schema per type (``ContentTextmediaRead``, ``ContentHeaderRead``, …)
    with a ``discriminator`` on the type field. A single-type resource's
    ``Read`` and ``Write`` schemas describe that type. The ``Write`` schema of
    a multi-type resource lists the columns of all its types, because ``PATCH``
    bodies are partial and cannot be matched against a single type.

Declared ``columns`` keep their configuration but count only for the types
whose form contains them. Their TCA-derived validation follows the type's
``columnsOverrides`` too, while an explicit ``required`` or validator of the
same kind still takes precedence. Explicit mode keeps one column map for every
type: declared columns are the columns, see :ref:`record-types-explicit-mode`.

To scope a resource without changing its columns, use the options form with
``'schema' => 'table'``:

..  code-block:: php

    'recordTypes' => [
        'include' => ['textmedia', 'header'],   // default: '*'
        'schema'  => 'table',                   // default: 'type'
    ],

..  _record-types-explicit-mode:

Columns per record type in explicit mode
----------------------------------------

In explicit mode (a column declares ``groups``), every record carries all
declared columns and the OpenAPI spec has one ``Read`` schema, whatever its
type. ``'typeColumns' => true`` gives each record only the declared columns
of **its type's form** instead:

..  code-block:: php

    'general' => [
        'table'        => 'tt_content',
        'resourceName' => 'content',
        'resourceType' => 'Content',
        'recordTypes'  => [
            'include'     => ['text', 'image', 'uploads'],
            'typeColumns' => true,
        ],
    ],
    'columns' => [
        'CType'    => ['groups' => ['list', 'show']],
        'header'   => ['groups' => ['list', 'show']],
        'bodytext' => ['groups' => ['list', 'show']],
        'image'    => ['groups' => ['list', 'show']],
        'media'    => ['groups' => ['list', 'show']],
    ],

A ``text`` element carries ``CType``, ``header`` and ``bodytext``, an
``image`` element ``image`` instead of ``bodytext``. The form is read as in
default mode (``showitem``, palettes unpacked, ``columnsOverrides`` applied),
but only declared columns count, system fields included: a declared ``hidden``
is exposed for the types whose form shows it. A declared column that no form
contains is not exposed. A virtual property over a ``column`` follows that
column: it is exposed only for the types that expose the column. The OpenAPI ``Read`` schema is a ``oneOf`` over one
schema per type with a ``discriminator`` on the type field, as in default mode.

The option is checked at boot and fails with an
``InvalidApiDefinitionException`` when:

*   the resource is not in explicit mode, or uses ``'schema' => 'table'``.
*   the type field (``CType`` above) is not a declared column in the groups
    ``list`` and ``show``. The discriminator needs it in every response,
    also when the record is embedded by a ``list`` or ``show`` of another
    resource.
*   the resource has a ``create`` or ``update`` operation. Writing columns per
    type is not supported yet; ``delete`` is allowed.

Without ``typeColumns``, explicit configs keep their flat shape, including
``'schema' => 'type'`` in the options form.

``typeColumns`` shapes the responses; it is not an access boundary. Filters,
search and ``order`` apply to the table column for all records, and TYPO3
keeps the value of a column when the type of a record changes. Don't make a
column filterable, searchable or sortable when its values must stay hidden on
some types.

..  _endpoint-grouping:

Endpoint grouping (OpenAPI tags)
================================

By default each resource gets its own Swagger UI section, named after its
``resourceType``. Set ``group`` to place several resources under a shared,
named section:

..  code-block:: php

    'general' => [
        'table'        => 'tx_myext_domain_model_article',
        'resourceName' => 'articles',
        'resourceType' => 'Article',
        'group'        => 'Editorial',
    ],

Use the array form to add a description shown above the section:

..  code-block:: php

    'group' => [
        'name'        => 'Editorial',
        'description' => 'Editorial content endpoints',
    ],

Point several resources at the same ``name`` to merge them into one section.
Sections appear in resource-registration order; the first configured
``description`` for a group wins. Omitting ``group`` falls back to
``resourceType``, so grouping is fully opt-in and backward compatible.

Minimal example (zero-config)
==============================

Three keys are all that is needed for a public read-only resource. ``operations``
defaults to ``['list', 'show']`` and both are ``PUBLIC`` by default:

..  code-block:: php

    return [
        'general' => [
            'table'        => 'tx_myext_domain_model_article',
            'resourceName' => 'articles',
            'resourceType' => 'Article',
        ],
    ];

To enable write operations, add them explicitly and configure security:

..  code-block:: php

    use MaikSchneider\TcaApi\Enum\AccessRole;

    return [
        'general' => [
            'table'        => 'tx_myext_domain_model_article',
            'resourceName' => 'articles',
            'resourceType' => 'Article',
            'operations'   => ['list', 'show', 'create', 'update', 'delete'],
            'storagePid'   => 1,
        ],
        'security' => [
            'create' => AccessRole::FE_USER,
            'update' => AccessRole::FE_USER,
            'delete' => AccessRole::BE_ADMIN,
        ],
    ];

Full example
============

..  code-block:: php

    use MaikSchneider\TcaApi\Enum\AccessRole;
    use MaikSchneider\TcaApi\Filter\ExactFilter;
    use MaikSchneider\TcaApi\Filter\MmFilter;
    use MaikSchneider\TcaApi\Serializer\FileProcessing\FileProcessor;
    use MaikSchneider\TcaApi\Serializer\Processing\TypoLinkProcessor;

    return [
        'general' => [
            'table'        => 'tx_myext_domain_model_article',
            'resourceName' => 'articles',
            'resourceType' => 'Article',
            'operations'   => ['list', 'show', 'create', 'update', 'delete'],
        ],
        'columns' => [
            'title' => [
                'type'       => 'string',
                'groups'     => ['list', 'show', 'create', 'update'],
                'required'   => true,
                'validators' => [
                    ['type' => 'maxLength', 'max' => 20],
                    ['type' => 'minLength', 'min' => 3],
                    ['type' => 'regex', 'pattern' => '/^[\w\s]+$/u'],
                ],
            ],
            'color_id'   => ['groups' => ['list', 'show', 'create', 'update']],
            'categories' => ['groups' => ['list', 'show', 'create', 'update']],
            'profile_photo' => ['groups' => ['list', 'show']],
            'downloads' => [
                'groups'    => ['list', 'show'],
                'processor' => FileProcessor::class,
            ],
            'article_url' => [
                'groups'    => ['list', 'show'],
                'processor' => TypoLinkProcessor::class,
            ],
        ],
        'filters' => [
            'title'      => ExactFilter::class,
            'color_id'   => ExactFilter::class,
            'categories' => MmFilter::class,
        ],
        'order' => [
            'allowed' => ['title', 'uid'],
            'default' => ['uid' => 'asc'],
        ],
        'security' => [
            'list'   => AccessRole::PUBLIC,
            'show'   => AccessRole::PUBLIC,
            'create' => AccessRole::FE_USER,
            'update' => AccessRole::FE_USER,
            'delete' => AccessRole::BE_ADMIN,
        ],
    ];
