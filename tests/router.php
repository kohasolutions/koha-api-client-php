<?php

// A small Koha for `php -S`: answers the requests of one case in their order and writes down what it was sent. FakeKoha starts it.

declare(strict_types=1);

$folder = (string) getenv('FAKE_KOHA');
$case = json_decode((string) file_get_contents("$folder/case.json"), true);
$log = "$folder/requests.jsonl";
$before = array_map(static fn (string $line): array => json_decode($line, true), file($log) ?: []);
$path = (string) preg_replace('#^/api/v1#', '', (string) $_SERVER['REQUEST_URI']);
$isToken = $path === '/oauth/token';
$request = ['method' => $_SERVER['REQUEST_METHOD'], 'target' => $path, 'token' => $isToken, 'headers' => array_change_key_case(getallheaders()), 'body' => file_get_contents('php://input')];
file_put_contents($log, json_encode($request, JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND);

if (isset($case['delay'])) {
    usleep((int) $case['delay']);
}
$nth = count(array_filter($before, static fn (array $r): bool => $r['token'] === $isToken));
$answer = $isToken
    ? ($case['token'] ?? ['status' => 200, 'body' => ['access_token' => 'token' . ($nth + 1), 'expires_in' => 3600]])
    : ($case['server'][$nth]['answer'] ?? ['status' => 500, 'body' => null]);
$body = isset($answer['rows']) ? array_map(static fn (int $n): array => ['patron_id' => $n], range(...$answer['rows'])) : ($answer['body'] ?? null);
http_response_code($answer['status']);
foreach (($answer['headers'] ?? []) + ['Content-Type' => 'application/json;charset=UTF-8'] as $name => $value) {
    header("$name: $value", true, $answer['status']);
}
echo $answer['text'] ?? ($body === null ? '' : json_encode($body));
