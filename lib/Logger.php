<?php

declare(strict_types=1);

namespace CapAlert;

final class Logger
{
    private string $logFile;

    public function __construct(Config $config)
    {
        $dir = $config->path('log_dir');
        $this->logFile = $this->resolveWritableLogFile($dir);
    }

    public function line(string $message): void
    {
        echo date('Y-m-d H:i:s') . " $message\n";
    }

    public function log(string $status): void
    {
        $status = str_replace(',', ' ', $status);
        $line = date('Y-m-d H:i:s') . ",$status\n";
        if (@file_put_contents($this->logFile, $line, FILE_APPEND | LOCK_EX) === false) {
            // Avoid PHP warnings on stdout when the primary log is unwritable.
            $fallback = sys_get_temp_dir() . '/cap-alert/cap-alert.log';
            $fallbackDir = dirname($fallback);
            if (!is_dir($fallbackDir)) {
                @mkdir($fallbackDir, 0755, true);
            }
            @file_put_contents($fallback, $line, FILE_APPEND | LOCK_EX);
            $this->logFile = $fallback;
        }
    }

    public function archive(string $sourcePath): void
    {
        if (!is_file($sourcePath)) {
            return;
        }
        $dest = dirname($this->logFile) . '/archive.log';
        $header = "\n===== " . date('Y-m-d H:i:s') . " ===== " . basename($sourcePath) . " =====\n";
        @file_put_contents($dest, $header . (string) file_get_contents($sourcePath) . "\n", FILE_APPEND);
    }

    /** Exposed for tests. */
    public function logFilePath(): string
    {
        return $this->logFile;
    }

    private function resolveWritableLogFile(string $dir): string
    {
        $candidates = [$dir];
        $tmp = sys_get_temp_dir() . '/cap-alert';
        if ($dir !== $tmp) {
            $candidates[] = $tmp;
        }

        foreach ($candidates as $candidate) {
            if (!$this->ensureWritableDir($candidate)) {
                continue;
            }
            $file = $candidate . '/cap-alert.log';
            if ($this->ensureWritableFile($file)) {
                return $file;
            }
        }

        return $tmp . '/cap-alert.log';
    }

    private function ensureWritableDir(string $dir): bool
    {
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            return false;
        }

        return is_writable($dir);
    }

    private function ensureWritableFile(string $file): bool
    {
        if (is_file($file)) {
            return is_writable($file);
        }

        return @touch($file) && is_writable($file);
    }
}
