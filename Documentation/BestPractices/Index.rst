..  _best-practices:

==============
Best Practices
==============

These recommendations apply to projects that serve a JavaScript frontend from
TCA_API, possibly across several sites with different audiences, such as a
public and an internal one. Most of them come down to one question per
resource and column: which client actually requests and reads it?

..  contents::
    :local:
    :depth: 1

Start from the consumer, not from the table
===========================================

A resource tends to grow by copying TCA columns into ``columns`` "because they
might be useful". Each unused column costs payload, adds OpenAPI types and can
leak data.

To find unused columns:

#.  Collect every request the clients make (with a typed client such as
    ``openapi-fetch``, search for ``api.GET('/_api/...`` and the like).
#.  For each resource, list the fields the code reads from the response,
    including JSON-LD/structured-data components, which are easy to forget.
#.  List the fields clients send in ``create`` and ``update`` requests. A
    field that is only written never shows up in a response.
#.  Remove what is in neither list. If a field becomes necessary later,
    regenerating the spec and types makes the addition visible in review.

Keep ``groups`` on the columns that remain. A resource without any column
``groups`` runs in default mode and exposes every non-system TCA column (see
:ref:`columns`), so removing the last grouped column widens the output instead
of narrowing it.

Column ``groups`` narrow the output further: a field that only a detail view
needs belongs in ``show``, not in ``list`` (see :ref:`columns`). Clients can
also cut a response down per request with sparse fieldsets
(``?fields[]=title&fields[]=uid``, see :ref:`api-usage`).

Not every related table needs its own endpoint
==============================================

A resource that no client calls directly, and that is only referenced through
``resourceName`` on an embedded column, usually exists only to pick the
columns of an embed. ``embed.columns`` does that where the relation is used:

..  code-block:: php

    'contact' => [
        'groups' => ['list', 'show'],
        'embed' => ['columns' => ['name', 'telephone', 'email']],
    ],

The related table then needs no resource file, and there is no endpoint left
to secure. The embedded records carry no ``@id`` (a blank node), which is fine
as long as clients only read fields and never follow the IRI.

Rule of thumb: register a resource when a client calls it, embed with
``embed.columns`` when a client only sees it through a relation.

If several relations embed the same table and the column list should not be
repeated, or the embed needs processors or virtual properties, an embed-only
resource with ``'operations' => []`` is the alternative. It has no endpoint and
only defines how its records embed (see :ref:`embed-access`).

``embed.columns`` on an unregistered table embeds every related record, with
no page or record-type check. If the removed resource was scoped by
``recordTypes`` or storage pages, keep an embed-only resource with the same
scope instead, or enforce it with a query restriction.

The same goes for access roles: a resource that is not ``PUBLIC`` renders only
references in a parent. Replacing it with ``embed.columns`` serves those fields
to everyone who can read the parent, so keep the protected resource.

An unregistered table embeds only with ``embed.columns``; without it, the
relation renders a reference (the uid). After removing the last resource of a
table, search the generated types for that table: clients that read fields
from such an embed break without an error message.

Keep ``embed.columns`` narrow. For ``sys_category``, the reverse side of the MM
relation (``items``) can make the response grow with the whole data set.

Filters do not protect single records
=====================================

A private filter with a default looks like a scope:

..  code-block:: php

    'filters' => [
        'tx_extbase_type' => [ExactFilter::class, ['default' => 'contact_person', 'private' => true]],
    ],

It only narrows **collections**. ``show`` ignores it, so
``/_api/contacts/{uid}`` returns any record of the table. On a show-only
resource the filter does nothing at all.

To limit which records a resource serves, use one of these. They hold for
``show`` as well as for collections:

*   :ref:`record-types` for tables with a TCA ``ctrl.type`` field
    (``fe_users`` has ``tx_extbase_type`` once Extbase is installed):

    ..  code-block:: php

        'general' => [
            'table' => 'fe_users',
            'resourceName' => 'contacts',
            'operations' => ['show'],
            'recordTypes' => ['contact_person'],
        ],

    An embedded record is what its resource serves publicly for the same
    operation, and inside a collection that is its ``list`` representation.
    A show-only resource therefore embeds in ``show`` responses but turns
    into references in every list. Don't add a public ``list`` just to change
    that: it lets anyone enumerate every contact. Register a second,
    embed-only resource (``'operations' => []``) with the same
    ``recordTypes`` and set ``resourceName`` on the relation to it. If no
    client calls contacts directly, the embed-only resource is all you need.

*   ``readStoragePids`` / ``storagePid`` for records separated by page (see
    :ref:`site-storage-pages`).
*   A TYPO3 query restriction
    (``$GLOBALS['TYPO3_CONF_VARS']['DB']['additionalQueryRestrictions']``,
    implementing ``EnforceableQueryRestrictionInterface``) when the scope
    depends on context such as the current site (see
    :ref:`best-practices-variants`). With ``isEnforced()`` returning
    ``true``, it applies to every ``SELECT`` and ``COUNT`` built with TYPO3's
    ``QueryBuilder``, Extbase included, but not to ``UPDATE``, ``DELETE`` or
    raw SQL. It scopes reads only: code that writes has to check separately
    that the record belongs to the current site.
*   Or, often the best option, no endpoint at all (see above).

All of these also apply to embeds: a related record outside the related
resource's pages or record types renders as a reference.

Frontend user groups work differently on records and on resources:

*   A **record** restricted to group IDs in ``fe_group`` reaches only the
    members of those groups, embedded or not. "Hide at login" and "Show at any
    login" depend on the login state instead (see :ref:`security`).
*   A **resource** with a role such as ``[AccessRole::FE_GROUP, [1, 2]]`` never
    embeds. The relation renders a reference for every caller, group members
    included, so a public parent still reveals the uid (see
    :ref:`embed-access`).

Before adding a private filter, check what the domain extension already
enforces. Extensions often ship their own restrictions (e.g. "only published
records in the frontend"), and a filter that repeats them is dead config that
suggests protection it doesn't add.

Set ``tca_api.allowedResources`` on every site
==============================================

An empty ``tca_api.allowedResources`` means **all** resources (see
:ref:`site-settings`). In a multi-site installation it is easy to set it on
the main site and forget the second one, which then serves internal resources
with ``AccessRole::PUBLIC``.

Setting it does not break embeds: a resource the site does not serve is still
embedded with its columns, it just loses its item endpoint and is referenced
by uid. So the list only needs what clients call directly.

For resources shipped by an extension, ``general.enabledSetting`` is the
cleaner switch (see :ref:`enabled-setting`): it names a boolean site setting,
typically defined by the extension's site set, and the resource answers
``404`` on every site where that setting isn't ``true``. Like
``allowedResources``, it removes the endpoint, not the data: relations still
embed the disabled resource's records. To keep its fields out of a site's
responses, use a read role or a server-side record restriction.

One catch: ``tca-api:openapi <site>`` describes only what that site serves.
When one set of client types serves several sites, generate it from a site
that serves every resource clients use. Restricting that site shrinks the
types, and merging per-site specs is unreliable: schema names depend on which
resources a spec contains (two resources with the same ``resourceType`` get
disambiguated names only when both are present), and embeds differ per site
(IRI on one, uid on the other). So restrict a site where it hides something
that isn't public elsewhere, not just to tidy up.

Make relation resolution explicit when a table has several resources
====================================================================

When an embedded column has no ``resourceName`` and several resources share
the related table, TCA_API picks one: allowed before blocked, unscoped before
record-type-scoped, and then the first registered, which follows package load
order and **alphabetical file names**. Renaming ``Contacts.php`` can silently
change which fields an embed returns.

If a table has more than one resource, set ``resourceName`` on every relation
to it (see :ref:`relations`). ``embed.columns`` only narrows the fields of the
picked resource, it does not choose a different one. Groups over several
tables ignore ``resourceName`` and always pick automatically, so a table they
point to should have a single resource. In general, avoid several resources
per table where possible (see :ref:`best-practices-variants`).

..  _best-practices-variants:

Internal and public variants: one resource, the server decides per site
=======================================================================

A common setup is a public resource and an internal one on the same table
(e.g. events with and without internal fields). Then the client has to know
which endpoint to call, often from a flag passed into a component, and
visibility becomes a client decision. Instead, keep **one resource per table**
and let the server cut down the response on the public site:

*   **Rows** through a TYPO3 query restriction that reads the current site. It
    is enforced for list, show and embeds alike, and ``totalItems`` and
    pagination stay correct.
*   **Columns** through a listener on ``AfterOperationEvent`` (see
    :ref:`events`), which can rewrite the serialized data of list and show.
    Strip the fields recursively by ``@type``, so nested embeds are covered
    too. Embeds need a fixed ``resourceType`` for that.

An excerpt of such a listener; ``isPublicSite()`` and ``strip()`` are left for
you to implement:

..  code-block:: php

    #[AsEventListener]
    final readonly class HideInternalFieldsListener
    {
        private const INTERNAL_FIELDS = ['Appointment' => ['organizer', 'equipment_bookings']];

        public function __invoke(AfterOperationEvent $event): void
        {
            if (!$this->isPublicSite($event)) {
                return;
            }
            $event->setData($this->strip($event->getData()));
        }
    }

This works with the response cache: listeners don't run on cache hits, but
the cached response already contains their changes, and the cache key contains
the site identifier, so the public and the internal variant are cached
separately.

Rows cannot be filtered with TCA_API events: ``AfterOperationEvent`` runs after
counting and paging, so removing items there breaks ``totalItems`` and leaves
pages short. ``BeforeOperationEvent`` can only abort the whole request with a
``403``.

Stripping at runtime has its catches (see :ref:`best-practices-columns`).
Where they matter, fall back to two resources that share a base.

Fallback: share the base, configure the difference
--------------------------------------------------

Copying the file means every new filter or column has to be added twice. Since
config files are plain PHP, the internal variant can extend the public one. It
also inherits the public read access, so restrict ``list`` and ``show`` to
a staff group before adding internal fields. ``AccessRole::FE_USER`` is not
enough on a site where visitors can have accounts:

..  code-block:: php
    :caption: Configuration/TcaApi/InternalEvents.php

    use MaikSchneider\TcaApi\Enum\AccessRole;

    $config = require __DIR__ . '/PublicEvents.php';

    $config['general']['resourceName'] = 'internal-events';
    $staffOnly = [AccessRole::FE_GROUP, [1]]; // uid of the staff group
    $config['security']['list'] = $staffOnly;
    $config['security']['show'] = $staffOnly;
    $config['columns']['tx_myext_organizer'] = [
        'groups' => ['list', 'show'],
        'embed' => ['columns' => ['name', 'telephone']],
    ];

    return $config;

Set ``'resourceName' => 'public-events'`` on every public relation to this
table. ``InternalEvents.php`` is loaded before ``PublicEvents.php``, so a
relation without ``resourceName`` picks the internal resource: with the roles
above it renders only references, without them it embeds the internal fields
for everyone.

Assign each changed key as a whole rather than merging with
``array_replace_recursive``: it merges lists by index, so overriding
``['list', 'show', 'update']`` with ``['list', 'show']`` keeps ``update``.
Private filters that only belong to the public variant have to be removed
explicitly (``unset``). Alternatively, put the shared part in a file outside
``Configuration/TcaApi/`` (the loader reads every ``*.php`` at depth 0 of that
folder as a resource).

..  _best-practices-columns:

Check the access role of every column, not only of the resource
===============================================================

``AccessRole::PUBLIC`` on a resource applies to all its columns (see
:ref:`security`). Fields like internal notes, contact emails or mobile numbers
are easy to overlook when they sit next to harmless ones. When a site is meant
to be internal, protect the API itself (an access role, or
``allowedResources`` plus server-level protection) rather than relying on the
site URL not being known.

Stripping columns per site at runtime (see :ref:`best-practices-variants`)
leaves these gaps:

*   **Filters still see stripped relations.** A filter on ``organizer.name``
    keeps working on the public site, so a client can probe for values it
    never receives. Don't register filters on internal relations, or reject
    them on the public site.
*   **So does sorting.** The order of the results reveals how stripped values
    compare. Keep internal columns out of ``order.allowed`` and
    ``order.default``.
*   **The types promise more than the public site returns.** The spec
    describes the resource config, not what a listener removes. Clients must
    treat those fields as optional.
*   **New columns are public by default.** A column added to the resource is
    served on every site until it is also added to the listener's list of
    internal fields. Review that list whenever the resource gains a column.

Watch for N+1 on the client
===========================

When embedded records lack fields the client needs, clients tend to fetch
every embedded record again by uid (``/parents/{uid}``, then
``/children/{uid}`` for each child). Usually the fix belongs in the config:
increase ``embed.depth``, point the column at a resource with the needed
fields via ``resourceName``, or add the fields to ``embed.columns``. TCA_API
preloads embeds with one query per related table, so this is cheaper than N
extra HTTP requests.

Keep the generated types in the review loop
===========================================

With ``typo3 tca-api:openapi <site> --output ...`` and a type generator (e.g.
``openapi-typescript``), every config change shows up as a diff in the
generated types. That makes removing a column a safe change: the type checker
flags any remaining consumer.

Output that TCA_API can't infer, such as keys added by a listener or a custom
processor, can be described with a ``ModifyOpenApiDocumentEvent`` listener
(see :ref:`events-modify-openapi-document`), so it ends up in the types too.

Know what the response cache keys on
====================================

With ``cache.enabled``, ``list`` and ``show`` responses are cached per site,
language, frontend user groups, storage pages, resolved filters, paging, order
and sparse fieldset (see :ref:`caching`). Points to check:

*   **Custom query parameters** that a handler or listener reads are not part
    of the key. List them in ``cache.varyByParameters``, otherwise the first
    response is served for every value.
*   **Time windows:** an entry expires at the next ``starttime``/``endtime``
    of the records it selects, but not of related records (see
    :ref:`caching-scheduled-records`). For those, call
    ``CacheTagCollector::limitLifetime()`` in a listener (see
    :ref:`caching-limit-lifetime`).
*   **Deploys:** the cache is in the group ``pages``, so
    ``typo3 cache:flush`` empties it.
*   **Per-site opt-out:** ``cache.enabledSetting`` switches the cache off on
    sites that need changes to show up immediately (see
    :ref:`cache-enabled-setting`).

Checklist
=========

*   Every resource is called directly by some client, otherwise it is replaced
    by ``embed.columns`` or an embed-only resource.
*   Every column is read or written by some client, and detail-only fields are in
    ``show`` only.
*   No embed of an unregistered table without ``embed.columns`` (it renders
    uids).
*   Records embedded in lists come from a resource that offers ``list`` or is
    embed-only, and no public ``list`` exists only for embeds.
*   Record scoping uses ``recordTypes``, storage pids or query restrictions,
    not private filters.
*   No private filter repeats a restriction the domain extension already
    enforces.
*   ``tca_api.allowedResources`` is set on every site.
*   Relations to tables with several resources set ``resourceName``.
*   Internal variants of a public resource restrict ``list`` and ``show`` to a
    staff group.
*   No ``embed.columns`` replaces a resource that was protected by a role.
*   Per-site visibility is enforced on the server (restriction for rows,
    ``AfterOperationEvent`` for columns), not chosen by the client.
*   No filter, sort option or default order uses a column that is stripped on
    the public site.
*   Every new column on a stripped resource was checked against the strip
    list.
*   Custom query parameters are listed in ``cache.varyByParameters``.
*   Clients do not refetch embedded records one by one.
*   OpenAPI spec and types are regenerated and diffed on every config change.
