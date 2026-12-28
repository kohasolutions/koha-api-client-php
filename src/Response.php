<?php

declare(strict_types=1);

namespace KohaSolutions\ApiClient;

/** The answer to one request, as it came. */
final class Response
{
    /** @param array<string, string> $headers Names in small letters. */
    public function __construct(
        public readonly int $status,
        public readonly array $headers,
        public readonly string $content,
    ) {
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    /** The JSON content, objects as arrays with their field names; null when the answer is empty. */
    public function json(): mixed
    {
        return trim($this->content) === '' ? null : json_decode($this->content, true, 512, JSON_THROW_ON_ERROR);
    }
}
