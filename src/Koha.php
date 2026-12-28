<?php

declare(strict_types=1);

namespace KohaSolutions\ApiClient;

/**
 * One Koha.
 *
 *     $koha = new Koha('https://staff.library.example.org', $clientId, $clientSecret);
 *     foreach ($koha->patrons->list(['surname' => 'Khan']) as $patron) { ... }
 *
 * @phpstan-import-type Patron from Records
 * @phpstan-import-type Item from Records
 * @phpstan-import-type Biblio from Records
 * @phpstan-import-type Hold from Records
 * @phpstan-import-type Checkout from Records
 * @phpstan-import-type Library from Records
 */
final class Koha
{
    public const PAGE_SIZE = 100;
    /** Koha is restarting, or a server in front of it is: a read may be sent again after these seconds. */
    private const AWAY = [502, 503, 504];
    private const WAITS = [0.5, 2.0];

    public readonly string $url;
    /** @var Collection<Patron> */
    public readonly Collection $patrons;
    /** @var Collection<Item> */
    public readonly Collection $items;
    /** @var Collection<Biblio> */
    public readonly Collection $biblios;
    /** @var Collection<Hold> */
    public readonly Collection $holds;
    /** @var Collection<Checkout> */
    public readonly Collection $checkouts;
    /** @var Collection<Library> */
    public readonly Collection $libraries;

    private ?\CurlHandle $curl = null;
    private string $token = '';
    private float $tokenUntil = 0.0;
    /** @var \Closure(): float */
    private readonly \Closure $clock;
    /** @var \Closure(float): void */
    private readonly \Closure $sleep;

    /**
     * @param string $url The address of the staff interface, or of the OPAC for the public endpoints.
     * @param string $clientId Of an API key. Without it only the public endpoints (`/public/...`) can be read.
     * @param bool $basic The two are a user name and a password, not an API key.
     * @param float $timeout Seconds to wait for each answer.
     * @param array<int, mixed> $curlOptions Added to every request, for example `[CURLOPT_PROXY => '...']` or `[CURLOPT_CAINFO => '...']`.
     * @param (\Closure(): float)|null $clock For tests.
     * @param (\Closure(float): void)|null $sleep For tests.
     */
    public function __construct(
        string $url,
        private readonly string $clientId = '',
        #[\SensitiveParameter]
        private readonly string $clientSecret = '',
        private readonly bool $basic = false,
        private readonly float $timeout = 60.0,
        private readonly array $curlOptions = [],
        ?\Closure $clock = null,
        ?\Closure $sleep = null,
    ) {
        $this->url = self::cleanUrl($url);
        $this->clock = $clock ?? static fn (): float => hrtime(true) / 1e9;
        $this->sleep = $sleep ?? static function (float $seconds): void {
            usleep((int) ($seconds * 1e6));
        };
        $this->patrons = new Collection($this, '/patrons', 'patron_id');
        $this->items = new Collection($this, '/items', 'item_id');
        $this->biblios = new Collection($this, '/biblios', 'biblio_id');
        $this->holds = new Collection($this, '/holds', 'hold_id');
        $this->checkouts = new Collection($this, '/checkouts', 'checkout_id');
        $this->libraries = new Collection($this, '/libraries', 'library_id');
    }

    /**
     * What `var_dump` shows: never the secret or the token.
     *
     * @return array{url: string}
     */
    public function __debugInfo(): array
    {
        return ['url' => $this->url];
    }

    public function __serialize(): never
    {
        throw new \LogicException('A Koha client holds a secret and an open connection: it cannot be stored.');
    }

    /** The address of a Koha from whatever was pasted: a bare host, or the full address of any Koha page. */
    public static function cleanUrl(string $text): string
    {
        $text = trim($text);
        if (!str_contains($text, '://')) {
            $text = "https://$text";
        }
        $parts = parse_url($text);
        if ($parts === false || !isset($parts['host'], $parts['scheme']) || !in_array(strtolower($parts['scheme']), ['http', 'https'], true)) {
            throw new KohaError("This is not a web address: $text", 'Example: https://staff.library.example.org');
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new KohaError('Leave the user name and password out of the address.', 'Give them as clientId and clientSecret, with basic: true.');
        }
        $path = preg_split('#/(?:cgi-bin|api/v1|intranet-tmpl|opac-tmpl)(?:/|$)#', $parts['path'] ?? '');
        $port = isset($parts['port']) ? ":{$parts['port']}" : '';

        return strtolower($parts['scheme']) . "://{$parts['host']}$port" . rtrim($path[0] ?? '', '/');
    }

    /**
     * The answer of any GET endpoint, e.g. `$koha->get('/libraries/CPL')`.
     *
     * @param array<string, mixed> $params Arrays are sent as JSON; null is left out.
     */
    public function get(string $path, array $params = [], string $embed = ''): mixed
    {
        return $this->request('GET', $path, $params, embed: $embed)->json();
    }

    /** @param mixed $body Sent as JSON. For an object without fields give `new \stdClass()`. */
    public function post(string $path, mixed $body = null): mixed
    {
        return $this->request('POST', $path, body: $body)->json();
    }

