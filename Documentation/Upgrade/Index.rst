..  _upgrade:

=======
Upgrade
=======

What to change and check when you update from 2.2 or later. Each section lists
the changes of one release; when you skip releases, work through every section
from your current version up. The changelog of each release has the full list.

..  _upgrade-flush-cache:

Flush the TCA API cache
=======================

Several releases change the response of existing records. Cached responses
keep the old output until they expire, so flush the ``tca_api`` cache once
after the update:

*   Since 2.5 the cache is in the cache group ``pages``, so
    ``vendor/bin/typo3 cache:flush`` and :guilabel:`Flush frontend caches` in
    the backend empty it (see :ref:`caching`). If you set
    ``cacheConfigurations['tca_api']['groups']`` without ``pages``,
    :guilabel:`Flush frontend caches` skips it; use ``cache:flush``.
*   In 2.4 and older the cache is in no group and ``cache:flush`` skips it.
    Use :guilabel:`Admin Tools → Maintenance → Flush TYPO3 and PHP Cache`,
    which flushes every configured cache.

..  _upgrade-2-5:

Upgrade to 2.5
==============

2.5 makes relations, languages and write validation behave like the TYPO3
backend and frontend. Most changes alter responses, so check your clients.
See the `changelog <https://github.com/maikschneider/tca-api/blob/main/CHANGELOG.md>`__.

Required actions
----------------

*   **Wildcard group columns need** ``MM``. A resource declaring a
    ``type: group`` column with ``allowed: '*'`` fails at boot unless the TCA
    column has both ``MM`` and ``MM_oppositeUsage`` (before, ``MM_oppositeUsage``
    was enough). Add ``MM`` to the column or remove the column from the
    resource.
*   **Select values are validated on write.** ``create``, ``update`` and
    records created through a relation answer ``422`` with code
    ``INVALID_VALUE`` when a ``type: select`` value is not one of the column's
    items or, on a ``foreign_table`` select, not an existing record. Items added
    by ``TCEFORM`` page TSconfig (``addItems``) are not known to the API: set
    ``'tcaValidation' => false`` on such a column to accept them. This drops
    every validator derived from TCA for the column, including ``required``:
    declare the ones you still need in the column config. Clients must handle
    the ``422`` (see :ref:`validation-select-values`).
*   **An invalid sort direction answers** ``400``. A direction other than
    ``asc`` or ``desc``, or an array as direction, was sorted ascending or
    failed with ``500``. Clients sending such values now get ``400 Bad Request``
    (see :ref:`sorting`).
*   **Regenerate OpenAPI clients.** The sparse fieldset is declared as
    ``fields[]`` now, as the API reads it; clients generated from the old spec
    sent ``fields`` and got every column back. Groups over several tables are
    described as a ``oneOf`` over their target tables (see :ref:`api-usage`).
*   ``CacheInvalidationHook`` **is removed.** DataHandler flushes the
    ``tca_api`` cache through its cache group ``pages``. If you set
    ``cacheConfigurations['tca_api']['groups']`` without ``pages``, backend
    edits no longer reach cached responses: add ``pages`` or flush the cache
    yourself (see :ref:`caching`).

Behaviour changes to check
--------------------------

*   **Rich text columns return resolved links by default.** A
    ``type: text`` column with ``enableRichtext`` and no ``processor`` gets the
    ``RichTextProcessor``: every ``t3://`` link becomes an absolute URL in the
    request language, a link that doesn't resolve is replaced by its content,
    and record links stay as stored. A value containing ``t3://`` is
    re-serialized by the HTML5 parser, which also normalizes the markup around
    the links. Clients that resolved ``t3://`` themselves or compare the stored
    HTML need to adapt. To keep the stored HTML, configure your own
    ``processor`` on the column, e.g. one that returns the value unchanged: any
    ``processor`` replaces the default (see :ref:`column-processors`).
*   ``fallbackType: free`` **returns only records in that language.**
    ``list``, counts and embedded relations no longer contain default-language
    records without a translation, and ``show`` answers them with ``404``.
    Records that exist in that language only are returned now. Pages keep the
    ``fallback`` behaviour (see :ref:`languages`).
*   **Relations follow the backend order.** MM relations read from the
    opposite side (``MM_opposite_field``, e.g. ``type: category`` columns) are
    ordered by ``sorting_foreign``, inline children by ``foreign_sortby`` (else
    ``foreign_default_sortby``, ``sortby``, ``default_sortby``) instead of
    database order, and wildcard reverse-MM columns such as
    ``sys_category.items`` by ``sorting``.
*   **Relations read their values like core.** MM relations apply
    ``MM_table_where``, group values with table prefixes (``pages_23``) resolve
    in single-table groups, unprefixed uids in groups over several tables
    belong to the first allowed table, and a to-one relation or multi-table
    group with ``embed`` references a hidden or deleted record instead of
    rendering ``null`` or dropping it.

