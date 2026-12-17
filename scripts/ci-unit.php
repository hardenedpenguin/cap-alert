#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Unit-style checks for security/reliability fixes (no network or Asterisk).
 */

use CapAlert\AlertDedup;
use CapAlert\Config;
use CapAlert\CycloneMonitor;
use CapAlert\EarthquakeParser;
use CapAlert\GeoMath;
use CapAlert\GpsReader;
use CapAlert\HostHardware;
use CapAlert\CapSpeech;
use CapAlert\Logger;
use CapAlert\SeenLog;
use CapAlert\TtsVoices;
use CapAlert\Shell;
use CapAlert\SpaceWeatherParser;
use CapAlert\VolcanoParser;
use CapAlert\WildfireParser;

require __DIR__ . '/../lib/bootstrap.php';

$failures = 0;

$assert = static function (bool $ok, string $message) use (&$failures): void {
    if ($ok) {
        echo "ok: $message\n";
        return;
    }
    fwrite(STDERR, "FAIL: $message\n");
    $failures++;
};

$assert(Shell::sanitizeNodeId('1998') === '1998', 'sanitizeNodeId keeps digits');
$assert(Shell::sanitizeNodeId("1998'; rm -rf /") === '1998rmrf', 'sanitizeNodeId strips shell metacharacters');
$assert(Shell::sanitizeSoundKey('../etc/passwd') === 'etcpasswd', 'sanitizeSoundKey strips path separators');
$assert(Shell::sanitizeSoundKey('Rip Current Statement') === 'rip-current-statement', 'sanitizeSoundKey normalizes event names');

$defaults = Config::defaults()['paths'];
$assert(is_array($defaults), 'default paths defined');
$assert(str_starts_with((string) $defaults['linked_flag'], '/var/lib/cap-alert/'), 'linked flag under /var/lib');
$assert(str_starts_with((string) $defaults['alerts_merged'], '/var/lib/cap-alert/'), 'alert cache under /var/lib');
$assert($defaults['playback_audio'] === '/tmp/cap-alert-play.ulaw', 'playback audio stays in /tmp for Asterisk');

$tmpdir = sys_get_temp_dir() . '/cap-alert-unit-' . getmypid();
$local = new Config(['node' => '1', 'lat' => '1', 'lon' => '1', 'paths' => ['state_dir' => $tmpdir, 'alerts_merged' => "$tmpdir/cache/merged.json"]]);
$local->ensureStateDirectories();
$assert(is_dir("$tmpdir/cache"), 'ensureStateDirectories creates cache dir');
@exec('rm -rf ' . escapeshellarg($tmpdir));

$soundSource = file_get_contents(__DIR__ . '/../lib/SoundLibrary.php') ?: '';
$assert(str_contains($soundSource, "'nws' => 'weather_service'"), 'nws alias maps to weather_service');
$assert(str_contains($soundSource, "'national-weather-service' => 'weather_service'"), 'national-weather-service alias maps to weather_service');

$nwsSource = file_get_contents(__DIR__ . '/../lib/NwsClient.php') ?: '';
$assert(!str_contains($nwsSource, 'unlink($cacheFile)'), 'NwsClient does not delete cache on fetch failure');

$pushSource = file_get_contents(__DIR__ . '/../lib/PushoverClient.php') ?: '';
$assert(str_contains($pushSource, 'underDailyLimit'), 'Pushover checks limit before send');
$assert(str_contains($pushSource, 'recordDailySend'), 'Pushover records send after success');

$cycloneSource = file_get_contents(__DIR__ . '/../lib/CycloneMonitor.php') ?: '';
$assert(str_contains($cycloneSource, 'isAlreadySeen'), 'cyclone dedup reads before announce');
$assert(str_contains($cycloneSource, 'SeenLog::append'), 'cyclone marks seen via SeenLog');

$assert(HostHardware::parseThrottledHex('0x50005') === 0x50005, 'parseThrottledHex accepts 0x prefix');
$assert(HostHardware::parseThrottledHex('50005') === 0x50005, 'parseThrottledHex accepts bare hex');
$assert(HostHardware::formatLiveThrottleFlags(0x5) === 'under-voltage-detected_ currently-throttled', 'formatLiveThrottleFlags maps live bits');
$assert(HostHardware::formatLiveThrottleFlags(0x10000) === '', 'formatLiveThrottleFlags ignores sticky-only bits');

$hostSource = file_get_contents(__DIR__ . '/../lib/HostHardware.php') ?: '';
$assert(str_contains($hostSource, 'xgene'), 'HostHardware recognizes X-Gene/APX Mustang hwmon');
$assert(str_contains($hostSource, 'coretemp'), 'HostHardware recognizes x86 coretemp hwmon');
$assert(str_contains($hostSource, 'cooling_device'), 'HostHardware checks thermal cooling state');

$tempSource = file_get_contents(__DIR__ . '/../lib/TempMonitor.php') ?: '';
$assert(!str_contains($tempSource, 'isRaspberryPi'), 'TempMonitor does not gate alarms on Pi only');
$assert(str_contains($tempSource, 'HostHardware::readCpuTemperatureCelsius'), 'TempMonitor uses HostHardware for temperature');

