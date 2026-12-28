<?php

declare(strict_types=1);

namespace KohaSolutions\ApiClient;

/** Matches a part of the value instead of the whole of it: `list(['title' => new Contains('history')])`. */
final class Contains implements \JsonSerializable
{
    public function __construct(public readonly string $text)
    {
    }

    /** @return array{'-like': string} */
    public function jsonSerialize(): array
    {
        return ['-like' => '%' . addcslashes($this->text, '\\%_') . '%'];
    }
}
