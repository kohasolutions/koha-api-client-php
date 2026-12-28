<?php

// Corrects email addresses from a CSV file with the columns cardnumber,email. It only says what it would do, until you add --write:
//   php examples/update-emails.php emails.csv [--write]

declare(strict_types=1);

use KohaSolutions\ApiClient\Koha;
use KohaSolutions\ApiClient\KohaError;

require 'vendor/autoload.php';

$koha = new Koha((string) getenv('KOHA_URL'), (string) getenv('KOHA_CLIENT_ID'), (string) getenv('KOHA_CLIENT_SECRET'));
[, $name] = $argv + [1 => ''];
$file = fopen($name, 'r') ?: exit("Cannot open $name\n");
while (is_array($line = fgetcsv($file, escape: ''))) {
    [$card, $email] = $line + ['', ''];
    if ((string) $card === '' || $card === 'cardnumber') {
        continue;
    }
    $patron = $koha->patrons->find(['cardnumber' => $card]);
    if ($patron === null) {
        echo "$card: no such patron\n";
    } elseif (($patron['email'] ?? null) === $email) {
        echo "$card: right already\n";
    } elseif (!in_array('--write', $argv, true)) {
        echo "$card: would change " . ($patron['email'] ?? 'nothing') . " to $email\n";
    } else {
        // Koha wants these three with every change to a patron. The fields left out keep their value.
        $needed = array_intersect_key($patron, ['surname' => 1, 'library_id' => 1, 'category_id' => 1]);
        try {
            $koha->put('/patrons/' . ($patron['patron_id'] ?? ''), $needed + ['email' => $email]);
            echo "$card: changed\n";
        } catch (KohaError $error) {
            echo "$card: {$error->getMessage()}\n";
        }
    }
}
