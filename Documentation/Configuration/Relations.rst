..  _relations:

=========
Relations
=========

Relations are resolved automatically from the TCA schema. By default, related
records are serialized as **plain IRI strings**:

..  code-block:: json

    {
        "color_id": "/_api/colors/1",
        "categories": [
            "/_api/categories/5",
            "/_api/categories/8"
        ]
    }

This format is compatible with API Platform Admin and other Hydra clients that
resolve IRIs on demand. To inline the full related record instead, see
`Embedding related records`_ below.

An IRI is only rendered when it dereferences, i.e. when the related table has a
registered resource with the ``show`` operation. A relation to any other table
renders the related record's ``uid`` instead (``"color_id": 1``). In a group
column that may reference several tables, where a bare uid would not say which
table it belongs to, such an item renders as ``{"@type": "…", "uid": 1}``.

Embedding related records
=========================

Add ``'embed' => true`` to a column to inline the full related record instead of
a stub:

..  code-block:: php

    'columns' => [
        'color_id'   => ['groups' => ['list', 'show'], 'embed' => true],
        'categories' => ['groups' => ['list', 'show'], 'embed' => true],
    ],

In default mode, ``embed`` alone is enough — it does **not** trigger explicit
mode:

..  code-block:: php

    'columns' => [
        'color_id' => ['embed' => true],
    ],

Response with embedded data:

..  code-block:: json

    {
        "color": {
            "@id": "/_api/colors/1",
            "@type": "Color",
            "uid": 1,
            "name": "Red",
            "hex": "#ff0000"
        },
        "categories": [
            {
                "@id": "/_api/sys-categories/5",
                "@type": "SysCategory",
                "uid": 5,
                "title": "News"
            }
        ]
    }

..  _embed-access:

Access to embedded records
--------------------------

An embedded record is exactly what the related resource itself serves to
anyone for the same operation. Otherwise the relation renders the record's IRI
or uid, as without ``embed``.

*   **Operation.** Inside a ``list`` response the related record is read as
    ``list``, everywhere else (``show``, and the record returned by ``create``
    and ``update``) as ``show``. The related resource's ``groups`` for that
    operation decide its columns, as on its own endpoint. ``list`` and ``show``
    stay independent: a restrictive ``show`` does not affect embeds in
    collections.
*   **Access.** The related resource must offer that operation in
    ``general.operations``, with the role ``PUBLIC``. A resource without that
    operation (e.g. a write-only one) or with any other role renders a
    reference, for every caller alike, so
    the response does not depend on who asks and stays cacheable. Scopes of
    an API key do not apply to these public records.
*   **Embed-only resources.** A resource with ``'operations' => []`` has no
    endpoint of its own and only describes how its records embed: its
    ``columns``, processors and virtual properties. It counts as offering
    ``list`` and ``show`` for embeds, so its records embed while its
    ``security`` role for the operation is ``PUBLIC`` (the default). Set
    ``'security' => ['list' => AccessRole::DISABLED, 'show' => AccessRole::DISABLED]``
    to render references instead.
*   **Scope.** Only records on the related resource's pages (``storagePid``,
    ``readStoragePids``) and of its ``recordTypes`` are embedded.
*   **Tables without a resource** embed only with ``embed.columns``, which
    names the columns to expose. Without it they render their uid.
*   A ``userinfo`` resource is never embedded.

The OpenAPI and Hydra documentation describe the same: an embed column whose
related records may render as references allows both forms.

Controlling recursion depth
===========================

Control recursion depth with ``'embed' => ['depth' => 2]``. The default depth
is 1.

..  code-block:: php

    'columns' => [
        'color_id' => ['embed' => ['depth' => 2]],
    ],

..  note::

    A related table without a registered resource embeds only the columns
    listed in ``embed.columns``, and its records carry no ``@id``, since there
    is no endpoint for one to point at. Without ``embed.columns`` it renders
    the uid, see :ref:`embed-access`.

Limiting the columns of an embedded record
==========================================

``'embed' => ['columns' => [...]]`` inlines only the listed columns of the
related record, next to ``@type``, ``@id`` and ``uid``. It works like the
``fields[]`` sparse fieldset, applied to the embedded record, and composes with
``depth``:

..  code-block:: php

    'columns' => [
        'categories' => ['embed' => ['columns' => ['title']]],
        'color_id'   => ['embed' => ['depth' => 2, 'columns' => ['name', 'parent']]],
    ],

The relation is shaped where it is used, so the related table needs no resource
file of its own. The list can only narrow what the related resource exposes: a
column hidden by its ``groups`` stays hidden. The OpenAPI schema describes the
embedded object with the listed columns only.

..  warning::

    An embedded record of a resource in default mode exposes every TCA column,
    including the reverse side of a polymorphic MM relation such as
    ``sys_category.items``. That column lists every record of every table that
    points at the category, so embedding categories without ``embed.columns``
    returns a response that grows with the whole data set, not with the page.
    Name the columns you need, or configure the related resource to leave it
    out.

Multi-table group fields
========================

TCA ``type=group`` fields with multiple allowed tables store relations in the
prefixed ``tablename_uid`` format (e.g. ``pages_1,sys_file_3``). As in core's
``RelationHandler``, an unprefixed uid belongs to the first allowed table (a
negative one to the second), and entries of tables outside ``allowed`` are
skipped. These fields support embedding just like single-table relations:

..  code-block:: php

    // TCA definition
    'related_items' => [
        'label' => 'Related Items',
        'config' => [
            'type' => 'group',
            'allowed' => 'tx_myext_domain_model_article,tx_myext_domain_model_color',
        ],
    ],

    // API resource configuration
    'columns' => [
        'related_items' => ['groups' => ['list', 'show'], 'embed' => true],
    ],