$eqJson = file_get_contents(__DIR__ . '/../test/fixtures/usgs-earthquake.json') ?: '';
$eqEvents = EarthquakeParser::parseCollection($eqJson, 29.42, -95.26);
$assert(count($eqEvents) === 1, 'EarthquakeParser parses fixture');
$assert($eqEvents[0]['event_id'] === 'us7000test01', 'EarthquakeParser reads event id');
$assert($eqEvents[0]['distance_miles'] === 0, 'EarthquakeParser computes distance');
$assert(str_contains(EarthquakeParser::ttsText($eqEvents[0]), 'Earthquake magnitude 4.2'), 'EarthquakeParser builds TTS text');

$wfJson = file_get_contents(__DIR__ . '/../test/fixtures/wfigs-wildfire.json') ?: '';
$wfIncidents = WildfireParser::parseCollection($wfJson, 29.42, -95.26);
$assert(count($wfIncidents) === 1, 'WildfireParser parses fixture');
$assert($wfIncidents[0]['incident_id'] === 'test-fire-1', 'WildfireParser reads incident id');
$assert(!WildfireParser::isPrescribedFire($wfIncidents[0]), 'WildfireParser identifies non-prescribed fire');
$assert(str_contains(WildfireParser::ttsText($wfIncidents[0]), 'Wildfire alert'), 'WildfireParser builds TTS text');

