# koha-api-client for PHP

An open source SDK for the REST API of the Koha library system. It signs in for you, reads long lists page by page, knows the fields of every
record, and when Koha refuses a request it says why and what to change.

[![Checks](https://github.com/kohasolutions/koha-api-client-php/actions/workflows/ci.yml/badge.svg)](https://github.com/kohasolutions/koha-api-client-php/actions/workflows/ci.yml)
[![Packagist](https://img.shields.io/packagist/v/kohasolutions/koha-api-client)](https://packagist.org/packages/kohasolutions/koha-api-client)
[![Tested on Koha 26.11](https://img.shields.io/badge/tested_on-Koha_26.11-2e7d32)](https://github.com/kohasolutions/koha-api-client-php/blob/main/TESTED.md)
[![MIT licence](https://img.shields.io/badge/licence-MIT-blue)](LICENSE)

## Who this is for

Developers who connect Koha to a website, an app or another system. You need PHP 8.2 or newer with cURL, and an API key of your Koha. Nothing is
installed on the Koha server, and the package itself needs no other package.

**Keep the key out of the web folder and out of Git.** It can read patrons. Give it to PHP as environment variables, as below.

## Step 1: Install PHP and Composer

Skip this if `php --version` prints 8.2 or higher and `composer --version` works. Only this step differs between Windows
and Ubuntu.

### On Windows

1. Install PHP: [php.net/downloads](https://www.php.net/downloads.php) has the steps for Windows.
2. Download and run [Composer-Setup.exe](https://getcomposer.org/Composer-Setup.exe). It finds your PHP.
3. Open a new PowerShell window and check both. The list must contain `curl`:

   ```powershell
   composer --version
   php -m
   ```

If `curl` is missing, run `php --ini` to see which `php.ini` PHP reads, and remove the `;` in front of `extension=curl`
in that file.

### On Ubuntu

Use Ubuntu 24.04 or newer: the PHP of 22.04 is too old.

```bash
sudo apt update
sudo apt install php-cli php-curl composer unzip
php --version
```

## Step 2: Install the client and read some books

First [switch the API on in Koha](#before-you-start-switch-the-api-on-in-koha) and make a key. Then, in the folder of your project:

```bash
composer require kohasolutions/koha-api-client
```

```php
<?php

use KohaSolutions\ApiClient\{Contains, Koha, KohaError};

require 'vendor/autoload.php';

$koha = new Koha(getenv('KOHA_URL'), getenv('KOHA_CLIENT_ID'), getenv('KOHA_CLIENT_SECRET'));

foreach ($koha->biblios->list(['title' => new Contains('perl')], limit: 3) as $book) {
    echo "$book[biblio_id] $book[title] $book[author]\n";
}
```

### Run it

Save the code as `books.php`. Give it the address of your staff interface and the key, then run it.

On Windows, in PowerShell:

```powershell
$env:KOHA_URL = "https://staff.library.example.org"
$env:KOHA_CLIENT_ID = "your client ID"
$env:KOHA_CLIENT_SECRET = "your secret"
php books.php
```

On Ubuntu or a Mac:

```bash
export KOHA_URL="https://staff.library.example.org"
export KOHA_CLIENT_ID="your client ID"
export KOHA_CLIENT_SECRET="your secret"
php books.php
```

It prints:

```text
5 Perl best practices / Conway, Damian
11 CGI programming with Perl / Guelich, Scott.
13 Programming the Perl DBI / Descartes, Alligator.
```

## Before you start: switch the API on in Koha

A new Koha does not accept API keys. Someone with the right to change system preferences does this once:

1. **Koha administration > System preferences**: search for `RESTOAuth2ClientCredentials` and choose *Enable*.
2. Create a patron only for this purpose, with only the permissions the work needs (**More > Set permissions**):

   | To work with | The patron needs |
   |---|---|
   | libraries, items, biblios | `catalogue` |
   | patrons | `borrowers`: `list_borrowers` to read, `edit_borrowers` to change |
   | checkouts | `circulate`: `circulate_remaining_permissions` |
   | holds | `reserveforothers`: `place_holds` |

3. On that patron's record: **More > Manage API keys > Generate a new client id/key pair**. Copy the secret now: Koha shows it only once.

## Records

`koha.patrons`, `items`, `biblios`, `holds`, `checkouts` and `libraries` each have:

| | |
|---|---|
| `get(id)` | one record; an error when it is not there |
| `find(fields)` | the first record that matches, or `null` |
| `list(fields, ...)` | every record that matches, for `foreach`; it fetches the next page when you get there |

```php
$patron = $koha->patrons->find(['cardnumber' => '23529000318858']);
echo $patron['surname'] ?? 'nobody', "\n";

// Loans that end before 2027, with the patron and the title added by Koha
$loans = $koha->checkouts->list(
    ['library_id' => 'CPL'],
    q: ['due_date' => ['<' => '2027-01-01T00:00:00Z']],
    embed: 'patron,item.biblio',
    orderBy: '+due_date',
    limit: 10,
);
foreach ($loans as $loan) {
    echo "$loan[due_date] {$loan['patron']['surname']} {$loan['item']['biblio']['title']}\n";
}
```

A value matches the whole field, `new Contains()` a part of it. `q` takes any [Koha query](https://api.koha-community.org), for what fields cannot say.

## Every other endpoint

With the paths and parameters of <https://api.koha-community.org>:

```php
$types = $koha->get('/item_types', ['_per_page' => 50]);

foreach ($koha->pages('/biblios/262/items') as $item) {
    echo "$item[external_id]\n";
}

echo $koha->request('GET', '/biblios/262', accept: 'application/marcxml+xml')->content;

try {
    $koha->patrons->get(99999999);
} catch (KohaError $error) {
    echo "$error->status $error->reason $error->fix\n";
}
```

`put`, `patch` and `delete` work the same way.

## Editors and PHPStan

The six collections know the fields of their records, made from Koha's own API description, so an editor completes them and PHPStan finds a
wrong name. This is a help while writing, not a check of what arrives. Fields are optional, because an older Koha has fewer of them.

## Good to know

- **The token** is fetched at the first request and renewed by itself. It lives as long as the object, so make one `Koha` and reuse it.
- **A read is sent again**, twice at most, when Koha is away for a moment (502, 503, 504). Nothing that writes is ever sent again.
- **A redirect is refused**, not followed, so the key goes only to the address you gave.
- **A user name and password** work too: `new Koha($url, $user, $password, basic: true)`, when `RESTBasicAuth` is on. Without a sign-in, the public
  endpoints (`/public/...`) can be read at the address of the OPAC.
- **A proxy or your own certificate authority:** `curlOptions: [CURLOPT_PROXY => '...']` or `[CURLOPT_CAINFO => '...']`.
- **Time limit:** 60 seconds for an answer; `timeout: 120` waits longer.

## When Koha refuses

| `$error->reason` | What to do |
|---|---|
| `Koha does not accept API keys yet.` | Switch on `RESTOAuth2ClientCredentials` |
| `Koha does not know this client ID and secret.` | Copy both again, or make a new key |
| `The key works, but its patron may not do this` | Give the patron the permission that `$error->fix` names |
| `Koha's public API is switched off.` | Switch on `RESTPublicAPI` |
| `... sends requests on to ...` | Use the address the browser shows |
| `The HTTPS certificate ... cannot be trusted` | Correct the certificate |

## Compatibility

Run against a real Koha before each release: [TESTED.md](TESTED.md) has the version and every check. Older Koha versions have fewer endpoints.

## Contributing

Issues and pull requests are welcome; see [CONTRIBUTING.md](https://github.com/kohasolutions/.github/blob/main/CONTRIBUTING.md). `./run composer install` and
`./run test` run the unit tests in a container, and `./run live` the checks on a real Koha (koha-testing-docker).

## Related

- [Show Koha data in your own website or app](https://github.com/kohasolutions/koha-api-spec/blob/main/WHAT-YOU-CAN-SHOW.md): what you can show, with ready examples
- [Python, TypeScript and PHP side by side](https://github.com/kohasolutions/koha-api-spec/blob/main/COMPARE.md): the same example in each
- [koha-api-client](https://github.com/kohasolutions/koha-api-client): this SDK for Python, with a command line tool
- [koha-api-client-js](https://github.com/kohasolutions/koha-api-client-js): this SDK for TypeScript and JavaScript
- [koha-health-check](https://github.com/kohasolutions/koha-health-check): find out why a Koha server is broken
- [koha-sql-reports](https://github.com/kohasolutions/koha-sql-reports): SQL reports that work on current Koha
- Knowledge base: [Koha articles](https://kohasolutions.com/knowledge-base)

<!-- about:start -->
## About Koha Solutions

**Koha Solutions** helps libraries run Koha well: Koha hosting, migration and support for libraries worldwide.
Our mission: empowering libraries with smart digital solutions.

We work with college, university, school and public libraries, entirely online. What we do:

- **Koha Cloud** ([myopac.com](https://myopac.com)): Koha's library workflows as a fully managed service. We set it
  up, host it, back it up and upgrade it, so the library can look after its readers instead of a server.
- **Koha Certificate** ([kohasolutions.com/koha-certificate](https://kohasolutions.com/koha-certificate)): Koha
  training on a running library system, with assignments scored from the work trainees actually do.
- **Custom websites** for libraries and institutions, built by the same team
  ([kohasolutions.com/custom-website](https://kohasolutions.com/custom-website)).
- **Services** for libraries that run their own Koha: installation, migration from other systems, support,
  customisation, RFID and multilingual catalogues ([kohasolutions.com/koha-services](https://kohasolutions.com/koha-services)).

The tools in this organisation are free and open source, built from the problems we solve for libraries every day.
Practical answers to everyday Koha questions are in our [knowledge base](https://kohasolutions.com/knowledge-base).

**Talk to us:** [kohasolutions.com/contact](https://kohasolutions.com/contact) ·
[LinkedIn](https://www.linkedin.com/company/kohasolutions) · [YouTube](https://www.youtube.com/@kohasolutions) ·
[GitHub](https://github.com/kohasolutions)
<!-- about:end -->

## Licence

MIT. Not affiliated with or endorsed by the Koha Community; Koha is free software at <https://koha-community.org>.
