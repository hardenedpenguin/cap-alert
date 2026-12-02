<?php

declare(strict_types=1);

namespace CapAlert;

final class CycloneMonitor
{
    private const BASIN_FEEDS = ['/gis-at.xml', '/gis-ep.xml', '/gis-cp.xml'];

    /** @var array<string, int> */
    private const TZ_OFFSETS = [
        'AST' => -4,
        'ADT' => -3,
        'EDT' => -4,
        'EST' => -5,
        'CDT' => -5,
        'CST' => -6,
        'MDT' => -6,
        'MST' => -7,
        'PDT' => -7,
        'PST' => -8,
    ];

    public function __construct(
        private readonly Config $config,
        private readonly HttpClient $http,
        private readonly Logger $logger,
        private readonly TtsEngine $tts,
        private readonly SoundSequencer $sequencer,
        private readonly PlaybackQueue $queue,
        private readonly PushoverClient $pushover,
    ) {
    }

    public function run(bool $scheduled, bool $mute): void
    {
        if ($this->config->get('cyclone.enabled') !== true) {
            $this->logger->line('Cyclone monitoring disabled');
            return;
        }

        $cacheFile = $this->config->path('cyclone_cache');
        $this->refreshCache($cacheFile, $scheduled);

        $storms = $this->loadStorms($cacheFile);
        if ($storms === []) {
            $this->logger->line('No cyclone data');
            return;
        }

        $active = $this->filterActive($storms);
        if ($this->config->get('cyclone.hurricanes_only') === true) {
            $active = array_values(array_filter($active, fn(array $s): bool => str_contains(strtolower($s['type']), 'hurricane')));
        }

        if ($active === []) {
            $this->logger->line('No active cyclones');
            return;
        }

        $this->maybeSeedHistory($active);

        $messages = [];
        /** @var list<array<string, string>> $toMarkSeen */
        $toMarkSeen = [];
        foreach ($active as $storm) {
            if (!$this->config->get('debug') && !$this->isCurrent($storm)) {
                $this->logger->line("Skipping {$storm['name']} (stale advisory)");
                continue;
            }

            [$lat, $lon] = $this->parseCenter($storm['center']);
            if ($lat === null || $lon === null) {
                continue;
            }

            $distance = GeoMath::haversineMiles($this->config->lat(), $this->config->lon(), $lat, $lon);
            if ($distance > (int) $this->config->get('cyclone.radius_miles')) {
                $this->logger->line("Skipping {$storm['name']} ({$distance} mi)");
                continue;
            }

            if (!$this->config->get('debug') && $this->isAlreadySeen($storm)) {
                $this->logger->line("Skipping {$storm['name']} (already announced)");
                continue;
            }

            $headline = $this->cleanHeadline($storm['headline']);
            $summary = $this->summary($storm);
            $messages[] = "{$storm['type']} {$storm['name']}. $headline $summary";
            $toMarkSeen[] = $storm;
            $this->logger->line("Cyclone queued: {$storm['name']} ({$distance} mi)");
        }

        $cap = (int) $this->config->get('cyclone.max_announcements_per_cycle', 3);
        $cap = max(1, $cap);
        $messages = array_slice($messages, 0, $cap);
        $toMarkSeen = array_slice($toMarkSeen, 0, count($messages));

        if ($messages === [] || $mute) {
            return;
        }

        $text = implode(' ', $messages);
        $this->logger->line($text);

        if ($this->config->get('pushover.mode') === 'all') {
            $this->pushover->send($text);
        }

        $ulaw = $this->config->path('cyclone_ulaw');
        $txt = $this->config->path('cyclone_text');
        $this->tts->synthesize($text, $ulaw, $txt, 'CYCLONE');

        if (!is_file($ulaw)) {
            return;
        }

        $this->sequencer->reset();
        $this->sequencer->add('silence1');
        $this->sequencer->add('nbc');
        $this->sequencer->appendFiles($ulaw);
        $this->queue->enqueue($this->sequencer->paths(), 'cyclone', false);

        if (!$this->config->get('debug')) {
            foreach ($toMarkSeen as $storm) {
                SeenLog::append($this->config->path('cyclone_seen_log'), self::stormIdentity($storm));
            }
        }
    }

