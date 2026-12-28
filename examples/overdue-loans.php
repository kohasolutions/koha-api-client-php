<?php

// Overdue loans with the patron and the title, as CSV:  php examples/overdue-loans.php > overdue.csv

declare(strict_types=1);

use KohaSolutions\ApiClient\Koha;

require 'vendor/autoload.php';

$koha = new Koha((string) getenv('KOHA_URL'), (string) getenv('KOHA_CLIENT_ID'), (string) getenv('KOHA_CLIENT_SECRET'));
// A spreadsheet must not run a value as a formula.
$cell = static fn (mixed $value): string => (string) preg_replace('/^(?=[=+\-@\t\r])/', "'", is_scalar($value) ? (string) $value : '');
$write = static fn (mixed ...$cells): int|false => fputcsv(STDOUT, array_map($cell, $cells), escape: '');

$write('due', 'cardnumber', 'surname', 'barcode', 'title');
$overdue = ['due_date' => ['<' => gmdate('Y-m-d\TH:i:s\Z')]];
foreach ($koha->checkouts->list(q: $overdue, orderBy: '+due_date', embed: 'patron,item.biblio') as $loan) {
    /** @var array{due_date: string, patron: array<string, mixed>, item: array{external_id: ?string, biblio: array<string, mixed>}} $loan */
    ['patron' => $patron, 'item' => $item] = $loan;
    $write(substr($loan['due_date'], 0, 10), $patron['cardnumber'], $patron['surname'], $item['external_id'], $item['biblio']['title']);
}
