<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Arabic-aware partial name search.
 *
 * A teacher types what they hear or see — «محمد», «محمّد», «اماني» or
 * «أماني». All of these must find the same stored row. The rules here are
 * deliberately conservative: they only fold characters Arabic readers treat as
 * the same letter and drop diacritics/tatweel, so «سعد» never matches «سعيد».
 *
 * The normalisation is expressed with nested REPLACE() calls so the exact same
 * SQL runs on PostgreSQL (production) and SQLite (the test suite) — no
 * driver-specific function (unaccent, translate, regexp_replace) is required.
 */
final class ArabicSearch
{
    /**
     * Diacritics (tashkeel), the dagger alef and tatweel: purely decorative,
     * never part of a name's identity.
     */
    private const DIACRITICS = ['َ', 'ً', 'ُ', 'ٌ', 'ِ', 'ٍ', 'ّ', 'ْ', 'ٰ', 'ٱ', 'ـ'];

    /** Letter variants Arabic treats as the same letter when searching. */
    private const LETTERS = ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ى' => 'ي', 'ئ' => 'ي', 'ؤ' => 'و', 'ة' => 'ه'];

    /** Longest term we will ever build a pattern from. */
    private const MAX_TERM = 120;

    /** Normalise a PHP string exactly the way {@see normalizedColumn()} does. */
    public static function normalize(?string $value): string
    {
        if ($value === null) {
            return '';
        }

        $value = str_replace(array_keys(self::LETTERS), array_values(self::LETTERS), $value);
        $value = str_replace(self::DIACRITICS, '', $value);
        $value = mb_strtolower(trim($value), 'UTF-8');

        return preg_replace('/\s+/u', ' ', $value) ?? $value;
    }

    /** SQL-side normaliser for a column (or dotted table.column). */
    public static function normalizedColumn(string $column): string
    {
        $expr = $column;

        foreach (self::DIACRITICS as $mark) {
            $expr = "REPLACE({$expr}, '{$mark}', '')";
        }

        foreach (self::LETTERS as $from => $to) {
            $expr = "REPLACE({$expr}, '{$from}', '{$to}')";
        }

        return "LOWER({$expr})";
    }

    /** Escape LIKE wildcards so a literal % or _ in the term is not a pattern. */
    public static function escapeLike(string $term): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term);
    }

    /**
     * Constrain a query with a partial, normalised match against one or more
     * columns. A blank term is a no-op so callers can pass user input blindly.
     */
    public static function applyTo(Builder $query, array|string $columns, ?string $term): Builder
    {
        $term = mb_substr(self::normalize($term), 0, self::MAX_TERM);

        if ($term === '') {
            return $query;
        }

        $pattern = '%'.self::escapeLike($term).'%';

        return $query->where(function (Builder $q) use ($columns, $pattern) {
            foreach ((array) $columns as $column) {
                $q->orWhereRaw(self::normalizedColumn($column)." LIKE ? ESCAPE '\\'", [$pattern]);
            }
        });
    }

    /** True when the driver supports `ilike` (Postgres). Kept for parity with other services. */
    public static function likeOperator(): string
    {
        return DB::connection()->getDriverName() === 'pgsql' ? 'ilike' : 'like';
    }
}