    /**
     * Stable identity for cache/history: prefer ATCF, else name-only storms.
     *
     * @param array<string, string> $storm
     */
    public static function stormIdentity(array $storm): string
    {
        $atcf = trim((string) ($storm['atcf'] ?? ''));
        $datetime = trim((string) ($storm['datetime'] ?? ''));
        if ($atcf !== '') {
            return $atcf . '_' . $datetime;
        }

        $name = strtoupper(trim(preg_replace('/\s+/', ' ', (string) ($storm['name'] ?? '')) ?? ''));
        if ($name !== '') {
            return 'name:' . $name . '_' . $datetime;
        }

        return '_' . $datetime;
    }

    /**
     * Resolve configured feed path into one or more NHC GIS feed paths.
     *
     * @return list<string>
     */
    public static function resolveFeedPaths(string $feedPath): array
    {
        $raw = trim($feedPath);
        if ($raw === '') {
            return ['/gis-at.xml'];
        }

        $lower = strtolower($raw);
        if (in_array($lower, ['all', '*', '/gis-all', '/gis-all.xml', 'gis-all.xml'], true)) {
            return self::BASIN_FEEDS;
        }

        if (str_contains($raw, ',')) {
            $paths = [];
            foreach (explode(',', $raw) as $part) {
                $part = trim($part);
                if ($part === '') {
                    continue;
                }
                if (!str_starts_with($part, '/')) {
                    $part = '/' . $part;
                }
                $paths[] = $part;
            }

            return $paths !== [] ? $paths : ['/gis-at.xml'];
        }

        if (!str_starts_with($raw, '/')) {
            $raw = '/' . $raw;
        }

        return [$raw];
    }

    /**
     * On first enable, mark every currently-active in-range storm as seen so a
     * fresh install does not announce every ongoing advisory at once.
     *
     * @param list<array<string, string>> $active
     */
    private function maybeSeedHistory(array $active): void
    {
        if ($this->config->get('debug') === true) {
            return;
        }
        if ($this->config->get('cyclone.announce_history_on_enable') === true) {
            return;
        }

        $flag = $this->config->path('cyclone_history_seeded');
        if (is_file($flag)) {
            return;
        }

        $seenFile = $this->config->path('cyclone_seen_log');
        foreach ($active as $storm) {
            if ($this->isCurrent($storm) && $this->isInRange($storm)) {
                SeenLog::append($seenFile, self::stormIdentity($storm));
            }
        }
        file_put_contents($flag, date('c'));
        $this->logger->line('Seeded cyclone history (existing advisories will not be announced)');
    }

    /** @param array<string, string> $storm */
    private function isInRange(array $storm): bool
    {
        [$lat, $lon] = $this->parseCenter($storm['center']);
        if ($lat === null || $lon === null) {
            return false;
        }
        $distance = GeoMath::haversineMiles($this->config->lat(), $this->config->lon(), $lat, $lon);

        return $distance <= (int) $this->config->get('cyclone.radius_miles');
    }

