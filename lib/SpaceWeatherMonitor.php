<?php

declare(strict_types=1);

namespace CapAlert;

final class SpaceWeatherMonitor
{
    private const SWPC_ALERTS_URL = 'https://services.swpc.noaa.gov/products/alerts.json';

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
        if ($this->config->get('space_weather.enabled') !== true) {
            return;
        }

        $cacheFile = $this->config->path('spaceweather_cache');
        $this->refreshCache($cacheFile, $scheduled);

        $json = is_file($cacheFile) ? (string) file_get_contents($cacheFile) : '';
        if ($json === '') {
            $this->logger->line('No space weather data');
            return;
        }

        $alerts = SpaceWeatherParser::parseCollection($json);
        $this->maybeSeedHistory($alerts);

        $selected = $this->selectNew($alerts);
        if ($selected === []) {
            $this->logger->line('No new space weather alerts to announce');
            return;
        }

        $cap = max(1, (int) $this->config->get('space_weather.max_announcements_per_cycle', 2));
        $selected = array_slice($selected, 0, $cap);

        foreach ($selected as $alert) {
            if ($mute) {
                return;
            }
            if ($this->announce($alert)) {
                SeenLog::append($this->config->path('spaceweather_seen_log'), (string) $alert['announcement_key']);
            }
        }
    }

    /** @param list<array<string, mixed>> $alerts */
    private function maybeSeedHistory(array $alerts): void
    {
        if ($this->config->get('debug') === true) {
            return;
        }
        if ($this->config->get('space_weather.announce_history_on_enable') === true) {
            return;
        }

        $flag = $this->config->path('spaceweather_history_seeded');
        if (is_file($flag)) {
            return;
        }

        $seenFile = $this->config->path('spaceweather_seen_log');
        foreach ($alerts as $alert) {
            if ($this->passesFilters($alert)) {
                SeenLog::append($seenFile, (string) $alert['announcement_key']);
            }
        }
        file_put_contents($flag, date('c'));
        $this->logger->line('Seeded space weather history (existing alerts will not be announced)');
    }

    /** @param list<array<string, mixed>> $alerts @return list<array<string, mixed>> */
    private function selectNew(array $alerts): array
    {
        $selected = [];
        $seenFile = $this->config->path('spaceweather_seen_log');
        foreach ($alerts as $alert) {
            if (!$this->passesFilters($alert)) {
                continue;
            }
            if (!$this->config->get('debug') && SeenLog::contains($seenFile, (string) $alert['announcement_key'])) {
                continue;
            }
            $selected[] = $alert;
            $this->logger->line('Space weather queued: ' . $alert['title']);
        }

        return $selected;
    }

    /** @param array<string, mixed> $alert */
    private function passesFilters(array $alert): bool
    {
        $type = (string) $alert['message_type'];
        $enabledTypes = [
            'summary' => $this->config->get('space_weather.announce_summaries') === true,
            'watch' => $this->config->get('space_weather.announce_watches') === true,
            'warning' => $this->config->get('space_weather.announce_warnings') === true,
            'alert' => $this->config->get('space_weather.announce_alerts') === true,
        ];
        if (!isset($enabledTypes[$type]) || !$enabledTypes[$type]) {
            return false;
        }

        return $this->meetsScale('space_weather.min_geomagnetic_scale', (int) $alert['geomagnetic_scale'])
            && $this->meetsScale('space_weather.min_radio_blackout_scale', (int) $alert['radio_blackout_scale'])
            && $this->meetsScale('space_weather.min_solar_radiation_scale', (int) $alert['solar_radiation_scale']);
    }

    private function meetsScale(string $configKey, int $scale): bool
    {
        $min = (int) $this->config->get($configKey, 0);

        // Only filter when a floor is set and this alert carries that scale.
        return $min <= 0 || $scale <= 0 || $scale >= $min;
    }

    /** @param array<string, mixed> $alert */
    private function announce(array $alert): bool
    {
        $text = (string) $alert['tts_text'];
        $this->logger->line($text);

        if ($this->config->get('pushover.mode') === 'all') {
            $this->pushover->send($text);
        }

        $ulaw = $this->config->path('spaceweather_ulaw');
        $txt = $this->config->path('spaceweather_text');
        $this->tts->synthesize($text, $ulaw, $txt, 'SWPC');

        if (!is_file($ulaw)) {
            return false;
        }

        $this->sequencer->reset();
        $this->sequencer->add('silence1');
        $this->sequencer->appendFiles($ulaw);
        $this->queue->enqueue($this->sequencer->paths(), 'space-weather', false);

        return true;
    }

    private function refreshCache(string $cacheFile, bool $scheduled): void
    {
        $cacheMinutes = (int) $this->config->get('space_weather.cache_minutes', 5);
        if (is_file($cacheFile)) {
            $ageMin = (int) floor((time() - filemtime($cacheFile)) / 60);
            if ($ageMin < $cacheMinutes && !$scheduled) {
                $this->logger->line("Using space weather cache ({$ageMin}m old)");
                return;
            }
        }

        $response = $this->http->get(self::SWPC_ALERTS_URL, ['Accept: application/json']);
        if ($response['ok']) {
            StateFile::write($cacheFile, $response['body']);
            $this->logger->line('Space weather cache updated');
        } else {
            $this->logger->line('Space weather fetch failed — using cache if present');
        }
    }
}
