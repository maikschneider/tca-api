..  _preview:

=======
Preview
=======

A preview shows a resource as an editor sees it in the frontend preview of
the backend: hidden and scheduled records, plus the records of the editor's
workspace (new, changed, moved and deleted versions). It uses core's
``visibility`` and ``workspace`` context aspects, so records, relations, file
references and links follow the same rules as the frontend.

A request previews only when **both** apply:

*   The resource opts in with ``general.preview``.
*   The request sends the header ``X-TCA-API-Preview: 1`` (or ``true``).

..  code-block:: php
    :caption: EXT:my_ext/Configuration/TcaApi/Articles.php

    'general' => [
        'table'        => 'tx_myext_domain_model_article',
        'resourceName' => 'articles',
        'resourceType' => 'Article',
        'storagePid'   => 12,
        'preview'      => true,
    ],

..  code-block:: bash

    curl -H 'X-TCA-API-Preview: 1' -H 'Cookie: be_typo_user=…' https://example.org/_api/articles

Without the header, or on a resource without ``general.preview``, the response
is the live one, also for a backend user working in a workspace. CORS
preflights allow the header.

Who may preview
===============

The caller must be a backend user who may read the records in the backend:

*   ``tables_select`` on the resource's table and the show permission on every
    storage page (``storagePid``/``readStoragePids``) within the user's mounts.
    A resource without storage pages reads the whole table, so only admins may
    preview it. Admins may always preview.
*   The workspace is the user's current workspace. Core falls back to one the
    user may access, as at login.

A backend session (``be_typo_user`` cookie) qualifies as is. An API key bound
to a backend user also needs the scope ``{resourceName}:preview`` (or
``*:preview``); it previews the workspace stored for that user. ``articles:*``
and keys without scopes don't preview, see :ref:`scopes`.

Anyone else who sends the header gets ``403``. The header is ignored on
resources without ``general.preview`` and on other operations.

What a preview returns
======================

*   ``list`` and ``show`` include hidden records and records outside their
    ``starttime``/``endtime`` window. Records restricted to frontend user
    groups stay restricted, as in core's preview; in a workspace the groups
    of the version decide, as in ``PageRepository``.
*   Records, translations, inline children, MM relations and file references
    are overlaid with their workspace versions. New records appear, deleted
    ones don't, and moved records appear at their new storage page; a version
    that changes the record type counts with its new type. Counts
    and pagination follow the overlaid result.
*   Each record of the response (not embedded ones) carries ``previewState``,
    documented in OpenAPI as the optional ``PreviewState`` schema:

..  code-block:: json

    "previewState": {
        "hidden": false,
        "starttime": "2027-01-01T00:00:00+00:00",
        "endtime": null,
        "versionState": "changed"
    }

``versionState`` is ``live``, ``new``, ``changed`` or ``moved``. Live responses
never carry the property, so typed clients only gain an optional property on
the ``Read`` schemas of resources with ``general.preview``.

Caching
=======

A preview neither reads from nor writes to the response cache, whatever its
status (``200``, ``404``, ``403``), and sends no ``X-TCA-API-Cache`` header.
Its responses carry ``Cache-Control: private, no-store`` (TYPO3 13.4 sends its
own ``no-cache, no-store`` for backend sessions). Live requests use
the cache as before.

Limitations
===========

*   Filters and ``order`` compare the stored values of the live records, as
    core's frontend queries do; a column changed only in the workspace doesn't
    match a filter on its new value. New records are filtered by their own
    values.
*   A collection preview in a workspace loads all matching records and pages
    them after the overlay, with one query per record for its version.
*   Polymorphic reverse relations (``MM_oppositeUsage``) show their live
    state.
