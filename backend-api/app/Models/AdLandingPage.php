<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AdLandingPage extends Model
{
    protected $fillable = ['account_id', 'fingerprint', 'slug', 'content'];

    protected $casts = ['content' => 'array'];

    public function publicLink(): array
    {
        return [
            'id' => $this->id,
            'url' => route('ads.landing', ['slug' => $this->slug]),
            'headline' => $this->content['headline'],
            'brand' => $this->content['brand'],
        ];
    }
}
