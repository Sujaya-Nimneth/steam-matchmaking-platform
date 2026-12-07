<?php
declare(strict_types=1);

/**
 * Domain vocabulary shared by the API endpoints and the rendered SPA, so the
 * playstyle list can never drift between validation, filtering and markup.
 */

const PLAYSTYLES = ['Chill', 'Competitive', 'Tryhard', 'Toxic-Free'];

/** Human-friendly labels used by the setup and filter selects. */
const PLAYSTYLE_LABELS = [
    'Chill' => 'Chill / Casual',
    'Competitive' => 'Competitive / Ranked',
    'Tryhard' => 'Tryhard',
    'Toxic-Free' => 'Toxic-Free',
];

/** Order two Steam IDs deterministically using byte-wise string comparison. */
function canonical_pair(string $a, string $b): array
{
    return strcmp($a, $b) <= 0 ? [$a, $b] : [$b, $a];
}

/**
 * Trim, title-case, deduplicate, and cap a list of spoken languages so
 * filter options and SQL-side lookups match regardless of input casing.
 *
 * @param string[] $languages
 * @return string[]
 */
function normalize_languages(array $languages): array
{
    $seen = [];
    foreach ($languages as $language) {
        $trimmed = trim($language);
        if ($trimmed === '' || mb_strlen($trimmed, 'UTF-8') > 32) {
            continue;
        }
        $normalized = mb_convert_case($trimmed, MB_CASE_TITLE, 'UTF-8');
        $seen[$normalized] = true;
        if (count($seen) >= 10) {
            break;
        }
    }
    return array_keys($seen);
}