$assert(GeoMath::haversineMiles(29.42, -95.26, 29.42, -95.26) === 0, 'GeoMath haversine same point');
$assert(GeoMath::sanitizeForTts('  HELLO   WORLD  ') === 'Hello World', 'GeoMath sanitizeForTts normalizes case');
$assert(GeoMath::sanitizeForTts('   ') === '', 'GeoMath sanitizeForTts keeps empty result');
$assert(TtsVoices::normalize('') === TtsVoices::DEFAULT_VOICE, 'TtsVoices empty normalizes to Norman default');
$assert(TtsVoices::expandForCli('male') === TtsVoices::DEFAULT_VOICE, 'TtsVoices male expands to Norman');
$assert(TtsVoices::expandForCli('female') === 'en_US-kristin-medium.onnx', 'TtsVoices female expands to Kristin');
$assert(TtsVoices::modelFilename('en_US-ryan-low') === 'en_US-ryan-low.onnx', 'TtsVoices appends .onnx suffix');
$assert(Config::defaults()['tts_speed'] === 1.0, 'tts_speed default defined');
$assert(Config::defaults()['tts_voices_dir'] === '/var/lib/piper-tts', 'tts_voices_dir default defined');
$assert(str_contains(CapSpeech::prepare('Winds 40 mph from the NW'), 'miles per hour'), 'CapSpeech expands mph');
$assert(str_contains(CapSpeech::prepare('Winds 40 mph from the NW'), 'northwest'), 'CapSpeech expands NW');
$assert(str_contains(CapSpeech::prepare('Ceiling N/A'), 'not available'), 'CapSpeech expands N/A before compass N');
$assert(!str_contains(CapSpeech::prepare('Ceiling N/A'), 'north/A'), 'CapSpeech does not mangle N/A to north/A');
$assert(str_contains(CapSpeech::prepare('10 ft. above'), 'feet'), 'CapSpeech expands ft. before whitespace');
$assert(str_contains(CapSpeech::prepare('2 in. of snow'), 'inches'), 'CapSpeech expands numeric in.');
$assert(!str_contains(CapSpeech::prepare('Stay in the building you are in.'), 'inches'), 'CapSpeech does not expand preposition in.');
$assert(str_contains(CapSpeech::prepare('Wind from N.'), 'north'), 'CapSpeech expands compass before sentence period');
$assert(str_contains(CapSpeech::prepare('Flooding near Grand Rapids, MI.'), 'MI.'), 'CapSpeech leaves state abbreviation MI alone');
$assert(str_contains(CapSpeech::prepare('Hail 5 mi away'), '5 mile'), 'CapSpeech expands numeric mi');
$assert(str_contains(CapSpeech::prepare('Storm in 30 min.'), '30 minute'), 'CapSpeech expands numeric min');
$assert(str_contains(CapSpeech::prepare('Gusts 10km east'), '10 kilometer'), 'CapSpeech expands compact km');
$assert(str_contains(CapSpeech::prepare('The min temperature'), 'min temperature'), 'CapSpeech leaves bare min alone');
$assert(CapSpeech::prepare('Hail 1 in. across') === 'Hail 1 inch across', 'CapSpeech uses singular for exactly 1 in.');
$assert(CapSpeech::prepare('Hail 2 in. across') === 'Hail 2 inches across', 'CapSpeech uses plural for 2 in.');
$assert(CapSpeech::prepare('Storm 1 mi away') === 'Storm 1 mile away', 'CapSpeech uses singular for 1 mi');
$assert(CapSpeech::prepare('Storm 15 mi away') === 'Storm 15 miles away', 'CapSpeech uses plural for 15 mi');
$assert(CapSpeech::prepare('Lasts 1 hr') === 'Lasts 1 hour', 'CapSpeech uses singular for 1 hr');
$assert(CapSpeech::prepare('Lasts 2 hrs') === 'Lasts 2 hours', 'CapSpeech uses plural for 2 hrs');
$assert(CapSpeech::prepare('Depth 1,001 ft. below') === 'Depth 1,001 feet below', 'CapSpeech uses plural for comma-grouped 1,001 ft.');
$assert(CapSpeech::prepare('Depth 1.5 ft. below') === 'Depth 1.5 feet below', 'CapSpeech uses plural for 1.5 ft.');
$assert(CapSpeech::prepare('Depth 1 ft. below') === 'Depth 1 foot below', 'CapSpeech uses singular for 1 ft.');
$assert(str_contains(CapSpeech::prepare('Seas 10 NM offshore'), '10 nautical miles'), 'CapSpeech expands uppercase NM after number');
$assert(!str_contains(CapSpeech::prepare("TODAY'S THUNDERSTORMS"), 'south'), 'CapSpeech leaves possessive S alone');
$assert(str_contains(CapSpeech::prepare('Wind from S.'), 'south'), 'CapSpeech still expands standalone S.');
$assert(CapSpeech::prepare('Rainfall of .5 in. expected.') === 'Rainfall of .5 inches expected.', 'CapSpeech expands leading-dot decimal quantities');
$nws = CapSpeech::prepare('N.W.S. reports wind from N.');
$assert(str_starts_with($nws, 'N.'), 'CapSpeech keeps first letter of dotted identifier N.W.S.');
$assert(str_ends_with($nws, 'from north.'), 'CapSpeech still expands sentence-final N.');
$assert(str_contains(CapSpeech::prepare('w/ rain'), 'with'), 'CapSpeech expands w/ before whitespace');
$assert(str_contains(CapSpeech::prepare('Rainfall of 1.5 inches.'), '1.5'), 'CapSpeech preserves decimal points');
$assert(!str_contains(CapSpeech::prepare('Rainfall of 1.5 inches.'), '1. 5'), 'CapSpeech does not split decimals');
$assert(str_contains(CapSpeech::prepare('Winds 60mph'), 'miles per hour'), 'CapSpeech expands compact mph');
$assert(str_contains(CapSpeech::prepare('Near 90F'), 'Fahrenheit'), 'CapSpeech expands numeric F');
$usHwy = CapSpeech::prepare('U.S. Highway 50');
$assert(str_contains($usHwy, 'Highway 50'), 'CapSpeech keeps U.S. Highway context');
$assert(!str_contains($usHwy, 'south'), 'CapSpeech does not expand S inside U.S.');
$dc = CapSpeech::prepare('Near D.C.');
$assert(str_contains($dc, 'D.'), 'CapSpeech keeps D.C. letters');
$assert(!str_contains($dc, 'Celsius'), 'CapSpeech does not expand C inside D.C.');
$assert(TtsVoices::modelPath('/opt/voices/en_US-ryan-low.onnx') === '/opt/voices/en_US-ryan-low.onnx', 'TtsVoices keeps absolute model paths');
$writeCfg = file_get_contents(__DIR__ . '/../scripts/write-config-from-debconf.sh') ?: '';
$assert(!str_contains($writeCfg, "'tts_voices_dir'"), 'debconf writer does not overwrite tts_voices_dir');
$assert(str_contains($writeCfg, '|.) '), 'php_float rejects bare dot in case pattern');
$assert(str_contains($writeCfg, '*[0-9]*)'), 'php_float requires at least one digit');
$mergeSrc = file_get_contents(__DIR__ . '/../scripts/merge-debconf-config.php') ?: '';
$assert(!str_contains($mergeSrc, "'tts_voices_dir'"), 'debconf merge preserves manual tts_voices_dir');
$ttsSource = file_get_contents(__DIR__ . '/../lib/TtsEngine.php') ?: '';
$assert(str_contains($ttsSource, 'modelPath($cliVoice, $voicesDir)'), 'TtsEngine resolves model path for -v');
$assert(str_contains($ttsSource, 'TtsVoices::cliVoiceArg('), 'TtsEngine resolves -v via shared model+sidecar-checked helper');
$assert(str_contains($ttsSource, 'aslTtsSupportsLengthScale'), 'TtsEngine probes asl-tts -l support');
$assert(str_contains($ttsSource, 'TtsVoices::pick'), 'TtsEngine resolves voices via TtsVoices');
$assert(str_contains($ttsSource, 'if (!$useCliDefault) {'), 'TtsEngine omits -v when deferring to asl-tts default');
$assert(str_contains($ttsSource, 'skipping asl-tts'), 'TtsEngine skips asl-tts when legacy cannot load selected asset');
$assert(
    TtsVoices::legacyRelativeVoiceArg('/var/lib/piper-tts/subdir/en_US-ryan-low.onnx') === 'subdir/en_US-ryan-low.onnx',
    'legacyRelativeVoiceArg keeps subdirectory under default voices dir'
);
// Nonexistent fixture path: cannot alias into /var/lib/piper-tts on any host layout.
$outsideModel = sys_get_temp_dir() . '/cap-alert-nonexistent-' . bin2hex(random_bytes(8)) . '/en_US-ryan-low.onnx';
$assert(
    TtsVoices::legacyRelativeVoiceArg($outsideModel) === 'en_US-ryan-low.onnx',
    'legacyRelativeVoiceArg basenames paths outside default voices dir'
);
$assert(str_contains(file_get_contents(__DIR__ . '/../lib/TtsVoices.php') ?: '', 'realpath(self::DEFAULT_VOICES_DIR)'), 'legacy relative arg resolves directory aliases');
$assert(str_contains(file_get_contents(__DIR__ . '/../lib/TtsVoices.php') ?: '', "realpath(\$abs . '.json')"), 'legacy availability compares sidecar realpaths');
$voiceTmp = sys_get_temp_dir() . '/cap-alert-voices-' . bin2hex(random_bytes(8));
if (!mkdir($voiceTmp, 0700)) {
    fwrite(STDERR, "ci-unit: cannot create private voice fixture dir $voiceTmp\n");
    exit(1);
}
foreach ([TtsVoices::LEGACY_DEFAULT_VOICE, TtsVoices::LEGACY_DEFAULT_VOICE . '.json'] as $f) {
    file_put_contents($voiceTmp . '/' . $f, 'x');
}
[$picked, $pickWarn] = TtsVoices::pick('', $voiceTmp);
$assert($picked === TtsVoices::LEGACY_DEFAULT_VOICE, 'empty tts_voice falls back to Amy when Norman absent');
$assert($pickWarn !== null, 'Amy fallback emits a warning');
[$pickedPreset] = TtsVoices::pick('male', $voiceTmp);
$assert($pickedPreset === TtsVoices::LEGACY_DEFAULT_VOICE, 'male preset falls back to Amy when Norman absent');
$assert(
    TtsVoices::cliVoiceArg(TtsVoices::LEGACY_DEFAULT_VOICE, $voiceTmp, true) === $voiceTmp . '/' . TtsVoices::LEGACY_DEFAULT_VOICE,
    'cliVoiceArg passes absolute path for custom dir on path-capable asl-tts'
);
$assert(
    TtsVoices::cliVoiceArg(TtsVoices::LEGACY_DEFAULT_VOICE, $voiceTmp, false) === null,
    'cliVoiceArg refuses legacy asl-tts when model is not mirrored in default dir'
);
$assert(
    TtsVoices::cliVoiceArg(TtsVoices::DEFAULT_VOICE, $voiceTmp, true) === null,
    'cliVoiceArg returns null when selected model/sidecar is missing'
);
$assert(!TtsVoices::shouldUseCliDefault('', $voiceTmp), 'Amy installed: empty tts_voice does not defer to CLI default');
if (function_exists('posix_geteuid') && posix_geteuid() !== 0) {
    foreach ([TtsVoices::DEFAULT_VOICE, TtsVoices::DEFAULT_VOICE . '.json'] as $f) {
        file_put_contents($voiceTmp . '/' . $f, 'x');
    }
    chmod($voiceTmp . '/' . TtsVoices::DEFAULT_VOICE, 0000);
    [$readablePick] = TtsVoices::pick('', $voiceTmp);
    $assert($readablePick === TtsVoices::LEGACY_DEFAULT_VOICE, 'unreadable Norman falls back to readable Amy');
    chmod($voiceTmp . '/' . TtsVoices::DEFAULT_VOICE, 0644);
    [$readablePick] = TtsVoices::pick('', $voiceTmp);
    $assert($readablePick === TtsVoices::DEFAULT_VOICE, 'readable Norman remains first choice');
    unlink($voiceTmp . '/' . TtsVoices::DEFAULT_VOICE);
    unlink($voiceTmp . '/' . TtsVoices::DEFAULT_VOICE . '.json');
}
array_map('unlink', glob($voiceTmp . '/*') ?: []);
$assert(TtsVoices::shouldUseCliDefault('', $voiceTmp), 'no Norman/Amy: empty tts_voice defers to asl-tts default');
$assert(!TtsVoices::shouldUseCliDefault('male', $voiceTmp), 'explicit preset never defers to CLI default');
@rmdir($voiceTmp);
$assert(str_contains(CapSpeech::prepare('Power lines carry 1000 amps.'), '1000 amps'), 'CapSpeech does not turn 1000 amps into a time');
$assert(str_contains(CapSpeech::prepare('Until 1230 PM'), '12:30 PM'), 'CapSpeech still formats 1230 PM');
$doctorSourceTts = file_get_contents(__DIR__ . '/../lib/Doctor.php') ?: '';
$assert(str_contains($doctorSourceTts, 'asl-tts available (voice'), 'Doctor reports asl-tts voice');
$assert(str_contains($doctorSourceTts, 'fail($msg)'), 'Doctor fails when voice missing and no TTS fallback');
$assert(str_contains($doctorSourceTts, 'isAvailableForLegacyAslTts'), 'Doctor validates legacy asl-tts lookup dir');
$assert(str_contains(CapSpeech::prepare('Expires at 5 PM EST.'), 'eastern standard time'), 'CapSpeech expands EST before est.');
$assert(!str_contains(CapSpeech::prepare('Expires at 5 PM EST.'), 'estimated'), 'CapSpeech does not treat EST as estimated');
$assert(str_contains(CapSpeech::prepare('Winds est. 40 mph'), 'estimated'), 'CapSpeech expands lowercase est.');
$assert(str_contains(CapSpeech::prepare('May 1st'), '1st'), 'CapSpeech preserves ordinal suffix');
$assert(str_contains(CapSpeech::prepare('temperatures in the 90s'), '90s'), 'CapSpeech preserves decade suffix');
$assert(str_contains(CapSpeech::prepare('Winds 60mph'), 'miles per hour'), 'CapSpeech still expands compact mph after ordinal fix');
$phpFloatFn = preg_match('/^php_float\(\) \{.*?^\}/ms', $writeCfg, $fnMatch) === 1 ? $fnMatch[0] : '';
$assert($phpFloatFn !== '', 'php_float function present in debconf writer');
foreach (['08' => '8', '010' => '10', '0.8' => '0.8', '00.5' => '0.5', '.5' => '.5', '1.0' => '1.0', '.' => '1.0', '' => '1.0', '-1' => '1.0', 'fast' => '1.0', '1.2.3' => '1.0'] as $in => $want) {
    $got = (string) shell_exec('sh -c ' . escapeshellarg($phpFloatFn . "\nphp_float \"\$1\" 1.0") . ' sh ' . escapeshellarg((string) $in));
    $assert($got === $want, "php_float('$in') emits $want");
}
$eqEmpty = EarthquakeParser::ttsText([
    'magnitude' => 4.2,
    'distance_miles' => 12,
    'place' => '',
    'depth_km' => 0,
    'tsunami' => false,
]);
$assert(str_contains($eqEmpty, 'unknown location'), 'EarthquakeParser empty place uses unknown location');