    private function refreshCache(string $cacheFile, bool $scheduled): void
    {
        $cacheMinutes = (int) $this->config->get('cyclone.cache_minutes', 60);
        if (is_file($cacheFile)) {
            $ageMin = (int) floor((time() - filemtime($cacheFile)) / 60);
            if ($ageMin < $cacheMinutes && !$scheduled) {
                $this->logger->line("Using cyclone cache ({$ageMin}m old)");
                return;
            }
        }

        $feeds = self::resolveFeedPaths((string) $this->config->get('cyclone.feed', 'all'));
        $previousByFeed = $this->loadStormsByFeed($cacheFile);
        $stormsByFeed = [];
        $anySuccess = false;
        $failedFeeds = [];

        foreach ($feeds as $feed) {
            $url = 'https://www.nhc.noaa.gov' . $feed;
            $response = $this->http->get($url, ['Accept: application/xml']);
            if (!$response['ok']) {
                $this->logger->line("Cyclone fetch failed for $feed");
                $failedFeeds[] = $feed;
                $stormsByFeed[$feed] = $previousByFeed[$feed] ?? [];
                continue;
            }
            $anySuccess = true;
            if (stripos($response['body'], 'no tropical cyclones') !== false) {
                $stormsByFeed[$feed] = [];
                continue;
            }
            $stormsByFeed[$feed] = $this->parseXml($response['body']);
        }

        if (!$anySuccess) {
            $this->logger->line('Cyclone fetch failed — using cache if present');
            return;
        }

        $storms = [];
        $seen = [];
        foreach ($feeds as $feed) {
            foreach ($stormsByFeed[$feed] ?? [] as $storm) {
                $key = self::stormIdentity($storm);
                if ($key === '_' || isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $storms[] = $storm;
            }
        }

        StateFile::writeJson($cacheFile, [
            'storms' => $storms,
            'feeds' => $feeds,
            'storms_by_feed' => $stormsByFeed,
        ]);
        $carried = count($failedFeeds);
        $this->logger->line(
            'Cyclone cache updated (' . count($feeds) . ' feed(s), ' . count($storms) . ' storm(s)'
            . ($carried > 0 ? ", carried $carried failed feed(s)" : '')
            . ')'
        );
    }

    /** @return list<array<string, string>> */
    private function loadStorms(string $cacheFile): array
    {
        $byFeed = $this->loadStormsByFeed($cacheFile);
        if ($byFeed === []) {
            return [];
        }

        $storms = [];
        $seen = [];
        foreach ($byFeed as $list) {
            foreach ($list as $storm) {
                $key = self::stormIdentity($storm);
                if ($key === '_' || isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $storms[] = $storm;
            }
        }

        return $storms;
    }

    /**
     * @return array<string, list<array<string, string>>>
     */
    private function loadStormsByFeed(string $cacheFile): array
    {
        if (!is_file($cacheFile)) {
            return [];
        }

        $raw = (string) file_get_contents($cacheFile);
        if ($raw === '') {
            return [];
        }

        $json = json_decode($raw, true);
        if (is_array($json) && isset($json['storms_by_feed']) && is_array($json['storms_by_feed'])) {
            $byFeed = [];
            foreach ($json['storms_by_feed'] as $feed => $list) {
                if (!is_string($feed) || !is_array($list)) {
                    continue;
                }
                $storms = [];
                foreach ($list as $storm) {
                    if (is_array($storm)) {
                        $storms[] = array_map(static fn($v): string => (string) $v, $storm);
                    }
                }
                $byFeed[$feed] = $storms;
            }

            return $byFeed;
        }

        if (is_array($json) && isset($json['storms']) && is_array($json['storms'])) {
            $storms = [];
            foreach ($json['storms'] as $storm) {
                if (is_array($storm)) {
                    $storms[] = array_map(static fn($v): string => (string) $v, $storm);
                }
            }

            return self::partitionStormsByFeed($storms);
        }

        // Legacy raw XML cache from single-feed installs.
        return self::partitionStormsByFeed($this->parseXml($raw));
    }

    /**
     * @param list<array<string, string>> $storms
     * @return array<string, list<array<string, string>>>
     */
    private static function partitionStormsByFeed(array $storms): array
    {
        $byFeed = [
            '/gis-at.xml' => [],
            '/gis-ep.xml' => [],
            '/gis-cp.xml' => [],
        ];
        foreach ($storms as $storm) {
            $atcf = strtoupper((string) ($storm['atcf'] ?? ''));
            if (str_starts_with($atcf, 'EP')) {
                $byFeed['/gis-ep.xml'][] = $storm;
            } elseif (str_starts_with($atcf, 'CP')) {
                $byFeed['/gis-cp.xml'][] = $storm;
            } else {
                $byFeed['/gis-at.xml'][] = $storm;
            }
        }

        return $byFeed;
    }

    /** @return list<array<string, string>> */
    private function parseXml(string $xml): array
    {
        $storms = [];
        $fields = array_fill_keys(['center', 'type', 'name', 'wallet', 'atcf', 'datetime', 'movement', 'pressure', 'wind', 'headline'], '');
        $pubDate = '';
        $inside = false;

        foreach (explode("\n", $xml) as $line) {
            $line = trim($line);
            if (str_contains($line, '<description')) {
                continue;
            }
            if (str_contains($line, '<pubDate>')) {
                $pubDate = $this->xmlValue($line);
            }
            if (preg_match('/<(?:nhc:)?Cyclone\b/i', $line)) {
                $inside = true;
                continue;
            }
            if (preg_match('/<\/(?:nhc:)?Cyclone>/i', $line)) {
                $fields['pubdate'] = $pubDate;
                if ($fields['atcf'] !== '' || $fields['name'] !== '') {
                    $storms[] = $fields;
                }
                $fields = array_fill_keys(['center', 'type', 'name', 'wallet', 'atcf', 'datetime', 'movement', 'pressure', 'wind', 'headline'], '');
                $inside = false;
                continue;
            }
            if (!$inside) {
                continue;
            }
            foreach (array_keys($fields) as $key) {
                if (preg_match('/<(?:nhc:)?' . preg_quote($key, '/') . '>/i', $line)) {
                    $fields[$key] = $this->xmlValue($line);
                }
            }
        }

        return $storms;
    }

    /** @param list<array<string, string>> $storms @return list<array<string, string>> */
    private function filterActive(array $storms): array
    {
        $active = [];
        foreach ($storms as $storm) {
            if (!preg_match('/(\d+)/', $storm['wind'], $m) || (int) $m[1] === 0) {
                continue;
            }
            $headline = strtoupper($storm['headline']);
            $type = strtoupper($storm['type']);
            if (str_contains($headline, 'DISSIPATED') || str_contains($headline, 'POST-TROPICAL') || str_contains($type, 'POST-TROPICAL')) {
                continue;
            }
            $active[] = $storm;
        }
        return $active;
    }

    /** @param array<string, string> $storm */
    private function isCurrent(array $storm): bool
    {
        $maxHours = (int) $this->config->get('cyclone.max_advisory_age_hours', 5);
        $time = $this->parseAdvisoryTime($storm['datetime'] ?? '', $storm['pubdate'] ?? '')
            ?? $this->parseAdvisoryTime($storm['pubdate'] ?? '');
        if ($time === null) {
            return false;
        }

        return (time() - $time) / 3600 <= $maxHours;
    }

    private function parseAdvisoryTime(string $value, string $reference = ''): ?int
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}T/', $value)) {
            $time = strtotime($value);
            return $time === false ? null : $time;
        }

