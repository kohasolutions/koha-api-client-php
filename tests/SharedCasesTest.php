<?php

declare(strict_types=1);

namespace KohaSolutions\ApiClient\Tests;

use KohaSolutions\ApiClient\Contains;
use KohaSolutions\ApiClient\Koha;
use KohaSolutions\ApiClient\KohaError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The cases that every Koha Solutions client passes, whatever its language: tests/spec/cases.json, from koha-api-spec.
 *
 * @phpstan-type Todo array{call: string, path?: string, params?: array<string, mixed>, on?: string, id?: string|int, filters?: array<string, mixed>, q?: array<string, mixed>, limit?: int, orderBy?: string, embed?: string}
 * @phpstan-type Expect array{method: string, path: string, query?: array<string, mixed>, headers?: array<string, string>, withoutHeaders?: list<string>, body?: mixed}
 * @phpstan-type Shared array{name: string, do: Todo, signIn?: string, signIns?: int, server: list<array{expect: Expect, answer: array<string, mixed>}>, gives?: mixed, fails?: array{reason: string, fix?: string, status?: int|null}}
 */
final class SharedCasesTest extends TestCase
{
    private static FakeKoha $fake;

    public static function setUpBeforeClass(): void
    {
        self::$fake = new FakeKoha();
    }

    public static function tearDownAfterClass(): void
    {
        self::$fake->stop();
    }

    /** @return iterable<string, array{Shared, mixed}> */
    public static function cases(): iterable
    {
        $text = (string) file_get_contents(__DIR__ . '/spec/cases.json');
        /** @var array{cases: list<Shared>} $file */
        $file = json_decode($text, true, 512, JSON_THROW_ON_ERROR);
        /** @var object{cases: list<object{do: object{body?: mixed}}>} $objects The same, where {} stays an object. */
        $objects = json_decode($text, false, 512, JSON_THROW_ON_ERROR);
        foreach ($file['cases'] as $i => $case) {
            yield $case['name'] => [$case, $objects->cases[$i]->do->body ?? null];
        }
    }

    /** @param Shared $case */
    #[DataProvider('cases')]
    public function testSharedCase(array $case, mixed $body): void
    {
        self::$fake->play($case);
        [$name, $secret, $basic] = match ($case['signIn'] ?? 'key') {
            'key' => ['id', 's3cret', false],
            'basic' => ['user', 'päss', true],
            default => ['', '', false],
        };
        $koha = new Koha(self::$fake->url, $name, $secret, basic: $basic, sleep: static function (): void {});
        $got = $error = null;
        try {
            $got = self::perform($koha, $case['do'], $body);
        } catch (KohaError $error) {
        }
        if (isset($case['fails'])) {
            self::assertNotNull($error, 'no error');
            self::assertStringContainsString($case['fails']['reason'], $error->reason);
            self::assertStringContainsString($case['fails']['fix'] ?? '', $error->fix);
            if (array_key_exists('status', $case['fails'])) {
                self::assertSame($case['fails']['status'], $error->status);
            }
        } else {
            self::assertNull($error, (string) $error);
            self::assertSame(self::rows($case['gives'] ?? null), $got);
        }

        $requests = self::$fake->requests();
        self::assertCount(count($case['server']), $requests);
        foreach ($case['server'] as $i => ['expect' => $want]) {
            [$path, $query] = explode('?', $requests[$i]['target'], 2) + [1 => ''];
            self::assertSame([$want['method'], $want['path']], [$requests[$i]['method'], $path]);
            if (isset($want['query'])) {
                self::assertEquals($want['query'], self::query($query, $want['query']));
            }
            foreach ($want['headers'] ?? [] as $header => $value) {
                self::assertSame($value, $requests[$i]['headers'][strtolower($header)] ?? null, $header);
            }
            foreach ($want['withoutHeaders'] ?? [] as $header) {
                self::assertArrayNotHasKey(strtolower($header), $requests[$i]['headers']);
            }
            if (array_key_exists('body', $want)) {
                self::assertJsonStringEqualsJsonString(json_encode($body, JSON_THROW_ON_ERROR), $requests[$i]['body']);
            }
        }
        $signIns = self::$fake->requests(token: true);
        self::assertCount($case['signIns'] ?? 1, $signIns);
        foreach ($signIns as $signIn) {
            parse_str($signIn['body'], $form);
            self::assertSame(['grant_type' => 'client_credentials', 'client_id' => 'id', 'client_secret' => 's3cret'], $form);
        }
    }

    /**
     * PHP's own parse_str would change a name such as "a.b".
     *
     * @param array<string, mixed> $want
     * @return array<string, mixed>
     */
    private static function query(string $query, array $want): array
    {
        $got = [];
        foreach (array_filter(explode('&', $query)) as $pair) {
            [$name, $value] = array_map(rawurldecode(...), explode('=', $pair, 2)) + [1 => ''];
            $got[$name] = is_array($want[$name] ?? null) ? ['json' => json_decode($value, true, 512, JSON_THROW_ON_ERROR)] : $value;
        }

        return $got;
    }

    /** @param Todo $do */
    private static function perform(Koha $koha, array $do, mixed $body): mixed
    {
        if (!isset($do['on'])) {
            $path = $do['path'] ?? '';

            return match ($do['call']) {
                'get' => $koha->get($path, $do['params'] ?? []),
                'post' => $koha->post($path, $body),
                'put' => $koha->put($path, $body),
                'delete' => $koha->delete($path),
                default => throw new \LogicException($do['call']),
            };
        }
        self::assertSame('patrons', $do['on']);
        $embed = $do['embed'] ?? '';
        if ($do['call'] === 'get') {
            return $koha->patrons->get($do['id'] ?? '', $embed);
        }
        $fields = array_map(static fn (mixed $v): mixed => is_array($v) && is_string($v['contains'] ?? null) ? new Contains($v['contains']) : $v, $do['filters'] ?? []);

        return $do['call'] === 'find'
            ? $koha->patrons->find($fields, $do['q'] ?? [], $embed)
            : iterator_to_array($koha->patrons->list($fields, $do['q'] ?? [], $do['limit'] ?? null, $do['orderBy'] ?? '', $embed));
    }

    private static function rows(mixed $value): mixed
    {
        if (is_array($value) && is_array($value['rows'] ?? null) && is_int($value['rows'][0]) && is_int($value['rows'][1])) {
            return array_map(static fn (int $n): array => ['patron_id' => $n], range($value['rows'][0], $value['rows'][1]));
        }

        return $value;
    }
}