$assert(CycloneMonitor::resolveFeedPaths('all') === ['/gis-at.xml', '/gis-ep.xml', '/gis-cp.xml'], 'cyclone all resolves three basins');
$assert(CycloneMonitor::resolveFeedPaths('/gis-ep.xml') === ['/gis-ep.xml'], 'cyclone single feed preserved');
$assert(CycloneMonitor::resolveFeedPaths('gis-at.xml, gis-cp.xml') === ['/gis-at.xml', '/gis-cp.xml'], 'cyclone comma list normalized');
$assert(
    CycloneMonitor::stormIdentity(['atcf' => 'AL092026', 'datetime' => 't1', 'name' => 'Helene']) === 'AL092026_t1',
    'cyclone identity prefers ATCF'
);
$idA = CycloneMonitor::stormIdentity(['atcf' => '', 'datetime' => 't1', 'name' => 'Alpha']);
$idB = CycloneMonitor::stormIdentity(['atcf' => '', 'datetime' => 't1', 'name' => 'Beta']);
$assert($idA === 'name:ALPHA_t1' && $idB === 'name:BETA_t1' && $idA !== $idB, 'cyclone name-only storms stay distinct');

$seenFile = sys_get_temp_dir() . '/cap-alert-seen-' . getmypid() . '.log';
@unlink($seenFile);
$assert(!SeenLog::contains($seenFile, 'abc'), 'SeenLog empty file is not seen');
SeenLog::append($seenFile, 'abc');
$assert(SeenLog::contains($seenFile, 'abc'), 'SeenLog append marks key seen');
@unlink($seenFile);

