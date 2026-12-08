<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;

/**
 * Turns a search box value into a query on the events table.
 *
 * Supported input:
 *   type=invoice.paid                  one field (dots walk into nested objects)
 *   data.object.id=cus_1 live=true     several fields, all must match
 *   name="John Smith"                  quotes keep spaces; "100" forces a string
 *   {"data":{"status":"failed"}}       a raw JSON fragment
 *   evt_123                            plain text: idempotency key or event ID
 *
 * Field searches use PostgreSQL's jsonb containment operator (@>), which the
 * GIN (jsonb_path_ops) index on events.payload accelerates.
 */
final class PayloadSearch
{
    private const MAX_FIELDS = 5;

    public static function apply(Builder $query, string $term): Builder
    {
        $term = trim($term);

        if ($term === '') {
            return $query;
        }

        // Plain text (no "=" and not JSON): exact idempotency key or event ID
        if ($term[0] !== '{' && ! str_contains($term, '=')) {
            return $query->where(function (Builder $q) use ($term) {
                $q->where('events.idempotency_key', $term)
                    ->orWhere('events.id', strtolower($term));
            });
        }

        $clauses = self::clauses($term);

        return $query->where(function (Builder $all) use ($clauses) {
            foreach ($clauses as $candidates) {
                $all->where(function (Builder $any) use ($candidates) {
                    foreach ($candidates as $json) {
                        $any->orWhereRaw('events.payload @> ?::jsonb', [$json]);
                    }
                });
            }
        });
    }

    /**
     * Clauses are ANDed together; the JSON candidates inside one clause are ORed
     * (for example the string "100" and the number 100).
     *
     * @return list<list<string>>
     */
    public static function clauses(string $term): array
    {
        $term = trim($term);

        if ($term[0] === '{') {
            $decoded = json_validate($term) ? json_decode($term) : null;

            if (! $decoded instanceof \stdClass || (array) $decoded === []) {
                throw new InvalidArgumentException('That is not a valid JSON object. Example: {"data":{"id":"cus_1"}}');
            }

            return [[$term]];
        }

        // Tokens are separated by spaces, except inside double quotes
        preg_match_all('/(?:"[^"]*"|\S)+/', $term, $matches);
        $tokens = $matches[0];

        if (count($tokens) > self::MAX_FIELDS) {
            throw new InvalidArgumentException('Search up to ' . self::MAX_FIELDS . ' fields at a time.');
        }

        $clauses = [];

        foreach ($tokens as $token) {
            if (! str_contains($token, '=')) {
                throw new InvalidArgumentException("Expected key=value, but got “{$token}”.");
            }

            [$path, $raw] = explode('=', $token, 2);
            $segments = explode('.', trim($path));

            if ($raw === '' || in_array('', $segments, true)) {
                throw new InvalidArgumentException("Expected key=value, but got “{$token}”.");
            }

            $clauses[] = array_values(array_unique(array_map(
                fn (mixed $value) => json_encode(self::nest($segments, $value)),
                self::valueCandidates($raw),
            )));
        }

        return $clauses;
    }

    /** @return list<mixed> */
    private static function valueCandidates(string $raw): array
    {
        // "quoted" values are always strings
        if (strlen($raw) >= 2 && $raw[0] === '"' && str_ends_with($raw, '"')) {
            return [substr($raw, 1, -1)];
        }

        $candidates = [$raw];

        if (preg_match('/^-?(0|[1-9]\d*)(\.\d+)?$/', $raw) === 1) {
            $candidates[] = $raw + 0;          // 100 also matches the number 100
        } elseif ($raw === 'true' || $raw === 'false') {
            $candidates[] = $raw === 'true';
        } elseif ($raw === 'null') {
            $candidates[] = null;
        }

        return $candidates;
    }

    /** @param list<string> $segments */
    private static function nest(array $segments, mixed $value): array
    {
        foreach (array_reverse($segments) as $segment) {
            $value = [$segment => $value];
        }

        return $value;
    }
}
