<?php

declare(strict_types=1);

namespace CapAlert;

final class TtsEngine
{
    private static ?bool $supportsLengthScale = null;

    public function __construct(
        private readonly Config $config,
        private readonly Logger $logger,
    ) {
    }

    public function synthesize(string $text, string $ulawFile, string $textFile, string $label = ''): ?string
    {
        if (trim($text) === '') {
            return null;
        }

        $prefix = $label !== '' ? "$label " : '';
        $tmpWav = preg_replace('/\.ulaw$/', '.wav', $ulawFile);
        if ($tmpWav === $ulawFile) {
            $tmpWav .= '.wav';
        }

        $key = (string) $this->config->get('tts_key');
        if ($key !== '') {
            $this->logger->line("{$prefix}TTS via VoiceRSS");
            $voice = new VoiceRss();
            $response = $voice->speech([
                'key' => $key,
                'src' => $text,
                'hl' => 'en-us',
                'v' => 'Amy',
                'r' => '0',
                'f' => '8khz_16bit_mono',
                'c' => 'wav',
            ]);
            if ($response['error'] === null && $response['response'] !== null) {
                if (file_put_contents($tmpWav, $response['response']) !== false
                    && Shell::toUlaw($tmpWav, $ulawFile)) {
                    file_put_contents($textFile, $text);
                    @unlink($tmpWav);
                    return $ulawFile;
                }
            }
            $this->logger->line("{$prefix}VoiceRSS failed: " . ($response['error'] ?? 'write error'));
        }

        if (Shell::commandExists('asl-tts')) {
            $result = $this->synthesizeAslTts($text, $ulawFile, $textFile, $prefix);
            if ($result !== null) {
                @unlink($tmpWav);
                return $result;
            }
        }

        if (Shell::commandExists('espeak-ng')) {
            $this->logger->line("{$prefix}TTS via espeak-ng");
            $cmd = 'espeak-ng -w ' . escapeshellarg($tmpWav) . ' ' . escapeshellarg($text);
            exec($cmd, $output, $code);
            if ($code === 0 && Shell::toUlaw($tmpWav, $ulawFile)) {
                file_put_contents($textFile, $text);
                @unlink($tmpWav);
                return $ulawFile;
            }
            $this->logger->line("{$prefix}espeak-ng failed (exit $code)");
        }

        @unlink($tmpWav);
        $this->logger->line("{$prefix}No TTS backend available");
        return null;
    }

    /**
     * Whether asl-tts help documents -l (length_scale). asl3-tts releases
     * 1.0.x-2.0 are bash (no -l; -v is always prefixed with /var/lib/piper-tts);
     * 3.0+ is the Python rewrite with both -l and path-capable -v, so this probe
     * also tells us whether absolute -v paths are accepted.
     */
    public static function aslTtsSupportsLengthScale(?string $binary = null): bool
    {
        if (self::$supportsLengthScale !== null && $binary === null) {
            return self::$supportsLengthScale;
        }

        $bin = $binary ?? 'asl-tts';
        $help = [];
        $code = 0;
        exec(escapeshellcmd($bin) . ' -h 2>&1', $help, $code);
        $text = strtolower(implode("\n", $help));
        $supported = str_contains($text, '-l ') || str_contains($text, 'length_scale');
        if ($binary === null) {
            self::$supportsLengthScale = $supported;
        }

        return $supported;
    }

    /** @internal testing */
    public static function resetLengthScaleCache(): void
    {
        self::$supportsLengthScale = null;
    }

    private function synthesizeAslTts(string $text, string $ulawFile, string $textFile, string $prefix): ?string
    {
        $voicesDir = TtsVoices::voicesDir(
            is_string($this->config->get('tts_voices_dir')) ? (string) $this->config->get('tts_voices_dir') : null
        );
        $configuredVoice = (string) $this->config->get('tts_voice', '');
        $useCliDefault = TtsVoices::shouldUseCliDefault($configuredVoice, $voicesDir);
        [$cliVoice, $warning] = TtsVoices::pick($configuredVoice, $voicesDir);
        if ($warning !== null) {
            $this->logger->line("{$prefix}$warning");
        }

        if (!$useCliDefault && $cliVoice !== 'custom' && !TtsVoices::isAvailable($cliVoice, $voicesDir)) {
            $expected = TtsVoices::modelPath($cliVoice, $voicesDir) ?? $cliVoice;
            $this->logger->line("{$prefix}asl-tts voice missing: $expected (+ .json)");
            return null;
        }

        // Prefer relative -v under DEFAULT_VOICES_DIR (works on bash asl-tts and
        // 3.0+); absolute -v only on 3.0+ builds; always verify model+sidecar.
        $voiceArg = $cliVoice;
        if (!$useCliDefault && $cliVoice !== 'custom') {
            $resolved = TtsVoices::cliVoiceArg($cliVoice, $voicesDir, self::aslTtsSupportsLengthScale());
            if ($resolved === null) {
                $abs = TtsVoices::modelPath($cliVoice, $voicesDir) ?? $cliVoice;
                $this->logger->line(
                    "{$prefix}asl-tts cannot load $abs (+ .json) from "
                    . TtsVoices::DEFAULT_VOICES_DIR
                    . ' (missing or different file); skipping asl-tts'
                );
                return null;
            }
            $voiceArg = $resolved;
        }

        $this->logger->line($useCliDefault
            ? "{$prefix}TTS via asl-tts (default voice)"
            : "{$prefix}TTS via asl-tts ($cliVoice)");
        $ulBase = preg_replace('/\.ulaw$/', '', $ulawFile) ?? $ulawFile;
        $node = Shell::sanitizeNodeId((string) $this->config->get('node'));
        $cmd = 'asl-tts -n ' . escapeshellarg($node)
            . ' -t ' . escapeshellarg($text)
            . ' -f ' . escapeshellarg($ulBase);
        if (!$useCliDefault) {
            $cmd .= ' -v ' . escapeshellarg($voiceArg);
        }

        $speed = (float) $this->config->get('tts_speed', 1.0);
        if ($speed <= 0.0 || !is_finite($speed)) {
            $speed = 1.0;
        }
        // Sane range for Piper length_scale (guards typos like 100 or 0.0001).
        $speed = max(0.25, min(4.0, $speed));
        if (abs($speed - 1.0) > 1e-6) {
            if (self::aslTtsSupportsLengthScale()) {
                $cmd .= ' -l ' . escapeshellarg((string) $speed);
            } else {
                $this->logger->line("{$prefix}asl-tts does not support -l; ignoring tts_speed=$speed");
            }
        }

        $output = [];
        $code = 0;
        exec($cmd . ' 2>&1', $output, $code);
        if ($code !== 0) {
            $detail = trim(implode(' ', $output));
            $this->logger->line("{$prefix}asl-tts failed (exit $code)" . ($detail !== '' ? ": $detail" : ''));
            return null;
        }

        $aslUl = "$ulBase.ul";
        if (is_file($aslUl) && Shell::toUlaw($aslUl, $ulawFile)) {
            @unlink($aslUl);
            file_put_contents($textFile, $text);
            return $ulawFile;
        }
        if (is_file($ulawFile) && filesize($ulawFile) > 0) {
            file_put_contents($textFile, $text);
            return $ulawFile;
        }

        $this->logger->line("{$prefix}asl-tts produced no usable output");
        return null;
    }
}