$eqSource = file_get_contents(__DIR__ . '/../lib/EarthquakeMonitor.php') ?: '';
$assert(str_contains($eqSource, 'SeenLog::append'), 'earthquake marks seen after playback');
$wfSource = file_get_contents(__DIR__ . '/../lib/WildfireMonitor.php') ?: '';
$assert(str_contains($wfSource, 'maybeSeedHistory'), 'wildfire seeds history on first enable');
$assert(isset(Config::defaults()['earthquake']), 'earthquake config defaults defined');
$assert(isset(Config::defaults()['wildfire']), 'wildfire config defaults defined');

$legacyHold = new Config(['hold_minutes' => 30]);
$assert($legacyHold->replayHoldSeconds() === 1800, 'replay hold falls back to hold_minutes');
$hoursHold = new Config(['replay_hours' => 2, 'hold_minutes' => 30]);
$assert($hoursHold->replayHoldSeconds() === 7200, 'replay_hours overrides hold_minutes');
$nullHours = new Config(['replay_hours' => null, 'hold_minutes' => 15]);
$assert($nullHours->replayHoldSeconds() === 900, 'null replay_hours uses hold_minutes');

$appSource = file_get_contents(__DIR__ . '/../lib/Application.php') ?: '';
$assert(!str_contains($appSource, 'if ($scheduled)'), 'scheduled runs respect NWS replay hold');
$assert(str_contains($appSource, 'replayHoldSeconds'), 'Application uses replay hold seconds');

