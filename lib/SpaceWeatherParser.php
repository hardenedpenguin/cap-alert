<?php

declare(strict_types=1);

namespace CapAlert;

/**
 * Parse NOAA SWPC space weather alerts from products/alerts.json.
 *
 * The feed is a JSON array of objects with product_id, issue_datetime and a
 * free-text message. Message type (watch/warning/alert/summary) and the G/R/S
 * scales are derived from the message body.
 */
final class SpaceWeatherParser
{
    private const MESSAGE_TYPE_RE = '/^(?:EXTENDED\s+)?(WATCH|WARNING|ALERT|SUMMARY)\s*:/i';

    /**
     * @return list<array{
     *   product_id: string,
     *   title: string,
     *   message: string,
     *   message_type: string,
     *   geomagnetic_scale: int,
     *   radio_blackout_scale: int,
     *   solar_radiation_scale: int,
     *   announcement_key: string,
     *   issued: int,
     *   tts_text: string
     * }>
     */
    public static function parseCollection(string $json): array
    {
        $data = json_decode($json, true);
        if (!is_array($data)) {
            return [];
        }

        $alerts = [];
        $seen = [];
        foreach ($data as $item) {
            if (!is_array($item)) {
                continue;
            }
            $parsed = array_is_list($item) ? self::parseRow($item) : self::parseItem($item);
            if ($parsed === null || isset($seen[$parsed['announcement_key']])) {
                continue;
            }
            $seen[$parsed['announcement_key']] = true;
            $alerts[] = $parsed;
        }

        usort($alerts, static fn(array $a, array $b): int => $b['issued'] <=> $a['issued']);

        return $alerts;
    }

    /**
     * Legacy SWPC rows: [product_id, date, time, title, message].
     *
     * @param list<mixed> $row
     * @return array<string, mixed>|null
     */
    public static function parseRow(array $row): ?array
    {
        if (count($row) < 5) {
            return null;
        }

        $productId = trim((string) ($row[0] ?? ''));
        $date = trim((string) ($row[1] ?? ''));
        $time = trim((string) ($row[2] ?? ''));
        $title = trim((string) ($row[3] ?? ''));
        $message = trim((string) ($row[4] ?? ''));
        if ($productId === '' || $message === '') {
            return null;
        }

        $issueDatetime = trim($date . ($time !== '' ? ' ' . $time : ''));

        return self::buildParsed(
            $productId,
            $title,
            $message,
            $date,
            $time,
            $productId . ':' . $issueDatetime
        );
    }

    /** @param array<string, mixed> $item @return array<string, mixed>|null */
    public static function parseItem(array $item): ?array
    {
        $productId = trim((string) ($item['product_id'] ?? ''));
        $message = trim((string) ($item['message'] ?? ''));
        if ($productId === '' || $message === '') {
            return null;
        }

        $issueDatetime = trim((string) ($item['issue_datetime'] ?? ''));
        $date = $issueDatetime;
        $time = '';
        if (str_contains($issueDatetime, ' ')) {
            [$date, $time] = explode(' ', $issueDatetime, 2);
        }
        $title = trim((string) ($item['title'] ?? ''));

        return self::buildParsed(
            $productId,
            $title,
            $message,
            $date,
            $time,
            $productId . ':' . $issueDatetime
        );
    }

    /** @return array<string, mixed>|null */
    private static function buildParsed(
        string $productId,
        string $title,
        string $message,
        string $date,
        string $time,
        string $announcementKey
    ): ?array {
        $title = trim($title);
        $message = trim($message);
        if ($title === '') {
            $title = self::extractTitle($message);
        }

        $combined = $title . ' ' . $message;
        $tts = self::buildTts($title, $message);
        if ($tts === '') {
            return null;
        }

        $issueDatetime = trim($date . ($time !== '' ? ' ' . $time : ''));

        return [
            'product_id' => $productId,
            'title' => $title,
            'message' => $message,
            'message_type' => self::resolveMessageType($productId, $message),
            'geomagnetic_scale' => self::extractScale('/\bG(\d)\b/i', $combined),
            'radio_blackout_scale' => self::extractScale('/\bR(\d)\b/i', $combined),
            'solar_radiation_scale' => self::extractScale('/\bS(\d)\b/i', $combined),
            'announcement_key' => $announcementKey,
            'issued' => self::parseIssued($issueDatetime),
            'tts_text' => $tts,
        ];
    }

    private static function resolveMessageType(string $productId, string $message): string
    {
        foreach (preg_split('/\r\n|\r|\n/', $message) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if (preg_match(self::MESSAGE_TYPE_RE, $line, $m)) {
                return strtolower($m[1]);
            }
        }

        $code = strtoupper($productId);
        if (str_starts_with($code, 'SUM')) {
            return 'summary';
        }
        if (str_starts_with($code, 'WAT')) {
            return 'watch';
        }
        if (str_starts_with($code, 'WAR')) {
            return 'warning';
        }
        if (str_starts_with($code, 'ALT')) {
            return 'alert';
        }

        return 'other';
    }

    private static function extractTitle(string $message): string
    {
        foreach (preg_split('/\r\n|\r|\n/', $message) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if (str_starts_with($line, 'Space Weather Message Code:')
                || str_starts_with($line, 'Serial Number:')
                || str_starts_with($line, 'Issue Time:')) {
                continue;
            }
            if (preg_match(self::MESSAGE_TYPE_RE, $line)) {
                return $line;
            }
        }

        return '';
    }

    private static function extractScale(string $pattern, string $text): int
    {
        if (preg_match($pattern, $text, $m)) {
            return (int) $m[1];
        }

        return 0;
    }

    private static function parseIssued(string $issueDatetime): int
    {
        if ($issueDatetime === '') {
            return time();
        }
        $time = strtotime($issueDatetime . ' UTC');
        if ($time === false) {
            $time = strtotime($issueDatetime);
        }

        return $time === false ? time() : $time;
    }

    private static function buildTts(string $title, string $message): string
    {
        $cleanTitle = GeoMath::sanitizeForTts($title, 240);
        $cleanMessage = GeoMath::sanitizeForTts($message, 240);
        if ($cleanTitle !== '' && $cleanMessage !== '') {
            return trim($cleanTitle . '. ' . $cleanMessage);
        }

        return $cleanTitle !== '' ? $cleanTitle : $cleanMessage;
    }
}