    public function put(string $path, mixed $body = null): mixed
    {
        return $this->request('PUT', $path, body: $body)->json();
    }

    public function patch(string $path, mixed $body = null): mixed
    {
        return $this->request('PATCH', $path, body: $body)->json();
    }

    public function delete(string $path): mixed
    {
        return $this->request('DELETE', $path)->json();
    }

    /**
     * Sends one request and gives the answer as it came. Throws `KohaError` when Koha refuses it.
     *
     * A GET is sent again, twice at most, when Koha is away for a moment. Nothing that writes is ever sent again.
     *
     * @param array<string, mixed> $params
     * @param string $accept The format wanted. For MARC: `application/marcxml+xml`, `application/marc-in-json`, `application/marc`.
     */
    public function request(
        string $method,
        string $path,
        array $params = [],
        mixed $body = null,
        string $embed = '',
        string $accept = 'application/json',
    ): Response {
        $target = self::cleanPath($path);
        $query = self::query($params);
        $address = $target . ($query === '' ? '' : (str_contains($target, '?') ? '&' : '?') . $query);
        $headers = ["Accept: $accept"];
        if ($embed !== '') {
            $headers[] = "x-koha-embed: $embed";
        }
        $data = null;
        if ($body !== null) {
            $data = self::encode($body);
            $headers[] = 'Content-Type: application/json';
        }
        $response = $this->signed($method, $address, $headers, $data);
        foreach ($method === 'GET' ? self::WAITS : [] as $wait) {
            if (!in_array($response->status, self::AWAY, true)) {
                break;
            }
            ($this->sleep)($wait);
            $response = $this->signed($method, $address, $headers, $data);
        }
        if ($response->status === 401 && $this->usesKey()) {
            // The token was dropped on the server's side. Koha did nothing with the request, so it is safe to repeat.
            $this->token = '';
            $response = $this->signed($method, $address, $headers, $data);
        }
        if ($response->status >= 300) {
            throw KohaError::fromResponse($response->status, self::body($response), $method, explode('?', $target)[0]);
        }

        return $response;
    }

    /**
     * Every row of a list, page by page.
     *
     * Koha gives rows in no fixed order, so without `_order_by` a long list can repeat one row and miss another. The collections
     * (`$koha->patrons` and the others) set it for you.
     *
     * @param array<string, mixed> $params
     * @return \Generator<int, mixed, mixed, void>
     */
    public function pages(string $path, array $params = [], string $embed = ''): \Generator
    {
        $params += ['_per_page' => self::PAGE_SIZE];
        $size = is_numeric($params['_per_page']) ? (int) $params['_per_page'] : self::PAGE_SIZE;
        $number = 0;
        $before = null;
        for ($page = 1;; $page++) {
            $response = $this->request('GET', $path, ['_page' => $page] + $params, embed: $embed);
            $rows = $response->json();
            if (!is_array($rows) || !array_is_list($rows)) {
                throw new KohaError("$path does not give a list.", 'Ask for it with get().');
            }
            $total = $response->header('X-Total-Count');
            $told = $total !== null && ctype_digit($total);
            // Koha does not tell the number of some lists, /biblios among them: those end with a page that is not full.
            // A list that has no pages gives the same rows again.
            if (!$told && $rows === $before) {
                return;
            }
            foreach ($rows as $row) {
                yield $number++ => $row;
            }
            if ($told ? $rows === [] || $page * $size >= (int) $total : count($rows) !== $size) {
                return;
            }
            $before = $rows;
        }
    }

    /** Checks the key now instead of at the first request. */
    public function signIn(): void
    {
        if ($this->usesKey()) {
            $this->fetchToken();
        }
    }

    private function usesKey(): bool
    {
        return $this->clientId !== '' && !$this->basic;
    }

    /** @param list<string> $headers */
    private function signed(string $method, string $address, array $headers, ?string $data): Response
    {
        if ($this->usesKey()) {
            if ($this->token === '' || ($this->clock)() >= $this->tokenUntil) {
                $this->fetchToken();
            }
            $headers[] = "Authorization: Bearer $this->token";
        } elseif ($this->basic) {
            $headers[] = 'Authorization: Basic ' . base64_encode("$this->clientId:$this->clientSecret");
        }

        return $this->send($method, $address, $headers, $data);
    }

    private function fetchToken(): void
    {
        $asked = ($this->clock)();
        $form = http_build_query(['grant_type' => 'client_credentials', 'client_id' => $this->clientId, 'client_secret' => $this->clientSecret]);
        $response = $this->send('POST', '/oauth/token', ['Accept: application/json', 'Content-Type: application/x-www-form-urlencoded'], $form);
        $body = self::body($response);
        if ($response->status !== 200) {
            throw KohaError::fromResponse($response->status, $body, 'POST', '/oauth/token');
        }
        if (!is_array($body) || !is_string($body['access_token'] ?? null)) {
            throw $this->notKoha();
        }
        $lasts = is_numeric($body['expires_in'] ?? null) ? (int) $body['expires_in'] : 3600;
        $this->token = $body['access_token'];
        // A minute early, so that a slow request does not arrive after the token has ended.
        $this->tokenUntil = $asked + max($lasts - 60, 0);
    }