Then :ref:`flush the TCA API cache <upgrade-flush-cache>`.

..  _upgrade-2-4:

Upgrade to 2.4
==============

2.4 adds preview reads and per-site switches. No configuration change is
required; live responses change where workspaces, translations or links are
involved. See the `changelog <https://github.com/maikschneider/tca-api/blob/2.4.0/CHANGELOG.md>`__.

Behaviour changes to check
--------------------------

*   **Live reads return live records only.** Unpublished workspace records,
    versions and placeholders are no longer returned, also not to a backend
    user in a workspace. Use :ref:`preview reads <preview>` to read them.
*   **Page links follow the request language.** ``TypoLinkProcessor`` (the
    default of ``type: link`` columns) and ``RouteEnhancerProcessor`` build
    page links in the request language and its fallbacks, like the frontend: a
    page the frontend doesn't serve in that language is not linked (``null``).
    ``L`` in a link sets the language instead of being appended as ``?L=``.
    Custom column processors receive the request as ``$context['request']``.
*   **Translated records return their own file references**, not those of the
    default-language record; a translation without references returns no
    files.
*   **Error responses are not cached.** A ``404`` or ``400`` of ``list`` or
    ``show`` was cached and replayed as ``200``.

Then :ref:`flush the TCA API cache <upgrade-flush-cache>`.

..  _upgrade-2-3-1:

Upgrade to 2.3.1 (security release)
===================================

2.3.1 closes access gaps in embeds, writes and frontend user groups. Update
straight to 2.3.2 or later: it fixes two regressions of 2.3.1 (embed-only
resources and writes to records with frontend user groups). See the
`changelog <https://github.com/maikschneider/tca-api/blob/2.3.2/CHANGELOG.md>`__.

Required actions
----------------

*   **Role tuples only for** ``FE_GROUP`` **and** ``API_KEY``. Any other
    ``[AccessRole, …]`` tuple in ``security`` or ``nestedWrite``, e.g.
    ``[AccessRole::OWNER, []]``, fails at boot (see :ref:`security`).
*   **Embedded records follow the related resource.** An embed is what the
    related resource serves to anyone for the operation: it must offer
    ``list``/``show`` and be ``PUBLIC`` for it, and the record must lie within
    its storage pages and record types. Since 2.3.2 an embed-only resource
    (``'operations' => []``) counts as offering both. A table without a
    resource embeds only with ``embed.columns``. Otherwise the relation renders
    a reference. Add a resource or ``embed.columns`` where you relied on
    embedding (see :ref:`embed-access`).
*   **Column** ``groups`` **apply per write operation.** In explicit mode a
    column with ``groups`` naming ``create`` only is no longer written by
    ``update``; add ``update`` where clients change it.

Behaviour changes to check
--------------------------

*   **Records restricted to frontend user groups reach only their members**,
    embedded and related records included.
*   **Write responses respect read access.** ``create`` and ``update`` return
    the ``show`` representation only to callers allowed to read it; anyone
    else gets ``@id``, ``@type`` and ``uid``. Without a ``show`` operation the
    response is ``@type`` and ``uid``.
*   **Records created through a relation** accept only the columns their own
    resource writes; other columns are ignored.
*   **Virtual properties with** ``groups`` appear only in those operations,
    also in default mode.

Then :ref:`flush the TCA API cache <upgrade-flush-cache>`: cached responses may
still contain embedded records.

..  _upgrade-2-3:

Upgrade to 2.3
==============

2.3 adds API keys, record types and site-aware storage pages, and reworks the
OpenAPI document. See the `changelog <https://github.com/maikschneider/tca-api/blob/2.3.0/CHANGELOG.md>`__.

Required actions
----------------

*   **Storage pages are checked at boot.** A ``storagePid`` or a
    ``readStoragePids`` entry that is neither an integer nor a
    ``{$site.setting}`` placeholder fails at boot; it was dropped silently (see
    :ref:`site-storage-pages`).
*   **Regenerate OpenAPI clients.** Columns without a declared ``type`` are
    typed as they are sent (``check`` as ``0``/``1``, integer selects as
    integers), nullability follows the database column, range filters are
    ``deepObject`` parameters, embedded records are objects, paging links can
    be ``null``, and further resources sharing a ``resourceType`` get their
    ``resourceName`` appended to their schema names.

Behaviour changes to check
--------------------------

*   ``404`` **of** ``show`` **and** ``userinfo`` carries a ``hydra:Error`` body
    instead of an empty one.
*   **Relations to resources the site doesn't serve** (outside
    ``tca_api.allowedResources``) render the uid instead of an IRI the site
    answers with ``404``.
*   **Group columns holding one record**, such as ``pages.shortcut``, render the
    linked record instead of ``null``.
*   **Empty** ``json`` **and** ``imageManipulation`` **columns** are ``null``
    instead of ``""``, and an image without crop variants sends
    ``"cropVariants": {}`` instead of ``[]``.
