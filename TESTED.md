# Tested

<!-- Written by `./run live`. Do not edit by hand. -->

The package was unpacked in an empty project and run against a real Koha. The test made its own patrons, keys, record and items, and
removed them.

| | |
|---|---|
| koha-api-client (PHP) | 1.0.2 |
| Koha | **26.11.00** (koha-testing-docker) |
| PHP | 8.5.14 |
| Run at | 2026-12-29T14:21:18Z |
| Result | **44 passed, 0 failed** |

- sign-in: a good key
- sign-in: a wrong secret is explained
- sign-in: an unknown client ID is explained
- a missing permission is named
- find: all six kinds of record
- list: contains
- list: a value matches the whole field only
- list: % is a plain character
- list: every one of the 546 patrons, each once
- list: as many as Koha has
- list: 250 records, more than one page, each once
- pages: all 1720 authorities, each once
- get: a record
- get: a missing patron
- find: nothing
- list: the copies of a record
- pages: any other list
- request: a record as application/marcxml+xml
- request: a record as application/marc-in-json
- request: a record as application/marc
- request: a record as text/plain
- post: a hold is placed
- delete: an empty answer
- delete: the hold is gone
- post: a missing field is named
- get: a path Koha does not have
- list: embedded records, and a filter on a field they have too
- put: letters of any script come back unchanged
- find: by such letters
- examples/update-emails.php: says what it would do
- examples/update-emails.php: and does not
- examples/update-emails.php --write: changes the address and nothing else
- examples/overdue-loans.php
- README: the quick start prints what is shown
- README: all 3 blocks run
- README: the refusal is explained
- a user name and password
- a wrong password
- the public API without a sign-in
- RESTBasicAuth off: the error names it
- RESTPublicAnonymousRequests off: the error names it
- RESTPublicAPI off: the error names it
- RESTOAuth2ClientCredentials off: the error names it
- Koha is left as it was found: every table has the same number of rows

The unit tests also run on PHP 8.2 to 8.5, and on Windows and macOS, at every change.