    /** @param list<string> $headers */
    private function send(string $method, string $address, array $headers, ?string $data): Response
    {
        $curl = $this->curl ??= curl_init();
        curl_reset($curl);
        $received = [];
        $options = [
            CURLOPT_URL => "$this->url/api/v1$address",
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => [...$headers, 'Expect:'],
        ] + $this->curlOptions + [
            CURLOPT_USERAGENT => 'koha-api-client-php',
            CURLOPT_TIMEOUT_MS => max(1, (int) ($this->timeout * 1000)),
            CURLOPT_NOSIGNAL => true,
            CURLOPT_ENCODING => '',
        ];
        if ($data !== null) {
            $options[CURLOPT_POSTFIELDS] = $data;
        }
        // Set last, so that nothing can change them. A redirect would send the key to an address nobody checked.
        $options[CURLOPT_RETURNTRANSFER] = true;
        $options[CURLOPT_FOLLOWLOCATION] = false;
        $options[CURLOPT_HEADERFUNCTION] = static function (\CurlHandle $handle, string $line) use (&$received): int {
            if (str_starts_with($line, 'HTTP/')) {
                $received = []; // the answer of a proxy, or "100 Continue", comes before the real one
            } elseif (str_contains($line, ':')) {
                [$name, $value] = explode(':', $line, 2);
                $received[strtolower(trim($name))] = trim($value);
            }

            return strlen($line);
        };
        curl_setopt_array($curl, $options);
        $content = curl_exec($curl);
        if (!is_string($content)) {
            throw $this->unreachable(curl_errno($curl), curl_error($curl));
        }
        /** @var array<string, string> $received */
        $response = new Response(curl_getinfo($curl, CURLINFO_RESPONSE_CODE), $received, $content);
        if ($response->status >= 300 && $response->status < 400) {
            throw new KohaError(
                "$this->url sends requests on to " . ($response->header('Location') ?? 'another address'),
                'Use the address your browser shows once Koha has opened.',
                $response->status,
            );
        }
        if ($response->status < 300 && str_starts_with($response->header('Content-Type') ?? '', 'text/html')) {
            throw $this->notKoha();
        }

        return $response;
    }

    private function unreachable(int $code, string $said): KohaError
    {
        return match ($code) {
            CURLE_OPERATION_TIMEDOUT => new KohaError("Koha did not answer in $this->timeout seconds.", 'Ask for fewer rows, or give a longer timeout.'),
            CURLE_COULDNT_RESOLVE_HOST => new KohaError('There is no server named ' . parse_url($this->url, PHP_URL_HOST) . '.', 'Check the address for a typing mistake.'),
            CURLE_SSL_PEER_CERTIFICATE => new KohaError("The HTTPS certificate of $this->url cannot be trusted: $said.", 'Correct the certificate, or name its authority with curlOptions: [CURLOPT_CAINFO => ...].'),
            CURLE_SSL_CONNECT_ERROR => new KohaError("No HTTPS at $this->url.", 'If this Koha has no certificate, start the address with http://'),
            default => new KohaError("Cannot reach $this->url: $said", 'Check the address and the port, and that Koha is running.'),
        };
    }

    private function notKoha(): KohaError
    {
        return new KohaError("$this->url answered, but not as Koha's API.", 'Use the address of the staff interface or the OPAC.');
    }

    /** `patrons`, `/patrons` and `/api/v1/patrons` are the same; another server's address is refused. */
    private static function cleanPath(string $path): string
    {
        if (str_contains($path, '://') || str_starts_with($path, '//')) {
            throw new KohaError("Give the path only, not a full address: $path", 'Example: /patrons/12');
        }
        $clean = (string) preg_replace('#^/?(?:api/v1/)?#', '', $path);
        // cURL would resolve dots before sending, and the request would reach another endpoint.
        if (preg_match('~(?:^|/)(?:\.|%2e){1,2}(?:[/?#]|$)|[\\\\#\s\x00-\x1f]~i', $clean) === 1) {
            throw new KohaError("This path cannot be used: $path", 'Example: /patrons/12');
        }

        return "/$clean";
    }

    /** @param array<string, mixed> $params */
    private static function query(array $params): string
    {
        $text = [];
        foreach ($params as $name => $value) {
            if ($value !== null) {
                $text[$name] = is_bool($value) ? ($value ? 'true' : 'false') : (is_scalar($value) ? (string) $value : self::encode($value));
            }
        }

        return http_build_query($text, '', '&', PHP_QUERY_RFC3986);
    }

    private static function encode(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }

    private static function body(Response $response): mixed
    {
        try {
            return str_starts_with($response->header('Content-Type') ?? '', 'application/json') ? $response->json() : null;
        } catch (\JsonException) {
            return null;
        }
    }
}
