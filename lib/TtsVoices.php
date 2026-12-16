<?php

declare(strict_types=1);

namespace CapAlert;

/**
 * Piper voice resolution for asl-tts (ASL3 / SkywarnPlus-NG conventions).
 */
final class TtsVoices
{
    public const DEFAULT_VOICE = 'en_US-norman-medium.onnx';
    public const LEGACY_DEFAULT_VOICE = 'en_US-amy-low.onnx';
    public const DEFAULT_VOICES_DIR = '/var/lib/piper-tts';

    /** @var array<string, ?string> */
    private const PRESETS = [
        'male' => self::DEFAULT_VOICE,
        'female' => 'en_US-kristin-medium.onnx',
        'custom' => null,
    ];

    /** @var array<string, list<string>> */
    private const SOFT_FALLBACKS = [
        'male' => [self::DEFAULT_VOICE, self::LEGACY_DEFAULT_VOICE],
        self::DEFAULT_VOICE => [self::LEGACY_DEFAULT_VOICE],
        'en_US-norman-medium' => [self::LEGACY_DEFAULT_VOICE],
        self::LEGACY_DEFAULT_VOICE => [self::DEFAULT_VOICE],
        'en_US-amy-low' => [self::DEFAULT_VOICE],
    ];

    public static function voicesDir(?string $configured = null): string
    {
        $dir = trim((string) $configured);
        return $dir !== '' ? $dir : self::DEFAULT_VOICES_DIR;
    }

    public static function normalize(string $voice): string
    {
        $raw = trim($voice);
        if ($raw === '') {
            return self::DEFAULT_VOICE;
        }
        $key = strtolower($raw);
        if (array_key_exists($key, self::PRESETS)) {
            return $key;
        }

        return $raw;
    }

    public static function modelFilename(string $voice): ?string
    {
        $name = self::normalize($voice);
        if (array_key_exists($name, self::PRESETS)) {
            return self::PRESETS[$name];
        }
        if (str_ends_with($name, '.onnx')) {
            return $name;
        }

        return $name . '.onnx';
    }

    public static function modelPath(string $voice, ?string $voicesDir = null): ?string
    {
        $filename = self::modelFilename($voice);
        if ($filename === null) {
            return null;
        }
        // Absolute model paths stay absolute (custom install layouts).
        if (str_starts_with($filename, '/')) {
            return $filename;
        }

        return rtrim(self::voicesDir($voicesDir), '/') . '/' . $filename;
    }

    /**
     * Relative path under DEFAULT_VOICES_DIR for legacy asl-tts -v
     * (bash joins /var/lib/piper-tts/$VOICE and preserves subdirs).
     */
    public static function legacyRelativeVoiceArg(string $absModelPath): string
    {
        return self::relativeUnderDefaultDir($absModelPath) ?? basename($absModelPath);
    }

    /**
     * Path of a model relative to DEFAULT_VOICES_DIR, or null when outside it.
     * Resolves symlinked directories (e.g. /var/lib/piper-tts -> /opt/voices)
     * so subdirectories are preserved through aliases.
     */
    public static function relativeUnderDefaultDir(string $absModelPath): ?string
    {
        $defaultPrefix = rtrim(self::DEFAULT_VOICES_DIR, '/') . '/';
        if (str_starts_with($absModelPath, $defaultPrefix)) {
            return substr($absModelPath, strlen($defaultPrefix));
        }

        $realDefault = realpath(self::DEFAULT_VOICES_DIR);
        $realModel = realpath($absModelPath);
        if ($realDefault === false || $realModel === false) {
            return null;
        }
        $realPrefix = rtrim($realDefault, '/') . '/';
        if (str_starts_with($realModel, $realPrefix)) {
            return substr($realModel, strlen($realPrefix));
        }

        return null;
    }

    /**
     * Whether $relative under DEFAULT_VOICES_DIR resolves to the same model AND
     * sidecar as $abs (Piper reads the .onnx.json next to the model it is given).
     */
    private static function pairMatchesDefaultDir(string $abs, string $relative): bool
    {
        $legacy = rtrim(self::DEFAULT_VOICES_DIR, '/') . '/' . $relative;
        if (!self::readableFile($abs) || !self::readableFile($abs . '.json')
            || !self::readableFile($legacy) || !self::readableFile($legacy . '.json')
        ) {
            return false;
        }
        $modelA = realpath($abs);
        $modelB = realpath($legacy);
        $jsonA = realpath($abs . '.json');
        $jsonB = realpath($legacy . '.json');

        return $modelA !== false && $modelA === $modelB
            && $jsonA !== false && $jsonA === $jsonB;
    }