        // e.g. "5:00 PM EDT Mon Aug 19" or "11:00 AM CDT Tue Sep 2 2026"
        if (preg_match(
            '/^(\d{1,2}):(\d{2})\s*(AM|PM)\s+([A-Z]{2,4})\s+\w+\s+(\w+)\s+(\d{1,2})(?:\s+(\d{4}))?/i',
            $value,
            $m
        )) {
            $hour = (int) $m[1];
            $minute = (int) $m[2];
            $ampm = strtoupper($m[3]);
            $tz = strtoupper($m[4]);
            $month = $m[5];
            $day = (int) $m[6];
            $yearExplicit = isset($m[7]) && $m[7] !== '';
            $anchor = null;
            if (!$yearExplicit && $reference !== '') {
                $anchor = $this->parseAdvisoryTime($reference);
            }
            $year = $yearExplicit
                ? (int) $m[7]
                : (int) gmdate('Y', $anchor ?? time());
            if ($ampm === 'PM' && $hour < 12) {
                $hour += 12;
            }
            if ($ampm === 'AM' && $hour === 12) {
                $hour = 0;
            }
            $offset = self::TZ_OFFSETS[$tz] ?? null;
            if ($offset === null) {
                return null;
            }
            $stamp = strtotime(sprintf('%s %d %d %02d:%02d:00 UTC', $month, $day, $year, $hour, $minute));
            if ($stamp === false) {
                return null;
            }
            $result = $stamp - ($offset * 3600);

            if (!$yearExplicit) {
                $pivot = $anchor ?? time();
                // Dec 31 advisories published after New Year resolve into the prior year.
                if ($result - $pivot > 36 * 3600) {
                    $stamp = strtotime(sprintf('%s %d %d %02d:%02d:00 UTC', $month, $day, $year - 1, $hour, $minute));
                    if ($stamp === false) {
                        return null;
                    }
                    $result = $stamp - ($offset * 3600);
                }
                if ($result - time() > 36 * 3600) {
                    return null;
                }
            }

            return $result;
        }

