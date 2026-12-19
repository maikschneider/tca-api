..  _known-problems:

==============
Known Problems
==============

Cached page links ignore scheduled pages
========================================

Page links in rich text columns, and in ``type: link`` columns on a language
other than the default one, depend on whether the linked page is visible: a
link to a page before its ``starttime`` or after its ``endtime`` is left out
(rich text keeps the link text, a link column is ``null``). The response cache
keeps the state of the moment the response was cached. Its lifetime is capped
only at the next ``starttime`` or ``endtime`` of the resource's own records
(see :ref:`caching-scheduled-records`), not of linked pages, so when a linked
page starts or ends, the cached response keeps the old link state until the
entry expires after ``cache.lifetime`` (86400 seconds by default). Editing the
page flushes the entry, reaching its ``starttime`` or ``endtime`` doesn't
(`#383 <https://github.com/maikschneider/tca-api/issues/383>`__).

Workarounds:

-  Lower ``cache.lifetime`` of the affected resources.
-  Cap the lifetime at the next ``starttime`` or ``endtime`` of the linked
   pages with ``CacheTagCollector::limitLifetime()`` in a listener (see
   :ref:`caching-limit-lifetime`).
-  Flush the entries when the page starts or ends: clear the cache of the
   linked page in the backend, which flushes the tag ``pageId_<uid>`` the
   responses carry, or run ``vendor/bin/typo3 cache:flushtags pageId_<uid>``
   (TYPO3 14) or ``vendor/bin/typo3 cache:flush --group=pages`` (also flushes
   the page cache) from a cron job. The scheduler's "Execute console commands"
   task can't run these commands.

Both lifetime workarounds apply to new entries only, so flush the ``tca_api``
cache once after applying them. The backend page cache clear and
``cache:flush --group=pages`` reach the responses only while the ``tca_api``
cache is in the group ``pages`` (the default, see :ref:`caching`); with custom
groups, flush those instead.

Fixed URL structure
===================

A resource is served at ``<prefix>/<resource>`` and
``<prefix>/<resource>/<uid>`` (prefix ``/_api`` by default), and the HTTP
method decides the operation (see :ref:`api-usage`). Other URL
patterns can't be configured; the record of the logged-in frontend user is
available through a :ref:`userinfo endpoint <userinfo>`.

Related records can't be filtered
=================================

An embedded relation contains every related record its resource serves.
Filters, including relation paths, select the records of the requested
resource, not which of their related records are rendered.

Record links in rich text stay unresolved
=========================================

The ``RichTextProcessor`` builds page, file and folder links, but leaves record
links (``t3://record?…``) as stored: their configuration lives in the frontend
TypoScript (``config.recordLinks``), which the API doesn't load. For the same
reason, a link whose building needs that TypoScript, e.g. in a
``RecordCreationEvent`` listener, fails and is replaced by its content (see
:ref:`column-processors`). Clients have to resolve record links themselves, or
the column needs a ``processor`` of its own.

Lists and objects from callbacks are typed as string
====================================================

The ``type`` of a virtual property accepts scalar types only, so a virtual
property ``callback`` that returns a list or an object is described as
``string`` in the OpenAPI document, and clients generated from it get the wrong
type (`#309 <https://github.com/maikschneider/tca-api/issues/309>`__). Correct
the schema in a
:ref:`ModifyOpenApiDocumentEvent <events-modify-openapi-document>` listener.

Reporting issues
================

Please report bugs and feature requests on the
`GitHub issue tracker <https://github.com/maikschneider/tca-api/issues>`__.
