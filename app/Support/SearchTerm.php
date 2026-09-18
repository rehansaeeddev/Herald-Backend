<?php

namespace App\Support;

/**
 * Shared search-term rule for every list search (Inbox, Contacts, Templates …).
 *
 * A search shorter than the minimum must fall back to the normal unfiltered
 * first page, never a full-table `%term%` LIKE scan. The frontend enforces the
 * same minimum for UX; this server rule protects the database from anything
 * else that calls the API.
 */
class SearchTerm
{
    /** Minimum characters before a search actually runs. */
    public const MIN_LENGTH = 3;

    /** The trimmed term when it's long enough to search, else null. */
    public static function usable(?string $term): ?string
    {
        $trimmed = trim((string) $term);

        return mb_strlen($trimmed) >= self::MIN_LENGTH ? $trimmed : null;
    }
}
