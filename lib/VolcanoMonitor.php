<?php

declare(strict_types=1);

namespace CapAlert;

final class VolcanoMonitor
{
    private const USGS_VONA_API = 'https://volcanoes.usgs.gov/vsc/api/hansApi/vonas';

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
        if ($this->config->get('volcano.enabled') !== true) {
            return;
        }

        $cacheFile = $this->config->path('volcano_cache');
        $this->refreshCache($cacheFile, $scheduled);

        $json = is_file($cacheFile) ? (string) file_get_contents($cacheFile) : '';
        if ($json === '') {
            $this->logger->line('No volcano data');
            return;
        }

        $all = VolcanoParser::parseCollection($json, $this->config->lat(), $this->config->lon());
        $this->maybeSeedHistory($all);

        $latest = VolcanoParser::latestPerVolcano($all);
        $selected = $this->selectNew($latest);
        if ($selected === []) {
            $this->logger->line('No new volcano notices to announce');
            return;
        }

        $cap = max(1, (int) $this->config->get('volcano.max_announcements_per_cycle', 2));
        $selected = array_slice($selected, 0, $cap);

        foreach ($selected as $notice) {
            if ($mute) {
                return;
            }
            if ($this->announce($notice)) {
                SeenLog::append($this->config->path('volcano_seen_log'), (string) $notice['announcement_key']);
            }
        }
    }

    /** @param list<array<string, mixed>> $notices */
    private function maybeSeedHistory(array $notices): void
    {
        if ($this->config->get('debug') === true) {
            return;
        }
        if ($this->config->get('volcano.announce_history_on_enable') === true) {
            return;
        }

        $flag = $this->config->path('volcano_history_seeded');
        if (is_file($flag)) {
            return;
        }

        $seenFile = $this->config->path('volcano_seen_log');
        foreach ($notices as $notice) {
            if ($this->passesFilters($notice)) {
                SeenLog::append($seenFile, (string) $notice['announcement_key']);
            }
        }
        file_put_contents($flag, date('c'));
        $this->logger->line('Seeded volcano history (existing notices will not be announced)');
    }

    /** @param list<array<string, mixed>> $notices @return list<array<string, mixed>> */
    private function selectNew(array $notices): array
    {
        $selected = [];
        $seenFile = $this->config->path('volcano_seen_log');
        foreach ($notices as $notice) {
            if (!$this->passesFilters($notice)) {
                continue;
            }
            if (!$this->config->get('debug') && SeenLog::contains($seenFile, (string) $notice['announcement_key'])) {
                continue;
            }
            $selected[] = $notice;
            $this->logger->line(sprintf(
                'Volcano queued: %s (%s, %d mi)',
                $notice['name'],
                $notice['color_code'],
                (int) ($notice['distance_miles'] ?? -1)
            ));
        }

        return $selected;
    }

    /** @param array<string, mixed> $notice */
    private function passesFilters(array $notice): bool
    {
        $minColor = (string) $this->config->get('volcano.min_color_code', 'orange');
        if (VolcanoParser::colorRank((string) $notice['color_code']) < VolcanoParser::colorRank($minColor)) {
            return false;
        }

        $observatories = $this->config->get('volcano.observatories', []);
        if (is_array($observatories) && $observatories !== []) {
            $allowed = array_map(static fn($o): string => strtoupper(trim((string) $o)), $observatories);
            if (!in_array(strtoupper((string) $notice['observatory']), $allowed, true)) {
                return false;
            }
        }

        $distance = $notice['distance_miles'] ?? null;
        if ($distance === null) {
            return false;
        }

        return (int) $distance <= (int) $this->config->get('volcano.max_distance_miles', 150);
    }

    /** @param array<string, mixed> $notice */
    private function announce(array $notice): bool
    {
        $text = VolcanoParser::ttsText($notice);
        $this->logger->line($text);

        if ($this->config->get('pushover.mode') === 'all') {
            $this->pushover->send($text);
        }

        $ulaw = $this->config->path('volcano_ulaw');
        $txt = $this->config->path('volcano_text');
        $this->tts->synthesize($text, $ulaw, $txt, 'VONA');

        if (!is_file($ulaw)) {
            return false;
        }

        $this->sequencer->reset();
        $this->sequencer->add('silence1');
        $this->sequencer->appendFiles($ulaw);
        $this->queue->enqueue($this->sequencer->paths(), 'volcano', false);

        return true;
    }

    private function refreshCache(string $cacheFile, bool $scheduled): void
    {
        $cacheMinutes = (int) $this->config->get('volcano.cache_minutes', 15);
        if (is_file($cacheFile)) {
            $ageMin = (int) floor((time() - filemtime($cacheFile)) / 60);
            if ($ageMin < $cacheMinutes && !$scheduled) {
                $this->logger->line("Using volcano cache ({$ageMin}m old)");
                return;
            }
        }

        $days = max(1, (int) $this->config->get('volcano.lookback_days', 7));
        $url = self::USGS_VONA_API . '/' . $days;
        $response = $this->http->get($url, ['Accept: application/json']);
        if ($response['ok']) {
            StateFile::write($cacheFile, $response['body']);
            $this->logger->line('Volcano cache updated');
        } else {
            $this->logger->line('Volcano fetch failed — using cache if present');
        }
    }
}
