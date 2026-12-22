<?php

namespace App\Services\Ai;

use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/** Only accept a file previously uploaded through this client's social media picker. */
final class AdReferenceImage
{
    public static function read(int $tenant, string $path): array
    {
        $invalid = ValidationException::withMessages(['image_path' => 'Upload a JPEG, PNG or WebP photo for this account (up to 8 MB and 16 megapixels).']);
        if (!preg_match('~^social-media/'.$tenant.'/[a-f0-9-]{36}\.(?:jpg|jpeg|png|webp)$~D', $path)) {
            throw $invalid;
        }

        $disk = Storage::disk(config('social.media.disk', 'public'));
        if (!$disk->exists($path) || $disk->size($path) > 8 * 1024 * 1024) {
            throw $invalid;
        }
        $bytes = $disk->get($path);
        $info = $bytes ? @getimagesizefromstring($bytes) : false;
        if (!$info || !in_array($info['mime'], ['image/jpeg', 'image/png', 'image/webp'], true)
            || $info[0] * $info[1] > 16000000 || min($info[0], $info[1]) < 1) {
            throw $invalid;
        }

        // Resize a private copy for vision. The ad retains the original upload.
        if (function_exists('imagecreatefromstring') && function_exists('imagejpeg')) {
            $original = @imagecreatefromstring($bytes);
            if (!$original) {
                throw $invalid;
            }
            $scale = min(1, 1536 / max($info[0], $info[1]));
            $width = max(1, (int) round($info[0] * $scale));
            $height = max(1, (int) round($info[1] * $scale));
            $copy = imagecreatetruecolor($width, $height);
            imagefill($copy, 0, 0, imagecolorallocate($copy, 255, 255, 255));
            imagecopyresampled($copy, $original, 0, 0, 0, 0, $width, $height, $info[0], $info[1]);
            ob_start();
            try {
                imagejpeg($copy, null, 88);
                $bytes = ob_get_contents();
            } finally {
                ob_end_clean();
            }
            $info['mime'] = 'image/jpeg';
        } elseif (max($info[0], $info[1]) > 1536) {
            throw ValidationException::withMessages(['image_path' => 'Choose an image up to 1536 pixels per side or enable GD on the server.']);
        }
        if (!$bytes || strlen($bytes) > 3 * 1024 * 1024) {
            throw $invalid;
        }
        return ['mime' => $info['mime'], 'data' => base64_encode($bytes)];
    }
}