$audioSource = file_get_contents(__DIR__ . '/../lib/AudioPlayer.php') ?: '';
$assert(!str_contains($audioSource, 'sudo asterisk'), 'AudioPlayer uses asterisk CLI without sudo');
$astSource = file_get_contents(__DIR__ . '/../lib/AsteriskControl.php') ?: '';
$assert(str_contains($astSource, 'Shell::asteriskRx'), 'AsteriskControl uses Shell::asteriskRx');
$serviceSource = file_get_contents(__DIR__ . '/../etc/systemd/system/cap-alert.service') ?: '';
$assert(str_contains($serviceSource, 'User=asterisk'), 'systemd service runs as asterisk');
$capWarnBin = file_get_contents(__DIR__ . '/../bin/cap-alert') ?: '';
$assert(str_contains($capWarnBin, 'sudo -u'), 'cap-alert wrapper drops from root to asterisk');

$gga = '$GPGGA,123519,4807.038,N,01131.000,E,1,08,0.9,545.4,M,46.9,M,,*47';
$ggaFix = GpsReader::decodeGgaLine($gga, 3);
$assert(is_array($ggaFix), 'GpsReader decodes valid GGA sentence');
$assert($ggaFix !== null && abs($ggaFix[0] - 48.1173) < 0.001, 'GpsReader GGA latitude');
$assert($ggaFix !== null && abs($ggaFix[1] - 11.5167) < 0.001, 'GpsReader GGA longitude');
$assert(GpsReader::decodeGgaLine($gga, 9) === null, 'GpsReader rejects low satellite count');

$tpv = [
    'class' => 'TPV',
    'mode' => 3,
    'lat' => 48.117,
    'lon' => 11.517,
    'time' => gmdate('c'),
    'satellites' => 8,
];
$assert(GpsReader::validateGpsdTpv($tpv, 120, 3), 'GpsReader accepts fresh gpsd TPV');
$stale = $tpv;
$stale['time'] = gmdate('c', time() - 600);
$assert(!GpsReader::validateGpsdTpv($stale, 120, 3), 'GpsReader rejects stale gpsd TPV');
$missingTime = $tpv;
unset($missingTime['time']);
$assert(!GpsReader::validateGpsdTpv($missingTime, 120, 3), 'GpsReader rejects missing gpsd timestamp');
$assert(GpsReader::validateGpsdTpv($missingTime, 0, 3), 'GpsReader allows missing time when age check disabled');
$assert(isset(Config::defaults()['gps']['enabled']), 'gps.enabled default defined');
$ownership = file_get_contents(__DIR__ . '/set-cap-alert-ownership.sh') ?: '';
$assert(str_contains($ownership, 'chown "root:$AST_USER" "$ETC_DIR"'), 'ownership script sets /etc/cap-alert group');
$assert(str_contains($ownership, 'touch "$LOG/cap-alert.log"'), 'ownership script seeds primary log file');
$assert(str_contains($ownership, 'find "$LOG" -type f -exec chmod 640'), 'ownership script chmods log files 640');

$logrotate = file_get_contents(__DIR__ . '/../etc/logrotate.d/cap-alert') ?: '';
$assert(str_contains($logrotate, 'create 640 asterisk asterisk'), 'logrotate recreates logs as asterisk');
$assert(str_contains($logrotate, 'su asterisk asterisk'), 'logrotate runs as asterisk');

$serviceSource = file_get_contents(__DIR__ . '/../etc/systemd/system/cap-alert.service') ?: '';
$assert(str_contains($serviceSource, 'StandardOutput=journal'), 'systemd unit logs stdout to journal');
$assert(str_contains($serviceSource, 'ExecStartPre=+/usr/lib/cap-alert/set-cap-alert-ownership'), 'systemd ensures ownership before run');

$logTmp = sys_get_temp_dir() . '/cap-alert-logger-test-' . getmypid();
@mkdir($logTmp, 0755, true);
$writableLogger = new Logger(new Config([
    'node' => '1',
    'lat' => '1',
    'lon' => '1',
    'paths' => ['log_dir' => $logTmp],
]));
$writableLogger->log('ok-entry');
$assert(is_file($writableLogger->logFilePath()), 'Logger creates primary log when writable');
$assert(str_contains((string) file_get_contents($writableLogger->logFilePath()), 'ok-entry'), 'Logger appends status line');

$blocked = $logTmp . '/blocked';
@mkdir($blocked, 0555, true);
@chmod($blocked, 0555);
$fallbackLogger = new Logger(new Config([
    'node' => '1',
    'lat' => '1',
    'lon' => '1',
    'paths' => ['log_dir' => $blocked],
]));
ob_start();
$fallbackLogger->log('fallback-entry');
$warnOut = ob_get_clean();
$assert(!str_contains((string) $warnOut, 'Warning'), 'Logger does not emit PHP warnings on unwritable log');
$assert(str_contains($fallbackLogger->logFilePath(), sys_get_temp_dir()), 'Logger falls back to temp log dir');
@chmod($blocked, 0755);
@exec('rm -rf ' . escapeshellarg($logTmp));

