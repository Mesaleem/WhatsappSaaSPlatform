<?php

namespace App\Models\Education;

use Illuminate\Database\Eloquent\Model;

/** Per-account Education settings (2026-12-02): institute type and how parents pay. */
class EducationSetting extends Model
{
    public const TYPES = ['tuition', 'coaching', 'school', 'college'];

    protected $table = 'education_settings';

    protected $fillable = ['account_id', 'institution_type', 'upi_id', 'upi_name', 'receipt_note', 'enquiry_auto_reply'];

    protected function casts(): array
    {
        return ['enquiry_auto_reply' => 'boolean'];
    }

    public static function for(int $accountId): self
    {
        return self::query()->firstOrNew(['account_id' => $accountId], [
            'institution_type' => 'tuition', 'upi_id' => null, 'upi_name' => null, 'receipt_note' => null, 'enquiry_auto_reply' => true,
        ]);
    }

    /** @return array<string, mixed> */
    public function present(): array
    {
        return [
            'institution_type' => $this->institution_type ?? 'tuition',
            'upi_id' => $this->upi_id,
            'upi_name' => $this->upi_name,
            'receipt_note' => $this->receipt_note,
            'enquiry_auto_reply' => (bool) ($this->enquiry_auto_reply ?? true),
        ];
    }

    /** The public enquiry form's token, created (and the row saved) the first time it is needed. */
    public function enquiryToken(): string
    {
        if (! $this->enquiry_token) {
            $this->forceFill(['enquiry_token' => \Illuminate\Support\Str::random(40)])->save();
        }

        return (string) $this->enquiry_token;
    }
}
