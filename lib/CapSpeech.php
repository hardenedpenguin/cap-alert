<?php

declare(strict_types=1);

namespace CapAlert;

/**
 * Normalize CAP-style alert text for TTS (ported from SkywarnPlus-NG cap_speech).
 */
final class CapSpeech
{
    /**
     * Numeric unit abbreviations: pattern (unit token) => [singular, plural].
     * Expand only after a number (so "MI." / "you are in." are untouched);
     * singular only when the value is exactly 1.
     *
     * @var array<string, array{0: string, 1: string}>
     */
    private const NUMERIC_UNITS = [
        '/(?<![\d.,])(\d{1,3}(?:,\d{3})+(?:\.\d+)?|\d+(?:\.\d+)?|\.\d+)\s*nm\b/i' => ['nautical mile', 'nautical miles'],
        '/(?<![\d.,])(\d{1,3}(?:,\d{3})+(?:\.\d+)?|\d+(?:\.\d+)?|\.\d+)\s*ft\.(?!\w)/i' => ['foot', 'feet'],
        '/(?<![\d.,])(\d{1,3}(?:,\d{3})+(?:\.\d+)?|\d+(?:\.\d+)?|\.\d+)\s*in\.(?!\w)/i' => ['inch', 'inches'],
        '/(?<![\d.,])(\d{1,3}(?:,\d{3})+(?:\.\d+)?|\d+(?:\.\d+)?|\.\d+)\s*km\b/i' => ['kilometer', 'kilometers'],
        '/(?<![\d.,])(\d{1,3}(?:,\d{3})+(?:\.\d+)?|\d+(?:\.\d+)?|\.\d+)\s*mi\b/i' => ['mile', 'miles'],
        '/(?<![\d.,])(\d{1,3}(?:,\d{3})+(?:\.\d+)?|\d+(?:\.\d+)?|\.\d+)\s*hrs?\b/i' => ['hour', 'hours'],
        '/(?<![\d.,])(\d{1,3}(?:,\d{3})+(?:\.\d+)?|\d+(?:\.\d+)?|\.\d+)\s*min\b/i' => ['minute', 'minutes'],
        '/(?<![\d.,])(\d{1,3}(?:,\d{3})+(?:\.\d+)?|\d+(?:\.\d+)?|\.\d+)\s*sec\b/i' => ['second', 'seconds'],
    ];

    /**
     * Compound forms first (N/A before N), then units/punctuation, then compass.
     * Trailing (?!\w) matches after "." or "/" before whitespace (unlike \b).
     * Single-letter rules skip dotted identifiers (U.S., D.C.).
     * F/C expand only after a number (temperature context).
     *
     * @var array<string, string>
     */
    private const ABBREVIATIONS = [
        '/\bN\/A(?!\w)/i' => 'not available',
        '/\bmph\b/i' => 'miles per hour',
        '/\bknots\b/i' => 'nautical miles per hour',
        '/%/' => ' percent',
        '/\bw\/(?!\w)/i' => 'with',
        '/\be\.g\.(?!\w)/i' => 'for example',
        '/\bi\.e\.(?!\w)/i' => 'that is',
        '/\bUV\b/' => 'ultraviolet',
        '/\bNE\b/' => 'northeast',
        '/\bNW\b/' => 'northwest',
        '/\bSE\b/' => 'southeast',
        '/\bSW\b/' => 'southwest',
        // Lookbehind only: allow "Wind from N." while keeping U.S. intact.
        '/(?<!\.)\bN\b(?!\.\w)/' => 'north',
        '/(?<![.\'\x{2019}])\bS\b(?!\.\w)/u' => 'south',
        '/(?<!\.)\bE\b(?!\.\w)/' => 'east',
        '/(?<!\.)\bW\b(?!\.\w)/' => 'west',
        '/\b(\d+)\s*F\b/' => '$1 Fahrenheit',
        '/\b(\d+)\s*C\b/' => '$1 Celsius',
        '/&/' => ' and ',
        // Time zones before lowercase est. so "5 PM EST." is not "estimated".
        '/\bEDT\b/' => 'eastern daylight time',
        '/\bEST\b/' => 'eastern standard time',
        '/\bCST\b/' => 'central standard time',
        '/\bCDT\b/' => 'central daylight time',
        '/\bMST\b/' => 'mountain standard time',
        '/\bMDT\b/' => 'mountain daylight time',
        '/\bPST\b/' => 'pacific standard time',
        '/\bPDT\b/' => 'pacific daylight time',
        '/\bAKST\b/' => 'Alaska standard time',
        '/\bAKDT\b/' => 'Alaska daylight time',
        '/\bHST\b/' => 'Hawaii standard time',
        '/\bHDT\b/' => 'Hawaii daylight time',
        '/\best\.(?!\w)/' => 'estimated',
    ];

    public static function prepare(string $text, int $maxWords = 150): string
    {
        $description = preg_replace('/\s+/u', ' ', str_replace("\n", ' ', $text)) ?? $text;
        // Time first so 230PM stays intact; then split 60mph before abbrev expand.
        // Skip ordinals/decades (1st, 90s) while still splitting unit suffixes.
        $description = preg_replace('/(\b\d{1,2})(\d{2}\s*[AP]M\b)/i', '$1:$2', $description) ?? $description;
        $description = preg_replace('/(\d)\s+([AP]M\b)/i', '$1$2', $description) ?? $description;
        $description = preg_replace('/(\d)(?=[A-Za-z])(?!(?:st|nd|rd|th|s)\b)/i', '$1 ', $description) ?? $description;
        foreach (self::NUMERIC_UNITS as $pattern => [$singular, $plural]) {
            $description = preg_replace_callback(
                $pattern,
                static fn (array $m): string => $m[1] . ' ' . ((float) str_replace(',', '', $m[1]) === 1.0 ? $singular : $plural),
                $description
            ) ?? $description;
        }
        foreach (self::ABBREVIATIONS as $pattern => $full) {
            $description = preg_replace($pattern, $full, $description) ?? $description;
        }

        $description = str_replace('*', '', $description);
        $description = preg_replace('/\s{2,}/u', ' ', $description) ?? $description;
        $description = preg_replace('/\.\s*\.\s*\.\s*/', ' ', $description) ?? $description;
        // Space after sentence periods; leave decimals like 1.5 intact.
        $description = preg_replace('/\.(?!\d)\s*/', '. ', $description) ?? $description;
        $description = trim($description);

        $words = preg_split('/\s+/u', $description, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (count($words) > $maxWords) {
            $description = implode(' ', array_slice($words, 0, $maxWords));
        }

        return $description;
    }
}
