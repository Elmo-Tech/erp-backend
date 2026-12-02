<?php

namespace App\Modules\Agent\Support;

use Normalizer;

/**
 * Normalized equality and typo suggestions are distinct: a distance is never identity evidence.
 */
final class ArabicNameMatcher
{
    private const MAX_QUERY_LENGTH = 256;

    private const MAX_CANDIDATE_LENGTH = 4096;

    public static function normalizeArabic(string $value): string
    {
        if (class_exists(Normalizer::class)) {
            $normalized = Normalizer::normalize($value, Normalizer::FORM_KC);
            if ($normalized !== false) {
                $value = $normalized;
            }
        }

        // Preserve these letters even when intl is unavailable and hamza is decomposed.
        $value = strtr($value, ["و\u{0654}" => 'ؤ', "ي\u{0654}" => 'ئ']);
        $value = preg_replace('/[\x{0610}-\x{061A}\x{0640}\x{064B}-\x{065F}\x{0670}\x{06D6}-\x{06DC}\x{06DF}-\x{06E4}\x{06E7}-\x{06E8}\x{06EA}-\x{06ED}\x{0897}-\x{089F}\x{08CA}-\x{08E1}\x{08E3}-\x{08FF}\x{10EFC}-\x{10EFF}]/u', '', $value) ?? $value;
        $value = strtr($value, ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا']);
        $value = preg_replace('/[\p{Z}\s]+/u', ' ', $value) ?? $value;

        return mb_strtolower(trim($value), 'UTF-8');
    }

    /**
     * Return the smallest eligible code-point distance, or abstain with null.
     * Windows preserve query coverage; matching just a shared query word is insufficient.
     * Oversized inputs abstain to bound work on untrusted search text.
     */
    public static function suggestionDistance(string $query, string $candidate): ?int
    {
        if (strlen($query) > self::MAX_QUERY_LENGTH * 4 || strlen($candidate) > self::MAX_CANDIDATE_LENGTH * 4) {
            return null;
        }

        $query = self::normalizeArabic($query);
        $candidate = self::normalizeArabic($candidate);
        $queryLength = mb_strlen($query, 'UTF-8');
        $candidateLength = mb_strlen($candidate, 'UTF-8');

        if ($queryLength < 3 || $queryLength > self::MAX_QUERY_LENGTH || $candidateLength > self::MAX_CANDIDATE_LENGTH
            || preg_match_all('/\p{L}/u', $query) < 3 || $candidate === '') {
            return null;
        }

        $limit = $queryLength <= 7 ? 1 : ($queryLength <= 14 ? 2 : 3);
        $queryCharacters = mb_str_split($query, 1, 'UTF-8');
        $queryWords = explode(' ', $query);
        $words = explode(' ', $candidate);
        $queryWordCount = count($queryWords);
        $wordCount = count($words);
        $best = self::windowDistance($queryCharacters, $queryWords, $candidate, $limit);

        if ($best === 0) {
            return 0;
        }

        // Prefix lengths discard impossible windows before copying or splitting their text.
        $seen = [$candidate => true];
        $prefixLengths = [0];
        foreach ($words as $word) {
            $prefixLengths[] = $prefixLengths[count($prefixLengths) - 1] + mb_strlen($word, 'UTF-8');
        }

        for ($size = max(1, $queryWordCount - 1); $size <= min($wordCount, $queryWordCount + 1); $size++) {
            for ($start = 0; $start + $size <= $wordCount; $start++) {
                $length = $prefixLengths[$start + $size] - $prefixLengths[$start] + $size - 1;
                $cutoff = $best === null ? $limit : $best - 1;
                if (abs($length - $queryLength) > $cutoff || ($start === 0 && $size === $wordCount)) {
                    continue;
                }

                $window = implode(' ', array_slice($words, $start, $size));
                if (isset($seen[$window])) {
                    continue;
                }
                $seen[$window] = true;
                $distance = self::windowDistance($queryCharacters, $queryWords, $window, $cutoff);
                if ($distance !== null) {
                    $best = $distance;
                    if ($best === 0) {
                        return 0;
                    }
                }
            }
        }

        return $best;
    }

    private static function windowDistance(array $queryCharacters, array $queryWords, string $window, int $limit): ?int
    {
        if (count($queryWords) > 1 && in_array($window, $queryWords, true)) {
            return null;
        }

        if (abs(count($queryCharacters) - mb_strlen($window, 'UTF-8')) > $limit) {
            return null;
        }

        $distance = self::boundedDistance($queryCharacters, mb_str_split($window, 1, 'UTF-8'), $limit);
        if ($distance === null || $distance === 0) {
            return $distance;
        }

        $windowWords = explode(' ', $window);
        if (count($queryWords) > 1 && count($queryWords) === count($windowWords)) {
            // A long shared first name must not subsidize an unrelated short surname.
            foreach ($queryWords as $index => $word) {
                $length = mb_strlen($word, 'UTF-8');
                $wordLimit = $length < 3 ? 0 : ($length <= 7 ? 1 : ($length <= 14 ? 2 : 3));
                $other = $windowWords[$index];
                if (abs($length - mb_strlen($other, 'UTF-8')) > $wordLimit
                    || self::boundedDistance(mb_str_split($word, 1, 'UTF-8'), mb_str_split($other, 1, 'UTF-8'), $wordLimit) === null) {
                    return null;
                }
            }
        }

        return $distance;
    }

    /** Levenshtein over Unicode code points, using only a narrow diagonal band. */
    private static function boundedDistance(array $query, array $candidate, int $limit): ?int
    {
        $queryLength = count($query);
        $candidateLength = count($candidate);
        $infinity = $limit + 1;
        $previous = range(0, min($candidateLength, $limit));

        for ($i = 1; $i <= $queryLength; $i++) {
            $current = [];
            if ($i <= $limit) {
                $current[0] = $i;
            }
            $minimum = $current[0] ?? $infinity;

            for ($j = max(1, $i - $limit); $j <= min($candidateLength, $i + $limit); $j++) {
                $current[$j] = min(
                    ($previous[$j] ?? $infinity) + 1,
                    ($current[$j - 1] ?? $infinity) + 1,
                    ($previous[$j - 1] ?? $infinity) + ($query[$i - 1] === $candidate[$j - 1] ? 0 : 1),
                );
                $minimum = min($minimum, $current[$j]);
            }

            if ($minimum > $limit) {
                return null;
            }
            $previous = $current;
        }

        $distance = $previous[$candidateLength] ?? $infinity;

        return $distance <= $limit ? $distance : null;
    }
}
