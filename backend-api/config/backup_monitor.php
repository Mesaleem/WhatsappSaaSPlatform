<?php

return [
    'file' => env('BACKUP_MONITOR_FILE'),
    'max_hours' => max(1, (int) env('BACKUP_MAX_AGE_HOURS', 30)),
];
