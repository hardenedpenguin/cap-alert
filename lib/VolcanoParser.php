<?php

declare(strict_types=1);

namespace CapAlert;

/**
 * Parse USGS volcano notices (VONA) from the HANS API.
 *
 * Coordinates come from the "PSN:" line in the notice HTML (pseudo-navy format,
 * e.g. N1925 = 19 deg 25 min) or from catalog lat/lon fields when present.
 */
final class VolcanoParser
{
    private const PSN_RE = '/PSN:\s*([NS])\s*(\d+(?:\.\d+)?)\s+([EW])\s*(\d+(?:\.\d+)?)/i';

    /** @var array<string, int> */
    private const COLOR_RANK = [
        'unassigned' => -1,
        'green' => 0,
        'yellow' => 1,
        'orange' => 2,
        'red' => 3,
    ];

    public static function colorRank(string $color): int
    {
        return self::COLOR_RANK[strtolower(trim($color))] ?? -1;
    }

    /**
     * @return list<array{
     *   vnum: string,
     *   name: string,
     *   color_code: string,
     *   observatory: string,
     *   notice_type: string,
     *   notice_issued: string,
     *   announcement_key: string,
     *   lat: ?float,
     *   lon: ?float,
     *   distance_miles: ?int,
     *   issued: ?int,
     *   tts_text: string
     * }>
     */
    public static function parseCollection(string $json, float $originLat, float $originLon): array
    {
        $data = json_decode($json, true);
        if (!is_array($data)) {
            return [];
        }

        $notices = [];
        $seen = [];
        foreach ($data as $item) {
            if (!is_array($item)) {
                continue;
            }
            $parsed = self::parseNotice($item, $originLat, $originLon);
            if ($parsed === null || isset($seen[$parsed['announcement_key']])) {
                continue;
            }
            $seen[$parsed['announcement_key']] = true;
            $notices[] = $parsed;
        }

        usort($notices, static fn(array $a, array $b): int => ($b['issued'] ?? 0) <=> ($a['issued'] ?? 0));

        return $notices;
    }

    /** @param array<string, mixed> $item @return array<string, mixed>|null */
    public static function parseNotice(array $item, float $originLat, float $originLon): ?array
    {
        $vnum = trim((string) ($item['vnum'] ?? ''));
        if ($vnum === '') {
            return null;
        }

        $name = trim((string) ($item['vName'] ?? $item['volcano_name'] ?? 'Unknown volcano'));
        $colorCode = trim((string) ($item['colorCode'] ?? $item['color_code'] ?? 'unassigned'));
        $observatory = trim((string) ($item['obs'] ?? $item['observatory'] ?? ''));
        $noticeType = trim((string) ($item['noticeType'] ?? $item['notice_type'] ?? ''));
        $noticeId = trim((string) ($item['noticeId'] ?? $item['notice_id'] ?? ''));
        $sentUtc = (string) ($item['sentUtc'] ?? $item['sent_utc'] ?? '');
        $noticeIssued = trim((string) ($item['noticeIssued'] ?? $item['notice_issued'] ?? $noticeId));
        $noticeHtml = (string) ($item['noticeHtml'] ?? $item['notice_html'] ?? '');

        $coords = self::extractPseudoCoords($noticeHtml) ?? self::catalogCoords($item);
        $lat = $coords[0] ?? null;
        $lon = $coords[1] ?? null;
        $distance = null;
        if ($lat !== null && $lon !== null) {
            $distance = GeoMath::haversineMiles($originLat, $originLon, $lat, $lon);
        }

        $issued = self::parseIssued($sentUtc) ?? self::parseIssued($noticeIssued);

        return [
            'vnum' => $vnum,
            'name' => $name !== '' ? $name : 'Unknown volcano',
            'color_code' => $colorCode !== '' ? $colorCode : 'unassigned',
            'observatory' => $observatory,
            'notice_type' => $noticeType,
            'notice_issued' => $noticeIssued,
            'announcement_key' => self::announcementKey($vnum, $noticeId, $noticeIssued, $noticeType, $noticeHtml),
            'lat' => $lat,
            'lon' => $lon,
            'distance_miles' => $distance,
            'issued' => $issued,
            'tts_text' => self::buildTts($name, $colorCode, $noticeType),
        ];
    }