The embedded response contains full objects from different tables, each with its
own ``@type`` and fields:

..  code-block:: json

    {
        "related_items": [
            {
                "@id": "/_api/articles/201",
                "@type": "Article",
                "uid": 201,
                "title": "Related Article"
            },
            {
                "@id": "/_api/colors/1",
                "@type": "Color",
                "uid": 1,
                "name": "Red"
            }
        ]
    }

Each referenced table is resolved to its registered API resource. A table
without one embeds only the columns listed in ``embed.columns`` (its uid
otherwise, see :ref:`embed-access`). Its ``@type`` is derived from the
table name (``tx_news_domain_model_tag`` → ``TxNewsDomainModelTag``).

The column options ``resourceName`` and ``resourceType`` name the related
resource of a relation to one table. A group over several tables ignores them:
to give a table's records their own name and type, register a resource for
that table (``'operations' => []`` keeps it without endpoints).

An embedded record that has no item endpoint — from an unregistered table, or
from a resource without the ``show`` operation — carries no ``@id``. It is a
JSON-LD blank node: an ``@id`` would point at a URL that answers ``404``.

The OpenAPI schema describes each item as a ``oneOf`` over the allowed tables
(for the reverse side of a polymorphic MM relation, the tables in
``MM_oppositeUsage``): the IRI of each table's resource with its
``x-resource``, a ``{"@type", "uid"}`` node for a table without item endpoint,
and the embedded records, told apart by a discriminator on ``@type``. Tables
whose resources share a ``resourceType`` combine with ``anyOf``. Hydra
lists the tables' classes in ``range``.

Bulk preloading is fully supported: collection requests issue one ``SELECT``
per referenced table regardless of how many parent rows exist, avoiding N+1
queries.

A single-table group with ``prepend_tname`` stores the same prefixed format
(``pages_23``). As in core, such a value is read like the plain uid, and an
entry naming another table is skipped.

Writing nested objects
======================

When a create or update request contains a related record as an **object**
(rather than a UID), TCA_API creates the child record in-line. The child
table must have a registered resource in the API registry; a nested object for
an unregistered table is rejected with ``422`` and an ``UNRESOLVABLE_RELATION``
violation naming the column and the table.

Passing an existing UID or IRI never needs a registered child resource, so
linking is unaffected.

Nested writes without a child resource
--------------------------------------

A child table that should not be reachable as a resource of its own does not
need one. Declare ``nestedWrite`` on the parent column instead — it states the
role required to create through that relation, and the child's shape is derived
from TCA:

..  code-block:: php

    use MaikSchneider\TcaApi\Enum\AccessRole;

    'columns' => [
        'note_id' => [
            'groups'      => ['list', 'show', 'create'],
            'nestedWrite' => AccessRole::FE_USER,
        ],
    ],

``nestedWrite`` accepts the same shapes as a ``security`` entry: an
``AccessRole``, an ``[AccessRole, groupIds]`` tuple, or a
``[class-string, method-string]`` callable.

When the child table *is* registered, ``nestedWrite`` still wins for the access
check — who may write through a relation is a narrower question than what the
child resource permits on its own endpoint — while columns, validation and
ownership continue to come from the registered resource.

..  code-block:: json

    {
        "title": "My Article",
        "color_id": { "name": "Red" }
    }

By default the child resource is looked up by the **foreign table** name from
TCA. When multiple resources are registered for the same DB table, use the
``resourceName`` column option to pin the lookup to a specific resource:

..  code-block:: php

    'columns' => [
        'color_id' => [
            'groups'       => ['list', 'show', 'create', 'update'],
            'resourceName' => 'colors',   // look up "colors" resource, not by table
        ],
    ],

This also controls which resource's ``security.create`` role is enforced on the
nested write and which resource's column config is used for validation.

..  note::

    If ``resourceName`` is set but no matching resource is registered, TCA_API
    throws an ``\InvalidArgumentException`` at load time (validated in
    :php:`ApiDefinitionLoader`).

Supported relation types
========================

.. list-table::
   :header-rows: 1
   :widths: 25 40 15

   * - TCA type
     - Default output
     - Embedding
   * - ``select`` / ``group``
     - UID list (``1,2,3``) — single table → IRI strings
     - Yes
   * - ``select`` / ``group``
     - Prefixed list (``table_uid``) — multi-table → IRI strings
     - Yes
   * - ``inline`` / ``select``
     - ``foreign_field`` back-reference → IRI strings
     - Yes
   * - Any + ``MM``
     - Intermediate MM table → IRI strings
     - Yes
   * - ``type=group`` + ``MM``
     - Column holds count, relations in MM → IRI strings
     - Yes

MM relations read the MM table as core's ``RelationHandler`` does:
``MM_match_fields`` and ``MM_table_where`` select the rows one by one, with
``###THIS_UID###`` standing for the record the relation is read for, so a
record linked more than once (``multiple``) appears once per passing row. This
applies to embedded records and IRIs, relation-path filters, ``MmFilter`` and
preview reads, on the owning and the opposite side. A filter matches a record
linked by at least one passing row; an ``MmFilter`` with an explicit
``mm_table`` applies only the ``mm_table_where`` it is given.

``###THIS_UID###`` becomes the MM table's parent column so that one query reads
the relations of many records. It must therefore stand on its own (quoted or
not): inside a larger string literal, or in a subquery that reads the same MM
table without an alias, it does not resolve to the record's uid.
