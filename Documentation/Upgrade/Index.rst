..  _upgrade:

=========
Upgrading
=========

Steps and behaviour changes to check when updating TCA_API. The
`changelog <https://github.com/maikschneider/tca-api/blob/main/CHANGELOG.md>`__
lists every change.

..  _upgrade-2-3-1:

Upgrading to 2.3.1
==================

2.3.1 is a security release. It closes access holes that legitimate setups
relied on as well, so responses change. After updating:

Flush all caches
----------------

Run ``vendor/bin/typo3 cache:flush``, not only the ``tca_api`` cache. Resource
definitions are cached in the core cache, and a definition cached by an earlier
version can outlive the update and fail on the properties 2.3.1 and 2.3.2
added. Response cache entries need no flush: every response cache key changes.

Wrong role tuples stop TYPO3 from booting
-----------------------------------------

``[AccessRole::FE_GROUP, [ids]]`` and ``[AccessRole::API_KEY, [scopes]]`` are
the only role tuples in ``security`` and ``nestedWrite``. Any other one, such
as ``[AccessRole::OWNER, []]`` or ``[AccessRole::FE_USER, [1]]``, throws while
the definitions are built during boot, which takes down frontend, backend and
CLI, not only the API. Replace it with the plain role or an ``FE_GROUP`` tuple
before deploying. Callables are not affected. See :ref:`security`.

Embedded records can turn into references
-----------------------------------------

A related record is embedded only if its resource offers the operation
(``list`` inside collections, ``show`` everywhere else, write responses
included) with the role ``PUBLIC``, for every caller, and the record lies
within its ``storagePid``/``readStoragePids`` and ``recordTypes``. A
``userinfo`` resource is never embedded. Otherwise the relation renders the
record's IRI, or its uid if the resource has no item endpoint. A table without
a resource embeds only with ``embed.columns`` and renders the uid otherwise.

Resources without ``general.operations`` offer ``list`` and ``show``. From
2.3.2 on, an embed-only resource (``'operations' => []``) counts as offering
both again. See :ref:`embed-access`.

Regenerate OpenAPI client types
-------------------------------

An embed property is now typed as the embedded object *or* the reference (IRI
or uid) wherever the record may not embed: the related resource is scoped by
``storagePid``, ``readStoragePids`` or ``recordTypes``, or ``PUBLIC`` for only
one of ``list`` and ``show``. Where it never embeds, the property is the
reference alone. A generated ``category`` object type becomes a union, so
``article.category.title`` stops compiling until the client narrows it
(``typeof article.category === 'object'``).

Write responses are smaller
---------------------------

``create`` and ``update`` return the ``show`` representation instead of
``list`` and ``show`` combined, and records embedded in it carry the ``show``
columns of their resource. Callers the ``show`` role or scopes don't let read
the record get only ``@id``, ``@type`` and ``uid``, and a resource without
``show`` returns only ``@type`` and ``uid``. ``AfterOperationEvent`` listeners
of ``create`` and ``update`` receive this reduced data, and a callable ``show``
role is now called for write responses too. Clients that need more fields read
the record with a ``GET``.

Explicit mode: column groups apply per write operation
------------------------------------------------------

A column is written only by the operations its ``groups`` list; other columns
in the body are ignored without an error. Add ``update`` to the ``groups`` of
columns clients send with ``PATCH``/``PUT``, upload and file columns included.
A record created through a relation keeps only the columns its resource writes
on ``create``, without inline and file columns, and a single uid on an inline
(``foreign_field``) column is ignored.

The OpenAPI document still describes ``create`` and ``update`` with one shared
``Write`` schema, which lists a create-only column for both.

Frontend groups restrict reads
------------------------------

Records with "Access" settings (``fe_group``) are listed, shown, embedded and
counted only for members of those groups with a frontend session.
Backend-only callers (``BE_USER``, ``BE_ADMIN``) and API keys, also keys bound
to a frontend user, read only records without a group restriction and records
set to "Hide at login"; there is no option to change this. Expect lower
``hydra:totalItems``, ``404`` on ``show`` and missing embedded or related
records.

In 2.3.1 ``update`` and ``delete`` of such a record also answered ``404`` to
every caller without a frontend session in one of its groups: backend users,
API keys and frontend users of other groups. From 2.3.2 on, the operation's
``security`` role decides again. The response of ``create`` and ``update``
shows such a record only to those members; anyone else gets ``@id``, ``@type``
and ``uid``.

``FE_GROUP`` roles count the groups the frontend resolves for the user:
subgroups of a listed group now grant access, disabled and deleted groups no
longer do. See :ref:`security`.

Virtual properties
------------------

A virtual property with ``groups`` appears only in those operations, in default
mode too. Add ``list`` to a property meant for both. See
:ref:`virtual-properties`.

Custom handlers
---------------

``CreateHandler`` and ``UpdateHandler`` take a ``WrittenRecordSerializer``
instead of a ``ResourceSerializer``, and ``filterWritableColumns()``
(``ColumnFilterTrait``) and ``storeUploadedFiles()`` (``FileUploadTrait``) take
the write operation as an additional argument. See :ref:`custom-handlers`.