    /**
     * Keep only the newest notice per volcano (breaking ties by color severity).
     *
     * @param list<array<string, mixed>> $notices
     * @return list<array<string, mixed>>
     */
    public static function latestPerVolcano(array $notices): array
    {
        $latest = [];
        foreach ($notices as $notice) {
            $vnum = (string) $notice['vnum'];
            if (!isset($latest[$vnum])) {
                $latest[$vnum] = $notice;
                continue;
            }
            $existing = $latest[$vnum];
            $noticeIssued = (int) ($notice['issued'] ?? 0);
            $existingIssued = (int) ($existing['issued'] ?? 0);
            if ($noticeIssued > $existingIssued) {
                $latest[$vnum] = $notice;
            } elseif ($noticeIssued === $existingIssued
                && self::colorRank((string) $notice['color_code']) > self::colorRank((string) $existing['color_code'])) {
                $latest[$vnum] = $notice;
            }
        }

        $result = array_values($latest);
        usort($result, static fn(array $a, array $b): int => ($b['issued'] ?? 0) <=> ($a['issued'] ?? 0));

        return $result;
    }

    /** @param array<string, mixed> $notice */
    public static function ttsText(array $notice): string
    {
        return self::buildTts(
            (string) $notice['name'],
            (string) $notice['color_code'],
            (string) $notice['notice_type']
        );
    }

    /** @return array{0: float, 1: float}|null */
    private static function extractPseudoCoords(string $text): ?array
    {
        if (!preg_match(self::PSN_RE, $text, $m)) {
            return null;
        }

        return [
            self::parsePseudoCoord($m[1], $m[2]),
            self::parsePseudoCoord($m[3], $m[4]),
        ];
    }

    private static function parsePseudoCoord(string $hemisphere, string $value): float
    {
        $raw = trim($value);
        if ($raw === '') {
            return 0.0;
        }

        $fval = (float) $raw;
        $valInt = (int) round($fval);
        if ($valInt < 100) {
            $decimal = $fval;
        } else {
            $wholeDeg = intdiv($valInt, 100);
            $minutes = $valInt % 100;
            $decimal = $wholeDeg + $minutes / 60.0;
        }

        if (in_array(strtoupper($hemisphere), ['S', 'W'], true)) {
            $decimal = -$decimal;
        }

        return $decimal;
    }

    /** @param array<string, mixed> $item @return array{0: float, 1: float}|null */
    private static function catalogCoords(array $item): ?array
    {
        foreach ([['lat', 'lon'], ['latitude', 'longitude'], ['vLat', 'vLon'], ['volcanoLat', 'volcanoLon']] as $pair) {
            [$latKey, $lonKey] = $pair;
            if (!isset($item[$latKey], $item[$lonKey])) {
                continue;
            }
            if (!is_numeric($item[$latKey]) || !is_numeric($item[$lonKey])) {
                continue;
            }

            return [(float) $item[$latKey], (float) $item[$lonKey]];
        }

        return null;
    }

    private static function parseIssued(string $value): ?int
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        if (str_ends_with($value, 'Z')) {
            $value = substr($value, 0, -1) . '+00:00';
        }
        $time = strtotime($value);

        return $time === false ? null : $time;
    }

    private static function announcementKey(
        string $vnum,
        string $noticeId,
        string $noticeIssued,
        string $noticeType,
        string $noticeHtml
    ): string {
        if ($noticeId !== '') {
            return $noticeId;
        }
        $issuedPart = $noticeIssued !== '' ? $noticeIssued : 'unknown';
        $digest = substr(hash('sha256', $noticeHtml), 0, 12);

        return "$vnum:$issuedPart:$noticeType:$digest";
    }

    private static function buildTts(string $name, string $colorCode, string $noticeType): string
    {
        $safeName = GeoMath::sanitizeForTts($name);
        if ($safeName === '') {
            $safeName = 'unknown location';
        }
        $parts = ['Volcano notice for ' . $safeName . '.'];
        $color = GeoMath::sanitizeForTts($colorCode);
        if ($color !== '') {
            $parts[] = 'Aviation color code ' . $color . '.';
        }
        $type = GeoMath::sanitizeForTts($noticeType);
        if ($type !== '') {
            $parts[] = 'Notice type ' . $type . '.';
        }

        return implode(' ', $parts);
    }
}
