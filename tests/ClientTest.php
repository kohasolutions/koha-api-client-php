<?php

declare(strict_types=1);

namespace KohaSolutions\ApiClient\Tests;

use KohaSolutions\ApiClient\Koha;
use KohaSolutions\ApiClient\KohaError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** What only this client has to prove: time, connections, secrets, paths and settings of cURL. */
final class ClientTest extends TestCase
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

    /** @param array<string, mixed> $more */
    private static function answers(int $times, array $more = []): void
    {
        self::$fake->play(['server' => array_fill(0, $times, ['answer' => ['status' => 200, 'body' => []]])] + $more);
    }

    public function testATokenIsRenewedAMinuteBeforeItEnds(): void
    {
        self::answers(3);
        $now = 1000.0;
        $koha = new Koha(self::$fake->url, 'id', 's3cret', clock: static function () use (&$now): float {
            return $now;
        });
        $koha->get('/libraries');
        $now += 3500;
        $koha->get('/libraries');
        self::assertCount(1, self::$fake->requests(token: true));
        $now += 45;
        $koha->get('/libraries');
        self::assertCount(2, self::$fake->requests(token: true));
    }

    public function testTheSecretIsNeverShown(): void
    {
        self::$fake->play(['server' => [], 'token' => ['status' => 403, 'body' => ['error' => 'access_denied']]]);
        $koha = new Koha(self::$fake->url, 'id', 's3cret');
        $shown = print_r($koha, true) . json_encode($koha);
        ob_start();
        var_dump($koha);
        $shown .= ob_get_clean();
        try {
            $koha->signIn();
            self::fail('no error');
        } catch (KohaError $error) {
            $shown .= $error;
        }
        try {
            new Koha('ftp://example.org', 'id', 's3cret');
            self::fail('no error');
        } catch (KohaError $error) {
            $shown .= $error . print_r($error->getTrace(), true);
        }
        self::assertStringNotContainsString('s3cret', $shown);
        $this->expectException(\LogicException::class);
        serialize($koha);
    }

    public function testNobodyListening(): void
    {
        $this->expectException(KohaError::class);
        $this->expectExceptionMessage('Cannot reach http://127.0.0.1:9');
        (new Koha('http://127.0.0.1:9'))->get('/x');
    }

    public function testASlowServer(): void
    {
        self::answers(1, ['delay' => 600_000]);
        try {
            (new Koha(self::$fake->url, timeout: 0.2))->get('/x');
            self::fail('no error');
        } catch (KohaError $error) {
            self::assertSame('Koha did not answer in 0.2 seconds.', $error->reason);
            self::assertNull($error->status);
        }
        usleep(600_000); // the small server does one request at a time
    }

    public function testHttpsWhereThereIsNone(): void
    {
        self::answers(0);
        $this->expectExceptionMessage('No HTTPS at');
        (new Koha(str_replace('http:', 'https:', self::$fake->url)))->get('/x');
    }

    public function testCurlOptionsAreUsedButCannotFollowARedirect(): void
    {
        self::$fake->play(['server' => [['answer' => ['status' => 302, 'headers' => ['Location' => self::$fake->url . '/api/v1/other'], 'body' => null]]]]);
        $koha = new Koha(self::$fake->url, curlOptions: [CURLOPT_FOLLOWLOCATION => true, CURLOPT_USERAGENT => 'my-library']);
        try {
            $koha->get('/x');
            self::fail('no error');
        } catch (KohaError $error) {
            self::assertSame(302, $error->status);
        }
        $requests = self::$fake->requests();
        self::assertCount(1, $requests);
        self::assertSame('my-library', $requests[0]['headers']['user-agent']);
    }

    /** @return iterable<list<string>> */
    public static function badPaths(): iterable
    {
        return [['/patrons/../items'], ['/patrons/%2e%2E/items'], ['/patrons/..'], ['/a\\b'], ['/a#b'], ["/a\r\nX-Evil: 1"]];
    }

    #[DataProvider('badPaths')]
    public function testAPathThatWouldReachAnotherEndpointIsRefused(string $path): void
    {
        $this->expectExceptionMessage('cannot be used');
        (new Koha(self::$fake->url))->get($path);
    }

    public function testTheAddressMayBePastedFromTheBrowser(): void
    {
        self::assertSame('https://staff.example.org', Koha::cleanUrl('staff.example.org'));
        self::assertSame('http://localhost:8081', Koha::cleanUrl(' http://localhost:8081/cgi-bin/koha/mainpage.pl?x=1 '));
        self::assertSame('https://example.org/library', Koha::cleanUrl('https://example.org/library/api/v1/patrons'));
        $this->expectExceptionMessage('out of the address');
        Koha::cleanUrl('https://user:pw@example.org');
    }
}
