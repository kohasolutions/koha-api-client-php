<?php

declare(strict_types=1);

namespace KohaSolutions\ApiClient;

/**
 * A list of records in Koha, such as `$koha->patrons`.
 *
 * @template Row of array<string, mixed>
 */
final class Collection
{
    /** @internal */
    public function __construct(
        private readonly Koha $koha,
        private readonly string $path,
        private readonly string $key,
    ) {
    }

    /**
     * One record. Throws a `KohaError` with status 404 when it is not there.
     *
     * @param string $embed Related records Koha should add, such as `library,extended_attributes`.
     * @return Row
     */
    public function get(int|string $id, string $embed = ''): array
    {
        $record = $this->koha->get("$this->path/" . rawurlencode((string) $id), embed: $embed);
        if (!is_array($record)) {
            throw new KohaError("$this->path/$id does not give a record.");
        }

        /** @var Row $record */
        return $record;
    }

    /**
     * The first record that matches, or null: `$koha->patrons->find(['cardnumber' => '23529000318858'])`.
     *
     * @param array<string, mixed> $fields
     * @param array<array-key, mixed> $q
     * @return Row|null
     */
    public function find(array $fields, array $q = [], string $embed = ''): ?array
    {
        foreach ($this->list($fields, q: $q, limit: 1, embed: $embed) as $row) {
            return $row;
        }

        return null;
    }

    /**
     * Every record, or those that match every field given: `list()`, `list(['surname' => 'Khan'])`,
     * `list(['title' => new Contains('history')])`. The next page is fetched when `foreach` gets there.
     *
     * @param array<string, mixed> $fields A field of an embedded record is written `library.name`.
     * @param array<array-key, mixed> $q Any query Koha's API understands: `['due_date' => ['<' => '2027-01-01T00:00:00Z']]`.
     * @param int|null $limit Stop after this many rows.
     * @param string $orderBy Such as `+surname,-patron_id`. Without it, the record's own number, so that no row is repeated or missed.
     * @return \Generator<int, Row, mixed, void>
     */
    public function list(array $fields = [], array $q = [], ?int $limit = null, string $orderBy = '', string $embed = ''): \Generator
    {
        if ($limit !== null && $limit < 1) {
            return;
        }
        // With an embedded record, Koha cannot tell whose library_id is meant and fails: "me." names the main record.
        $own = $embed === '' ? '' : 'me.';
        $query = [];
        foreach ($fields as $name => $value) {
            $query[str_contains($name, '.') ? $name : $own . $name] = $value;
        }
        $both = array_values(array_filter([$q, $query]));
        $params = [
            '_per_page' => min($limit ?? Koha::PAGE_SIZE, Koha::PAGE_SIZE),
            '_order_by' => $orderBy === '' ? "+$this->key" : $orderBy,
            'q' => count($both) > 1 ? ['-and' => $both] : ($both[0] ?? null),
        ];
        $count = 0;
        foreach ($this->koha->pages($this->path, $params, $embed) as $row) {
            /** @var Row $row */
            yield $count => $row;
            if (++$count === $limit) {
                return;
            }
        }
    }
}
