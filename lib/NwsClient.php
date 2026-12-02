<?php

declare(strict_types=1);

namespace CapAlert;

final class NwsClient
{
    public function __construct(
        private readonly Config $config,
        private readonly HttpClient $http,
        private readonly Logger $logger,
    ) {
    }

    public function fetchPointAlerts(string $cacheFile): bool
    {
        $url = sprintf(
            'https://api.weather.gov/alerts/active?point=%s,%s',
            $this->config->lat(),
            $this->config->lon()
        );
        return $this->fetchToFile($url, $cacheFile, ['Accept: application/geo+json']);
    }

    /** @return array{forecast: string, county: string}|null */
    public function fetchZones(string $debugFile): ?array
    {
        $url = sprintf(
            'https://api.weather.gov/points/%s,%s',
            $this->config->lat(),
            $this->config->lon()
        );
        $response = $this->http->get($url, ['Accept: application/geo+json']);
        file_put_contents($debugFile, $response['body']);

        if (!$response['ok']) {
            $this->logger->log("NWS points fetch failed HTTP {$response['code']} {$response['error']}");
            $this->logger->line("Points API error (HTTP {$response['code']})");
            return null;
        }

        $json = json_decode($response['body'], true);
        $props = $json['properties'] ?? null;
        if (!is_array($props)) {
            $this->logger->line('Invalid points API response');
            return null;
        }

        $forecast = isset($props['forecastZone']) ? basename((string) $props['forecastZone']) : '';
        $county = isset($props['county']) ? basename((string) $props['county']) : '';
        if ($forecast === '' || $county === '') {
            $this->logger->line('Missing forecast or county zone');
            return null;
        }

        return ['forecast' => $forecast, 'county' => $county];
    }

    public function fetchZoneAlerts(string $zone1, string $zone2, string $cacheFile): void
    {
        $previous = self::readFeatures($cacheFile);
        $features = [];
        $fetchedIds = [];
        $failedZones = [];

        foreach ([$zone1, $zone2] as $zone) {
            $url = "https://api.weather.gov/alerts/active?zone=$zone";
            $response = $this->http->get($url, ['Accept: application/geo+json']);
            if (!$response['ok']) {
                $this->logger->log("NWS zone fetch failed for $zone HTTP {$response['code']}");
                $failedZones[] = strtoupper($zone);
                continue;
            }
            $json = json_decode($response['body'], true);
            if (isset($json['features']) && is_array($json['features'])) {
                foreach ($json['features'] as $alert) {
                    if (!is_array($alert)) {
                        continue;
                    }
                    $features[] = $alert;
                    $id = (string) ($alert['id'] ?? '');
                    if ($id !== '') {
                        $fetchedIds[$id] = true;
                    }
                }
            }
        }

        if ($failedZones !== [] && $previous !== []) {
            $carried = 0;
            foreach ($previous as $alert) {
                if (!is_array($alert)) {
                    continue;
                }
                $id = (string) ($alert['id'] ?? '');
                if ($id !== '' && isset($fetchedIds[$id])) {
                    continue;
                }
                if (!self::featureTouchesZones($alert, $failedZones)) {
                    continue;
                }
                if (self::featureIsExpired($alert)) {
                    continue;
                }
                $features[] = $alert;
                $carried++;
            }
            if ($carried > 0) {
                $this->logger->line(
                    'Carried forward ' . $carried . ' alert(s) for failed zone(s): ' . implode(', ', $failedZones)
                );
            } else {
                $this->logger->line('Zone fetch partial failure for: ' . implode(', ', $failedZones));
            }
        }

        $unique = [];
        foreach ($features as $alert) {
            if (!isset($alert['id']) || self::featureIsExpired($alert)) {
                continue;
            }
            $unique[$alert['id']] = $alert;
        }

        StateFile::writeJson($cacheFile, [
            'type' => 'FeatureCollection',
            'features' => array_values($unique),
        ]);
    }

    public static function mergeAlertFiles(string $pointFile, string $zoneFile, string $mergedFile): void
    {
        $combined = array_merge(self::readFeatures($pointFile), self::readFeatures($zoneFile));
        $unique = [];
        foreach ($combined as $alert) {
            if (!isset($alert['id']) || self::featureIsExpired($alert)) {
                continue;
            }
            $unique[$alert['id']] = $alert;
        }

        StateFile::writeJson($mergedFile, [
            'type' => 'FeatureCollection',
            'features' => array_values($unique),
        ]);
    }

    /** @return list<array<string, mixed>> */
    public static function readFeatures(string $file): array
    {
        if (!is_file($file)) {
            return [];
        }
        $data = json_decode((string) file_get_contents($file), true);
        $features = is_array($data) ? ($data['features'] ?? []) : [];

        return is_array($features) ? array_values(array_filter($features, 'is_array')) : [];
    }

    /** @param array<string, mixed> $feature */
    public static function featureIsExpired(array $feature, ?int $now = null): bool
    {
        $now ??= time();
        $props = $feature['properties'] ?? null;
        if (!is_array($props)) {
            return false;
        }
        $expires = $props['expires'] ?? null;
        if (!is_string($expires) || trim($expires) === '') {
            return false;
        }
        $text = trim($expires);
        if (str_ends_with($text, 'Z')) {
            $text = substr($text, 0, -1) . '+00:00';
        }
        $ts = strtotime($text);

        return $ts !== false && $ts <= $now;
    }

    /**
     * @param array<string, mixed> $feature
     * @param list<string> $zones uppercase zone ids
     */
    public static function featureTouchesZones(array $feature, array $zones): bool
    {
        if ($zones === []) {
            return false;
        }
        $wanted = array_fill_keys($zones, true);
        $props = $feature['properties'] ?? null;
        if (!is_array($props)) {
            return false;
        }

        $geocode = $props['geocode'] ?? null;
        if (is_array($geocode)) {
            foreach (['UGC', 'SAME'] as $key) {
                if (!isset($geocode[$key]) || !is_array($geocode[$key])) {
                    continue;
                }
                foreach ($geocode[$key] as $code) {
                    $norm = strtoupper(trim((string) $code));
                    if ($norm !== '' && isset($wanted[$norm])) {
                        return true;
                    }
                }
            }
        }

        foreach (['affectedZones', 'affected_zones'] as $key) {
            if (!isset($props[$key]) || !is_array($props[$key])) {
                continue;
            }
            foreach ($props[$key] as $zoneUrl) {
                $norm = strtoupper(basename((string) $zoneUrl));
                if ($norm !== '' && isset($wanted[$norm])) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @param list<string> $headers */
    private function fetchToFile(string $url, string $cacheFile, array $headers): bool
    {
        $response = $this->http->get($url, $headers);
        if (!$response['ok']) {
            $this->logger->log("NWS alert fetch failed HTTP {$response['code']} $url");
            if (is_file($cacheFile)) {
                $this->logger->line("Alert fetch error (HTTP {$response['code']}) — using cached alerts");
            } else {
                $this->logger->line("Alert fetch error (HTTP {$response['code']}) — no cache available");
            }
            return false;
        }
        StateFile::write($cacheFile, $response['body']);
        return true;
    }
}
