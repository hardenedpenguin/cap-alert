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
            $parsed = self::parseItem($item);
            if ($parsed === null || isset($seen[$parsed['announcement_key']])) {
                continue;
            }
            $seen[$parsed['announcement_key']] = true;
            $alerts[] = $parsed;
        }

        usort($alerts, static fn(array $a, array $b): int => $b['issued'] <=> $a['issued']);

        return $alerts;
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
        $title = trim((string) ($item['title'] ?? ''));
        if ($title === '') {
            $title = self::extractTitle($message);
        }

        $combined = $title . ' ' . $message;
        $tts = self::buildTts($title, $message);
        if ($tts === '') {
            return null;
        }

        return [
            'product_id' => $productId,
            'title' => $title,
            'message' => $message,
            'message_type' => self::resolveMessageType($productId, $message),
            'geomagnetic_scale' => self::extractScale('/\bG(\d)\b/i', $combined),
            'radio_blackout_scale' => self::extractScale('/\bR(\d)\b/i', $combined),
            'solar_radiation_scale' => self::extractScale('/\bS(\d)\b/i', $combined),
            'announcement_key' => $productId . ':' . $issueDatetime,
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
