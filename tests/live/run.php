<?php

// Runs the package against a real Koha and writes TESTED.md and test-run.txt:  ./run live
// It creates its own patrons, key, record and items, marked KAP, and removes them. It also runs the examples and the README.
// Its input and output are the Koha process (tests/live/server.pl), so everything for people goes to STDERR.

declare(strict_types=1);

use KohaSolutions\ApiClient\Contains;
use KohaSolutions\ApiClient\Koha;
use KohaSolutions\ApiClient\KohaError;

const M = 'KAP';
// Koha's own diary and queue: they grow with every request, whoever sends it.
const GROWS = ['action_logs', 'background_jobs', 'sessions', 'oauth_access_tokens', 'statistics', 'zebraqueue', 'message_queue'];
const VERSION = '1.0.1';
$staff = getenv('KOHA_STAFF') ?: 'http://localhost:8081';
$opac = getenv('KOHA_OPAC') ?: 'http://localhost:8080';
$root = dirname(__DIR__, 2);

$lines = $results = [];
$log = static function (string $text = '') use (&$lines): void {
    fwrite(STDERR, "$text\n");
    $lines[] = $text;
};
$check = static function (string $name, bool $good, mixed $detail = null) use (&$results, $log): void {
    $results[] = [$name, $good];
    $log(($good ? 'PASS' : 'FAIL') . "  $name" . ($good ? '' : "\n      " . json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR)));
};
$ask = static function (string ...$command): mixed {
    fwrite(STDOUT, json_encode($command) . "\n");
    while (($line = fgets(STDIN)) !== false) {
        if (!str_starts_with($line, '{')) {
            continue;
        }
        $answer = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
        return array_key_exists('error', $answer) ? throw new RuntimeException("$command[0]: $answer[error]") : $answer['ok'];
    }
    throw new RuntimeException("$command[0]: the Koha process ended");
};
$refusal = static function (Closure $call): KohaError {
    try {
        return new KohaError('no error: ' . json_encode($call()));
    } catch (KohaError $error) {
        return $error;
    }
};

// An empty project that has only the package, with a plain autoloader in the place of Composer's.
$folder = sys_get_temp_dir() . '/koha-api-client';
mkdir("$folder/vendor/package", recursive: true);
(new PharData('/pipes/package.tar'))->extractTo("$folder/vendor/package");
file_put_contents("$folder/vendor/autoload.php", <<<'PHP'
<?php
spl_autoload_register(static function (string $class): void {
    $file = __DIR__ . '/package/src/' . substr($class, strlen('KohaSolutions\\ApiClient\\')) . '.php';
    is_file($file) && require $file;
});
PHP);
require "$folder/vendor/autoload.php";

