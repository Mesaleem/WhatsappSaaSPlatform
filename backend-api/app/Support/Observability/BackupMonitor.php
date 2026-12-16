<?php

namespace App\Support\Observability;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

final class BackupMonitor
{
    public static function status(): array
    {
        $path = config('backup_monitor.file');
        if (!$path) {
            return ['state' => 'unconfigured'];
        }
        if (!is_file($path) || !is_readable($path) || !@filesize($path) || !($mtime = @filemtime($path))) {
            return ['state' => 'missing or empty'];
        }

        $age = time() - $mtime;
        return [
            'state' => $age < -300 ? 'invalid timestamp' : ($age > 3600 * config('backup_monitor.max_hours') ? 'stale' : 'recent'),
            'modified' => gmdate('c', $mtime),
        ];
    }

    public static function check(): void
    {
        $snapshot = self::status();
        if (in_array($snapshot['state'], ['unconfigured', 'recent'], true)) {
            Cache::forget('ops:backup:alert');
        } elseif (Cache::add('ops:backup:alert', true, 21600)) {
            Log::warning('Backup file needs attention', $snapshot);
        }
    }
}