$doctorSource = file_get_contents(__DIR__ . '/../lib/Doctor.php') ?: '';
$assert(str_contains($doctorSource, "get('earthquake.enabled') === true"), 'doctor skips disabled earthquake cache check');

$swJson = file_get_contents(__DIR__ . '/../test/fixtures/swpc-alerts.json') ?: '';
$swAlerts = SpaceWeatherParser::parseCollection($swJson);
$assert(count($swAlerts) === 2, 'SpaceWeatherParser parses fixture');
$assert($swAlerts[0]['product_id'] === 'ALTK07', 'SpaceWeatherParser orders newest first');
$assert($swAlerts[0]['message_type'] === 'alert', 'SpaceWeatherParser resolves alert message type');
$assert($swAlerts[0]['geomagnetic_scale'] === 3, 'SpaceWeatherParser extracts geomagnetic scale');
$assert($swAlerts[1]['message_type'] === 'summary', 'SpaceWeatherParser resolves summary message type');
$assert($swAlerts[1]['solar_radiation_scale'] === 1, 'SpaceWeatherParser extracts solar radiation scale');
$assert(str_contains($swAlerts[0]['tts_text'], 'Geomagnetic'), 'SpaceWeatherParser builds TTS text');

$voJson = file_get_contents(__DIR__ . '/../test/fixtures/usgs-vona.json') ?: '';
$voNotices = VolcanoParser::parseCollection($voJson, 19.42, -155.29);
$assert(count($voNotices) === 1, 'VolcanoParser parses fixture');
$assert($voNotices[0]['vnum'] === '332010', 'VolcanoParser reads vnum');
$assert($voNotices[0]['announcement_key'] === 'test-vona-1', 'VolcanoParser uses notice id as key');
$assert(
    $voNotices[0]['distance_miles'] !== null && (int) $voNotices[0]['distance_miles'] < 15,
    'VolcanoParser computes distance from PSN coords'
);
$assert(str_contains(VolcanoParser::ttsText($voNotices[0]), 'Volcano notice for Kilauea'), 'VolcanoParser builds TTS text');
$assert(VolcanoParser::colorRank('red') > VolcanoParser::colorRank('orange'), 'VolcanoParser ranks colors by severity');
$voLatest = VolcanoParser::latestPerVolcano([
    ['vnum' => 'x', 'issued' => 100, 'color_code' => 'orange'],
    ['vnum' => 'x', 'issued' => 200, 'color_code' => 'yellow'],
]);
$assert(count($voLatest) === 1 && (int) $voLatest[0]['issued'] === 200, 'VolcanoParser keeps newest notice per volcano');

$swMonSource = file_get_contents(__DIR__ . '/../lib/SpaceWeatherMonitor.php') ?: '';
$assert(str_contains($swMonSource, 'maybeSeedHistory'), 'space weather seeds history on first enable');
$assert(str_contains($swMonSource, 'SeenLog::append'), 'space weather marks seen after playback');
$voMonSource = file_get_contents(__DIR__ . '/../lib/VolcanoMonitor.php') ?: '';
$assert(str_contains($voMonSource, 'maybeSeedHistory'), 'volcano seeds history on first enable');
$assert(str_contains($voMonSource, 'SeenLog::append'), 'volcano marks seen after playback');
$assert(str_contains($cycloneSource, 'maybeSeedHistory'), 'cyclone seeds history on first enable');
$assert(str_contains($soundSource, 'writeCache($lookup, $ulaw)'), 'SoundLibrary caches generated TTS clips');

$assert(isset(Config::defaults()['space_weather']), 'space weather config defaults defined');
$assert(isset(Config::defaults()['volcano']), 'volcano config defaults defined');
$assert(isset(Config::defaults()['paths']['spaceweather_cache']), 'space weather cache path defined');
$assert(isset(Config::defaults()['paths']['volcano_cache']), 'volcano cache path defined');
$assert(Config::defaults()['cyclone']['announce_history_on_enable'] === false, 'cyclone history seeding default defined');
$assert(Config::defaults()['cyclone']['feed'] === 'all', 'cyclone default feed is all basins');
$assert(Config::defaults()['quiet_hours_window']['announce_held_on_end'] === true, 'quiet hours catch-up default enabled');
$assert(isset(Config::defaults()['paths']['quiet_hours_held_file']), 'quiet hours held path defined');