$scenarios = static function (array $state) use ($ask, $check, $refusal, $staff, $opac, $root, $folder): void {
    ['patrons' => $patrons, 'items' => $items, 'biblio_id' => $biblio, 'keys' => $keys] = $state;
    ['client_id' => $id, 'client_secret' => $secret] = $keys['staff'];
    $koha = new Koha("$staff/cgi-bin/koha/mainpage.pl", $id, $secret);
    $noperm = new Koha($staff, $keys['noperm']['client_id'], $keys['noperm']['client_secret']);

    $koha->signIn();
    $check('sign-in: a good key', true);
    foreach (['a wrong secret' => [$id, 'wrong'], 'an unknown client ID' => ['nobody', 'wrong']] as $name => $pair) {
        $error = $refusal(static fn () => (new Koha($staff, ...$pair))->signIn());
        $check("sign-in: $name is explained", str_contains($error->reason, 'does not know this client'), $error->reason);
    }
    $error = $refusal(static fn () => $noperm->patrons->find([]));
    $check('a missing permission is named', str_contains($error->fix, 'borrowers (list_borrowers)'), $error->getMessage());

    foreach (['patrons', 'items', 'biblios', 'holds', 'checkouts', 'libraries'] as $kind) {
        $koha->$kind->find([]);
    }
    $check('find: all six kinds of record', true);
    $rows = array_column(iterator_to_array($koha->patrons->list(['surname' => new Contains('khan'), 'library_id' => M . '1'])), 'patron_id');
    sort($rows);
    $want = [$patrons['reader'], $patrons['reader2']];
    sort($want);
    $check('list: contains', $rows == $want, $rows);
    $check('list: a value matches the whole field only', iterator_count($koha->patrons->list(['surname' => 'khan', 'library_id' => M . '1'])) === 0);
    $check('list: % is a plain character', iterator_count($koha->patrons->list(['surname' => new Contains(M . '%K')])) === 0);
    $ids = array_column(iterator_to_array($koha->patrons->list()), 'patron_id');
    $check('list: every one of the ' . count($ids) . ' patrons, each once', count(array_unique($ids)) === count($ids) && count($ids) > 200);
    $have = (int) $ask('counts')['borrowers'];
    $check('list: as many as Koha has', $have === count($ids), $have);
    // Two lists whose number Koha does not tell.
    $ids = array_column(iterator_to_array($koha->biblios->list(limit: 250)), 'biblio_id');
    $check('list: 250 records, more than one page, each once', count($ids) === 250 && count(array_unique($ids)) === 250, count($ids));
    $ids = array_column(iterator_to_array($koha->pages('/authorities', ['_order_by' => '+authority_id'])), 'authority_id');
    $have = (int) $ask('counts')['auth_header'];
    $check("pages: all $have authorities, each once", $have > 100 && count(array_unique($ids)) === count($ids) && count($ids) === $have, count($ids));
    $check('get: a record', $koha->patrons->get($patrons['reader'])['cardnumber'] === M . 'CARD3');
    $error = $refusal(static fn () => $koha->patrons->get(99999999));
    $check('get: a missing patron', $error->status === 404 && str_contains($error->reason, 'Patron not found'), $error->reason);
    $check('find: nothing', $koha->patrons->find(['cardnumber' => M . 'NOBODY']) === null);
    $rows = array_column(iterator_to_array($koha->items->list(['biblio_id' => $biblio])), 'external_id');
    $check('list: the copies of a record', $rows === [M . 'ITEM1', M . 'ITEM2', M . 'ITEM3'], $rows);
    $check('pages: any other list', iterator_count($koha->pages("/biblios/$biblio/items")) === 3);
    foreach (['application/marcxml+xml' => '<subfield', 'application/marc-in-json' => '"subfields"', 'application/marc' => "\x1f", 'text/plain' => '245'] as $accept => $sign) {
        $text = $koha->request('GET', "/biblios/$biblio", accept: $accept)->content;
        $check("request: a record as $accept", str_contains($text, M . ' test book') && str_contains($text, $sign), substr($text, 0, 200));
    }

    $hold = $koha->post('/holds', ['patron_id' => $patrons['reader'], 'biblio_id' => $biblio, 'pickup_library_id' => M . '1']);
    $check('post: a hold is placed', ($koha->holds->find(['patron_id' => $patrons['reader']])['hold_id'] ?? 0) === $hold['hold_id'], $hold);
    $check('delete: an empty answer', $koha->delete("/holds/$hold[hold_id]") === null);
    $check('delete: the hold is gone', $koha->holds->find(['patron_id' => $patrons['reader']]) === null);
    $error = $refusal(static fn () => $koha->post('/holds', ['patron_id' => 1]));
    $check('post: a missing field is named', str_contains($error->reason, 'pickup_library_id: Missing property'), $error->reason);
    $error = $refusal(static fn () => $koha->get('/nosuch'));
    $check('get: a path Koha does not have', str_contains($error->reason, 'has no GET /nosuch'), $error->reason);

    $koha->post('/checkouts', ['patron_id' => $patrons['reader'], 'item_id' => $items[0]]);
    $rows = iterator_to_array($koha->checkouts->list(['library_id' => M . '1'], embed: 'patron,item.biblio'));
    $check('list: embedded records, and a filter on a field they have too', count($rows) === 1 && $rows[0]['item']['biblio']['title'] === M . ' test book', $rows);

    $needed = array_intersect_key($koha->patrons->get($patrons['reader2']), ['surname' => 1, 'library_id' => 1, 'category_id' => 1]);
    $koha->put("/patrons/$patrons[reader2]", $needed + ['address' => 'اردو ادب, é & %']);
    $check('put: letters of any script come back unchanged', $koha->patrons->get($patrons['reader2'])['address'] === 'اردو ادب, é & %');
    $check('find: by such letters', ($koha->patrons->find(['address' => new Contains('ادب, é & %')])['patron_id'] ?? 0) === $patrons['reader2']);

    // The examples, in the empty project.
    $php = static function (string ...$command) use ($folder, $staff, $id, $secret): string {
        $env = ['KOHA_URL' => $staff, 'KOHA_CLIENT_ID' => $id, 'KOHA_CLIENT_SECRET' => $secret] + getenv();
        $process = proc_open([PHP_BINARY, ...$command], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, $folder, $env);
        $text = stream_get_contents($pipes[1]);
        proc_close($process);

        return $text;
    };
    foreach (glob("$root/examples/*.php") as $file) {
        copy($file, "$folder/" . basename($file));
    }
    file_put_contents("$folder/emails.csv", "cardnumber,email\n" . M . "CARD3,new@example.org\n" . M . "NOBODY,x@example.org\n");
    $before = $koha->patrons->get($patrons['reader']);
    $dry = $php('update-emails.php', 'emails.csv');
    $check('examples/update-emails.php: says what it would do', str_contains($dry, 'would change nothing to new@example.org') && str_contains($dry, 'no such patron'), $dry);
    $check('examples/update-emails.php: and does not', $koha->patrons->get($patrons['reader'])['email'] === null);
    $wrote = $php('update-emails.php', 'emails.csv', '--write');
    $after = $koha->patrons->get($patrons['reader']);
    $changed = array_keys(array_filter($after, static fn ($value, $field) => $value !== $before[$field] && $field !== 'updated_on', ARRAY_FILTER_USE_BOTH));
    $check('examples/update-emails.php --write: changes the address and nothing else', $changed === ['email'] && $after['email'] === 'new@example.org', [$wrote, $changed]);
    $overdue = $php('overdue-loans.php');
    $check('examples/overdue-loans.php', str_starts_with($overdue, 'due,cardnumber') && !preg_match('/Warning|error/i', $overdue), substr($overdue, 0, 300));

    // The README, as a reader would run it: its php blocks one after the other.
    $readme = file_get_contents("$root/README.md");
    preg_match_all('/```php\n(.*?)```/s', $readme, $blocks);
    file_put_contents("$folder/readme.php", implode("\n", $blocks[1]));
    preg_match('/```text\n(.*?)```/s', $readme, $shown);
    $got = $php('readme.php');
    $check('README: the quick start prints what is shown', str_starts_with($got, $shown[1]), substr($got, 0, 400));
    $check('README: all ' . count($blocks[1]) . ' blocks run', count($blocks[1]) === 3 && str_contains($got, 'Bennett') && str_contains($got, '<record') && !preg_match('/Warning:|Fatal|Deprecated:/', $got), substr($got, -600));
    $check('README: the refusal is explained', preg_match('/^404 Patron not found/m', $got) === 1, substr($got, -300));

    // The settings, one at a time.
    $basic = static fn (string $password) => new Koha($staff, strtolower(M) . 'user1', $password, basic: true);
    $basic('Kac-test-Pass1')->libraries->find([]);
    $check('a user name and password', true);
    $error = $refusal(static fn () => $basic('no')->libraries->find([]));
    $check('a wrong password', str_contains($error->reason, 'invalid password'), $error->reason);
    $open = new Koha($opac);
    $check('the public API without a sign-in', array_is_list($open->get('/public/libraries', ['_per_page' => 1])));
    $attempts = [
        'RESTBasicAuth' => static fn () => $basic('Kac-test-Pass1')->get('/libraries'),
        'RESTPublicAnonymousRequests' => static fn () => $open->get('/public/libraries'),
        'RESTPublicAPI' => static fn () => $open->get('/public/libraries'),
        'RESTOAuth2ClientCredentials' => static fn () => (new Koha($staff, $id, $secret))->signIn(),
    ];
    foreach ($attempts as $setting => $attempt) {
        $ask('pref', $setting, '0');
        $error = $refusal($attempt);
        $ask('pref', $setting, '1');
        $check("$setting off: the error names it", str_contains($error->fix, $setting), $error->getMessage());
    }
};