    /**
     * Whether legacy asl-tts will load the same model+sidecar as $voice under voicesDir.
     */
    public static function isAvailableForLegacyAslTts(string $voice, ?string $voicesDir = null): bool
    {
        // Same decision the engine makes for a legacy (path-incapable) CLI.
        return self::cliVoiceArg($voice, $voicesDir, false) !== null;
    }

    /**
     * Value for asl-tts -v, or null when this CLI cannot load the selected model.
     *
     * - Under DEFAULT_VOICES_DIR (directly): relative path (works on every build).
     * - Aliased into DEFAULT_VOICES_DIR (symlinks): relative path only when model
     *   and sidecar both resolve to the same files there.
     * - Elsewhere: absolute path on 3.0+ builds (resolve_model accepts paths);
     *   legacy builds fall back to the basename only if the pair matches.
     */
    public static function cliVoiceArg(string $cliVoice, ?string $voicesDir, bool $cliAcceptsPaths): ?string
    {
        $abs = self::modelPath($cliVoice, $voicesDir);
        if ($abs === null) {
            return $cliVoice; // custom
        }
        if (!self::readableFile($abs) || !self::readableFile($abs . '.json')) {
            return null;
        }

        $defaultPrefix = rtrim(self::DEFAULT_VOICES_DIR, '/') . '/';
        if (str_starts_with($abs, $defaultPrefix)) {
            return substr($abs, strlen($defaultPrefix));
        }

        $relative = self::relativeUnderDefaultDir($abs);
        if ($relative !== null && self::pairMatchesDefaultDir($abs, $relative)) {
            return $relative;
        }
        if ($cliAcceptsPaths) {
            return $abs;
        }
        $base = basename($abs);

        return self::pairMatchesDefaultDir($abs, $base) ? $base : null;
    }

    /** Regular file the TTS process can open (is_file alone ignores permissions). */
    private static function readableFile(string $path): bool
    {
        return is_file($path) && is_readable($path);
    }

    public static function isAvailable(string $voice, ?string $voicesDir = null): bool
    {
        $path = self::modelPath($voice, $voicesDir);
        if ($path === null) {
            // custom → asl3-tts.conf resolves it
            return true;
        }
        $sidecar = $path . '.json';

        return self::readableFile($path) && self::readableFile($sidecar);
    }

    /**
     * Expand presets to .onnx filenames for asl-tts -v (pre-3.0 CLIs reject male/female).
     */
    public static function expandForCli(string $voice): string
    {
        $name = self::normalize($voice);
        if ($name === 'custom') {
            return 'custom';
        }
        $filename = self::modelFilename($name);

        return $filename ?? $name;
    }

    /**
     * Empty tts_voice with neither Norman nor Amy installed: omit -v so asl-tts
     * uses its own configured default (pre-1.0.5 behavior).
     */
    public static function shouldUseCliDefault(string $configured, ?string $voicesDir = null): bool
    {
        if (trim($configured) !== '') {
            return false;
        }
        [$cliVoice] = self::pick($configured, $voicesDir);

        return $cliVoice !== 'custom' && !self::isAvailable($cliVoice, $voicesDir);
    }

    /**
     * Pick a usable voice with Norman↔Amy soft fallbacks.
     *
     * @return array{0: string, 1: ?string} [cliVoice, warningOrNull]
     */
    public static function pick(string $configured, ?string $voicesDir = null): array
    {
        $requested = self::normalize($configured);
        if (self::isAvailable($requested, $voicesDir)) {
            return [self::expandForCli($requested), null];
        }

        foreach (self::SOFT_FALLBACKS[$requested] ?? [] as $alt) {
            if (self::isAvailable($alt, $voicesDir)) {
                $cli = self::expandForCli($alt);
                $warning = sprintf(
                    'Configured asl-tts voice %s unavailable; falling back to %s',
                    $requested,
                    $cli
                );

                return [$cli, $warning];
            }
        }

        return [self::expandForCli($requested), null];
    }
}