$swRowJson = json_encode([
    ['ALTK07', '2026-05-01', '12:34:00', 'ALERT: Geomagnetic K-index of 7', "ALERT: Geomagnetic K-index of 7\nNOAA Scale: G3 - Strong"],
]);
$swRows = SpaceWeatherParser::parseCollection((string) $swRowJson);
$assert(count($swRows) === 1 && $swRows[0]['geomagnetic_scale'] === 3, 'SpaceWeatherParser accepts legacy row arrays');
$swObjJson = json_encode([
    [
        'product_id' => 'ALTK07',
        'issue_datetime' => '2026-05-01 12:34:00',
        'title' => 'ALERT: Geomagnetic K-index of 7',
        'message' => "ALERT: Geomagnetic K-index of 7\nNOAA Scale: G3 - Strong",
    ],
]);
$swMixed = SpaceWeatherParser::parseCollection((string) json_encode([
    json_decode((string) $swRowJson, true)[0],
    json_decode((string) $swObjJson, true)[0],
]));
$assert(count($swMixed) === 1, 'SpaceWeatherParser dedupes row and object with same key');
$assert(
    ($swRows[0]['announcement_key'] ?? '') === 'ALTK07:2026-05-01 12:34:00',
    'SpaceWeatherParser row key matches object format'
);

$collapsed = AlertDedup::process([
    ['event' => 'Flood Warning', 'sent' => 200, 'county_codes' => ['TXZ001']],
    ['event' => 'Flood Warning', 'sent' => 100, 'county_codes' => ['TXZ001', 'TXZ002']],
], new Config(['filtering' => ['collapse_superseded' => true]]));
$assert(count($collapsed) === 1, 'AlertDedup collapses overlapping superseded alerts');
$assert(
    in_array('TXZ002', $collapsed[0]['county_codes'] ?? [], true),
    'AlertDedup unions counties from superseded alert into winner'
);

$assert(str_contains($appSource, 'shouldAnnounceHeldAlerts'), 'Application announces quiet-hours held alerts');
$assert(str_contains($appSource, 'holdAlertsForQuietHours'), 'Application holds muted alerts for catch-up');
$assert(
    preg_match(
        '/function holdAlertsForQuietHours.*?quiet_hours_held_file.*?events_file.*?alert_signature_file/s',
        $appSource
    ) === 1,
    'Application writes held record before observation baselines'
);
$assert(
    str_contains($appSource, 'pendingQuietHoursHoldClear'),
    'Application tracks pending quiet-hours hold clear after enqueue'
);
$assert(
    preg_match(
        '/\$flushed = \$this->queue->flush\(.*?\);\s*if \(\$flushed && \$this->pendingQuietHoursHoldClear\) \{\s*\$this->clearQuietHoursHeld\(\);/s',
        $appSource
    ) === 1,
    'Application clears quiet-hours hold only after successful flush of queued announce'
);
$assert(
    !preg_match(
        '/queue->flush\(.*?\);\s*\$this->clearQuietHoursHeld\(\);/s',
        $appSource
    ),
    'Application does not unconditionally clear quiet-hours hold after flush'
);
$queueSource = file_get_contents(__DIR__ . '/../lib/PlaybackQueue.php') ?: '';
$assert(str_contains($queueSource, 'return $ok;'), 'PlaybackQueue flush reports playback success');
$audioSource = file_get_contents(__DIR__ . '/../lib/AudioPlayer.php') ?: '';
$assert(str_contains($audioSource, 'function play(') && str_contains($audioSource, 'return false;'), 'AudioPlayer play reports failures');
$assert(
    str_contains($appSource, 'Prefer signatures when present'),
    'Application prefers signatures over event CSV for change detection'
);
$assert(str_contains($nwsSource, 'featureTouchesZones'), 'NwsClient carries forward alerts for failed zones');
$assert(str_contains($nwsSource, 'featureIsExpired'), 'NwsClient skips expired carried features');
$stateSource = file_get_contents(__DIR__ . '/../lib/StateFile.php') ?: '';
$assert(str_contains($stateSource, 'fsync'), 'StateFile fsyncs before rename');
$assert(str_contains($stateSource, '=== $expected'), 'StateFile rejects short fwrite');
$cycloneSource = file_get_contents(__DIR__ . '/../lib/CycloneMonitor.php') ?: '';
$assert(str_contains($cycloneSource, 'storms_by_feed'), 'CycloneMonitor preserves storms per feed');
$assert(str_contains($cycloneSource, 'failedFeeds'), 'CycloneMonitor carries storms for failed feeds');
$assert(str_contains($cycloneSource, 'Nearly stationary|Meandering|Stationary'), 'CycloneMonitor omits Moving prefix for stationary/meandering');
$assert(str_contains($cycloneSource, 'yearExplicit'), 'CycloneMonitor resolves yearless advisories against pubdate');
$writeConfig = file_get_contents(__DIR__ . '/../scripts/write-config-from-debconf.sh') ?: '';
$assert(str_contains($writeConfig, '"All basins") echo "all"'), 'debconf All basins maps to all');
$assert(
    str_contains($cycloneSource, "resolveFeedPaths((string) \$this->config->get('cyclone.feed"),
    'CycloneMonitor expands configured feed before polling'
);

if ($failures > 0) {
    fwrite(STDERR, "ci-unit: $failures failure(s)\n");
    exit(1);
}

echo "ci-unit: OK\n";