$before = $ask('counts');
$state = $ask('setup');
$release = $ask('version');
$source = implode('', array_map(file_get_contents(...), glob("$root/src/*.php")));
$log('koha-api-client ' . VERSION . " (PHP), Koha $release, source sha256 " . hash('sha256', $source) . "\n");
try {
    $scenarios($state);
} catch (Throwable $error) {
    $check('the test ran to its end', false, (string) $error);
} finally {
    $ask('teardown');
}
$after = $ask('counts');
$changed = array_values(array_filter(array_keys($before), static fn ($table) => !in_array($table, GROWS, true) && $before[$table] !== $after[$table]));
$check('Koha is left as it was found: every table has the same number of rows', $changed === [], $changed);
$failed = count(array_filter($results, static fn ($r) => !$r[1]));
$log("\n" . (count($results) - $failed) . " passed, $failed failed");
file_put_contents("$root/test-run.txt", implode("\n", $lines) . "\n");
if ($failed) {
    fwrite(STDERR, "TESTED.md is unchanged.\n");
    exit(1);
}
$list = implode("\n", array_map(static fn ($r) => "- $r[0]", $results));
file_put_contents("$root/TESTED.md", '# Tested

<!-- Written by `./run live`. Do not edit by hand. -->

The package was unpacked in an empty project and run against a real Koha. The test made its own patrons, keys, record and items, and
removed them.

| | |
|---|---|
| koha-api-client (PHP) | ' . VERSION . " |
| Koha | **$release** (koha-testing-docker) |
| PHP | " . PHP_VERSION . ' |
| Run at | ' . gmdate('Y-m-d\TH:i:s\Z') . ' |
| Result | **' . count($results) . " passed, 0 failed** |

$list

The unit tests also run on PHP 8.2 to 8.5, and on Windows and macOS, at every change.
");
