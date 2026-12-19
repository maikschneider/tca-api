..  _upgrade:

=======
Upgrade
=======

What to check when you update. Work through every step from your current
version up; the changelog has the details of each release.

After each step, flush the ``tca_api`` cache: ``vendor/bin/typo3 cache:flush``
from 2.5 on, :guilabel:`Admin Tools → Maintenance → Flush TYPO3 and PHP Cache`
up to 2.4.

..  _upgrade-2-5:

2.4 to 2.5
==========

See the `changelog <https://github.com/maikschneider/tca-api/blob/main/CHANGELOG.md>`__.

*   Declared ``type: group`` columns with ``allowed: '*'`` need ``MM`` next to
    ``MM_oppositeUsage``; add it or remove the column, the resource fails at
    boot otherwise.
*   Handle ``422 INVALID_VALUE`` for select values outside the TCA items. For
    items added by ``TCEFORM`` ``addItems``, set ``'tcaValidation' => false``
    and redeclare the validators you need (see :ref:`validation-select-values`).
*   Keep ``pages`` in a custom ``cacheConfigurations['tca_api']['groups']``,
    or backend edits no longer flush cached responses (see :ref:`caching`).
*   Regenerate OpenAPI clients (``fields[]``, ``oneOf`` for groups over several
    tables).
*   Check clients for resolved ``t3://`` links in rich text
    (:ref:`column-processors`), ``fallbackType: free`` returning only records
    in that language or in all languages, pages excepted (:ref:`languages`),
    the backend order of MM and inline relations, and ``400`` for invalid sort
    directions (:ref:`sorting`).

..  _upgrade-2-4:

2.3 to 2.4
==========

See the `changelog <https://github.com/maikschneider/tca-api/blob/2.4.0/CHANGELOG.md>`__.

*   Check clients for live reads without workspace records (:ref:`preview`),
    page links in the request language and translations with their own file
    references.

..  _upgrade-2-3-2:

2.3.0 to 2.3.2
==============

Security release; skip 2.3.1, 2.3.2 fixes its regressions. See the
`changelog <https://github.com/maikschneider/tca-api/blob/2.3.2/CHANGELOG.md>`__.

*   Use ``[AccessRole, …]`` tuples only for ``FE_GROUP`` and ``API_KEY``;
    others fail at boot (see :ref:`security`).
*   Add a resource or ``embed.columns`` where you rely on embedding: embeds
    follow the related resource's access (see :ref:`embed-access`).
*   Add ``update`` to the ``groups`` of explicit-mode columns that name
    ``create`` only but that clients change.
*   Check clients for records restricted to frontend user groups and write
    responses reduced to ``@id``, ``@type`` and ``uid`` for callers without
    read access (no ``@id`` without a ``show`` operation).

..  _upgrade-2-3:

2.2 to 2.3
==========

See the `changelog <https://github.com/maikschneider/tca-api/blob/2.3.0/CHANGELOG.md>`__.

*   Make ``storagePid`` and every ``readStoragePids`` entry an integer or a
    ``{$site.setting}`` placeholder (``'*'`` stays valid); anything else fails
    at boot (see :ref:`site-storage-pages`).
*   Regenerate OpenAPI clients: column types, nullability and schema names
    changed.
