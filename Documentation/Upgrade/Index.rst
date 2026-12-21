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

*   ``type: group`` columns with ``allowed: '*'`` need ``MM`` next to
    ``MM_oppositeUsage``: declared ones fail at boot, default-mode resources
    leave them out and ignore values written to them. Drop the column, or add
    ``MM`` and move values stored in the field to the MM table.
*   Handle ``422 INVALID_VALUE`` for nonempty select values that match neither
    a TCA item nor an existing record in the ``foreign_table`` (if configured).
    ``0`` also stays valid for ``foreign_table`` selects. For items added by
    ``TCEFORM`` ``addItems``, set ``'tcaValidation' => false`` and redeclare the
    validators you need (see :ref:`validation-select-values`).
*   Keep ``pages`` in a custom ``cacheConfigurations['tca_api']['groups']``,
    or backend edits no longer flush cached responses (see :ref:`caching`).
*   Regenerate OpenAPI clients (``fields[]``, ``oneOf`` for groups over several
    tables, ``enum`` for single-value static selects) and recheck clients of
    ``docs.jsonld`` (relation ranges).
*   Check clients for rich text with resolved ``t3://`` links and normalized
    markup (:ref:`column-processors`), ``fallbackType: free`` returning only
    records in that language or in all languages, pages excepted
    (:ref:`languages`), group values read like core (table-prefixed and
    unprefixed entries), the backend order of MM and inline relations, MM
    relations and filters applying ``MM_table_where``, to-one relations and
    groups over several tables referencing hidden or deleted records where
    ``embed`` renders references (instead of ``null`` or leaving them out),
    and ``400`` for invalid sort directions (:ref:`sorting`).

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
*   Embeds follow the related resource's access; tables without a resource
    embed only with ``embed.columns`` (see :ref:`embed-access`).
*   Add ``update`` to the ``groups`` of explicit-mode columns that name
    ``create`` only but that clients change.
*   Check clients for records restricted to frontend user groups, write
    responses reduced to ``@id``, ``@type`` and ``uid`` for callers without
    read access (no ``@id`` without a ``show`` operation), records created
    through a relation taking only the columns a create on their own resource
    writes, and virtual properties shown only in their ``groups``.

..  _upgrade-2-3:

2.2 to 2.3
==========

See the `changelog <https://github.com/maikschneider/tca-api/blob/2.3.0/CHANGELOG.md>`__.

*   Make ``storagePid`` and every ``readStoragePids`` entry an integer or a
    ``{$site.setting}`` placeholder (``readStoragePids => '*'`` stays valid);
    anything else fails at boot (see :ref:`site-storage-pages`).
*   Regenerate OpenAPI clients: column types, nullability and schema names
    changed.
*   Check clients for uids instead of IRIs, and embeds without ``@id``, on
    relations to resources the site doesn't serve.
