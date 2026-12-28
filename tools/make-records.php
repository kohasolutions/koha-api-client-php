<?php

// Writes src/Records.php from tests/spec/schemas.json (koha-api-spec):  php tools/make-records.php

declare(strict_types=1);

['koha' => $version, 'records' => $records] = json_decode((string) file_get_contents(__DIR__ . '/../tests/spec/schemas.json'), true);
$type = static function (array $schema): string {
    $kinds = array_map(static fn (string $kind): string => match ($kind) {
        'integer' => 'int',
        'number' => 'int|float',
        'boolean' => 'bool',
        'string', 'null' => $kind,
        'array' => 'list<mixed>',
        default => 'array<string, mixed>',
    }, (array) ($schema['type'] ?? []));

    return implode('|', $kinds) ?: 'mixed';
};
$lines = '';
foreach (['patron', 'item', 'biblio', 'hold', 'checkout', 'library'] as $name) {
    $lines .= ' * @phpstan-type ' . ucfirst($name) . " array{\n";
    foreach ($records[$name]['properties'] as $field => $schema) {
        $lines .= " *     $field" . (in_array($field, $records[$name]['required'] ?? [], true) ? '' : '?') . ': ' . $type($schema) . ",\n";
    }
    $lines .= " *     ...<string, mixed>\n * }\n";
}
file_put_contents(__DIR__ . '/../src/Records.php', <<<PHP
<?php

declare(strict_types=1);

namespace KohaSolutions\ApiClient;

/**
 * The fields of the records, for editors and PHPStan. Written by tools/make-records.php from the API description of
 * Koha $version: do not edit by hand. A field is optional unless Koha says it is always there: older versions of Koha have fewer
 * fields, and some come only with `embed`.
 *
$lines */
final class Records
{
    /** The Koha release these fields were taken from. */
    public const FROM = '$version';
}

PHP);
