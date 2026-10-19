<?php

namespace App\Models\Education;

use Illuminate\Database\Eloquent\Model;

/** Per-account alert switches and messages (2026-10-19); see EducationAlertService::DEFAULTS. */
class EducationAlertSetting extends Model
{
    protected $table = 'education_alert_settings';

    protected $fillable = ['account_id', 'settings'];

    protected function casts(): array
    {
        return ['settings' => 'array'];
    }
}