        $time = strtotime($value);

        return $time === false ? null : $time;
    }

    /** @param array<string, string> $storm */
    private function isAlreadySeen(array $storm): bool
    {
        return SeenLog::contains($this->config->path('cyclone_seen_log'), self::stormIdentity($storm));
    }

    /** @return array{0: ?float, 1: ?float} */
    private function parseCenter(string $center): array
    {
        $parts = explode(',', $center);
        if (count($parts) !== 2) {
            return [null, null];
        }
        return [(float) trim($parts[0]), (float) trim($parts[1])];
    }

    /** @param array<string, string> $storm */
    private function summary(array $storm): string
    {
        $parts = [];
        if ($storm['center'] !== '') {
            $parts[] = "Located near {$storm['center']}.";
        }
        if ($storm['wind'] !== '') {
            $parts[] = "Wind speed {$storm['wind']}.";
        }
        $movement = $this->normalizeMovement($storm['movement'], $storm['headline']);
        if ($movement !== '') {
            $clause = $this->expandDirections($movement);
            if (preg_match('/^(Nearly stationary|Meandering)$/i', $clause)) {
                $parts[] = $clause . '.';
            } else {
                $parts[] = 'Moving ' . $clause . '.';
            }
        }
        return implode(' ', $parts);
    }

    private function normalizeMovement(string $movement, string $headline): string
    {
        $text = trim(preg_replace('/\s+/', ' ', $movement) ?? $movement);
        if ($text === '' || preg_match('/^at\s*mph$/i', $text)) {
            $text = '';
        } elseif (!preg_match('/\d/', $text) && !preg_match('/[A-Za-z]/', $text) && !preg_match('/stationar/i', $text)) {
            $text = '';
        }

        if ($text !== '') {
            return $text;
        }

        $upper = strtoupper($headline);
        if (str_contains($upper, 'MEANDERING')) {
            return 'Meandering';
        }
        if (str_contains($upper, 'STATIONARY') || str_contains($upper, 'LITTLE MOVEMENT')) {
            return 'Nearly stationary';
        }

        return '';
    }

    private function expandDirections(string $text): string
    {
        $map = ['NE' => 'Northeast', 'NW' => 'Northwest', 'SE' => 'Southeast', 'SW' => 'Southwest', 'N' => 'North', 'S' => 'South', 'E' => 'East', 'W' => 'West'];
        foreach ($map as $abbr => $full) {
            $text = preg_replace('/\b' . $abbr . '\b/i', $full, $text) ?? $text;
        }
        return $text;
    }

    private function cleanHeadline(string $headline): string
    {
        $text = trim(str_replace('...', ' ', $headline));
        $text = str_replace(['*', '•', '#', '|', '<', '>'], ' ', $text);
        $text = preg_replace('/\s+/', ' ', $text) ?? $text;
        if (strtoupper($text) === $text) {
            $text = ucwords(strtolower($text));
        }
        if (!preg_match('/[.!?]$/', $text)) {
            $text .= '.';
        }
        return trim($text);
    }

    private function xmlValue(string $line): string
    {
        $start = strpos($line, '>');
        $end = strrpos($line, '<');
        if ($start === false || $end === false || $end <= $start) {
            return '';
        }

        return trim(substr($line, $start + 1, $end - $start - 1));
    }
}
