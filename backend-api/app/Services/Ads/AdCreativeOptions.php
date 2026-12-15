<?php

namespace App\Services\Ads;

use Illuminate\Validation\ValidationException;

final class AdCreativeOptions
{
    public const EXPERIENCES = ['experience', 'collection', 'catalog'];

    public static function rules(): array
    {
        return [
            'creative.format' => ['sometimes', 'in:single,post,carousel,slideshow,experience,collection,catalog,flexible'],
            'creative.application_id' => ['required_if:objective,APP_PROMOTION', 'string', 'regex:/^[1-9]\d{0,29}$/D'],
            'creative.post_id' => ['required_if:creative.format,post', 'string', 'regex:/^[1-9]\d{0,29}$/D'],
            'creative.canvas_id' => ['required_if:creative.format,experience,collection,catalog', 'string', 'regex:/^[1-9]\d{0,29}$/D'],
            'creative.elements' => ['required_if:creative.format,collection', 'array', 'list', 'size:4'],
            'creative.elements.*' => ['required', 'string', 'distinct', 'regex:/^[1-9]\d{0,29}$/D'],
            'creative.cards' => ['required_if:creative.format,carousel', 'array', 'list', 'min:2', 'max:5'],
            'creative.cards.*' => ['array:image_url,headline,link_url'],
            'creative.cards.*.image_url' => ['required', 'string', 'url:https', 'max:2048'],
            'creative.cards.*.headline' => ['required', 'string', 'max:100'],
            'creative.cards.*.link_url' => ['nullable', 'string', 'url:https', 'max:2048'],
            'creative.assets' => ['required_if:creative.format,flexible', 'array', 'list', 'min:2', 'max:10'],
            'creative.assets.*' => ['required', 'string', 'distinct:ignore_case', 'regex:/^(image:[a-f0-9]{32}|video:[1-9]\d{0,29})$/iD'],
        ];
    }

    /** Validate all objective and asset combinations before creating a campaign. */
    public static function validate(array $data): void
    {
        $c = $data['creative'];
        $objective = $data['objective'];
        $format = $c['format'] ?? 'single';
        $placements = $data['placements'] ?? [];
        $allowed = match ($format) {
            'post' => ['ENGAGEMENT', 'AWARENESS'],
            'carousel' => ['TRAFFIC', 'SALES', 'AWARENESS', 'APP_PROMOTION', 'LEAD_GENERATION'],
            'collection', 'experience' => ['TRAFFIC', 'SALES', 'AWARENESS'],
            'catalog' => ['TRAFFIC', 'SALES'],
            'flexible' => ['SALES', 'APP_PROMOTION'],
            default => [$objective],
        };
        if (!in_array($objective, $allowed, true)) {
            self::fail('format', 'Choose an ad format available for this objective.');
        }
        if ($objective === 'APP_PROMOTION') {
            $store = $c['link_url'] ?? '';
            $host = strtolower((string) parse_url($store, PHP_URL_HOST));
            $path = (string) parse_url($store, PHP_URL_PATH);
            parse_str((string) parse_url($store, PHP_URL_QUERY), $query);
            $android = $host === 'play.google.com' && $path === '/store/apps/details' && is_string($query['id'] ?? null)
                && preg_match('/^[a-zA-Z0-9_]+(?:\.[a-zA-Z0-9_]+)+$/D', $query['id']);
            $ios = $host === 'apps.apple.com' && preg_match('~/app/(?:[^/]+/)?id[0-9]+/?$~D', $path);
            if ((!$android && !$ios) || parse_url($store, PHP_URL_SCHEME) !== 'https' || parse_url($store, PHP_URL_USER) !== null || parse_url($store, PHP_URL_PORT) !== null) {
                self::fail('link_url', 'Use the full HTTPS Google Play or Apple App Store listing URL.');
            }
            if (in_array('facebook_right_column', $placements, true)) {
                self::fail('format', 'App installs require mobile placements. Remove Facebook right column.');
            }
            if ($format === 'carousel' && count($c['cards']) < 3) {
                self::fail('cards', 'Use at least three cards for an app carousel.');
            }
        }
        if (in_array($format, ['collection', 'catalog'], true)
            && array_diff($placements, ['facebook_feed', 'facebook_reels', 'instagram_feed', 'instagram_stories'])) {
            self::fail('format', 'Use automatic placements or Facebook Feed, Reels, Instagram Feed or Stories for a collection.');
        }
        if (($objective === 'VIDEO_VIEWS' || $format === 'slideshow') && empty($c['video_url'])) {
            self::fail('video_url', 'Upload a video or create a slideshow first.');
        }
        if (in_array($format, ['experience', 'collection'], true) && empty($c['image_url']) && empty($c['video_url'])) {
            self::fail('image_url', 'Add the cover image or video for the Instant Experience.');
        }
        if (in_array($format, ['post', 'carousel', 'catalog', 'flexible'], true) && (!empty($c['image_url']) || !empty($c['video_url']))) {
            self::fail('format', 'Use the assets of the selected format only.');
        }
        if ($format === 'carousel' && in_array($objective, ['APP_PROMOTION', 'LEAD_GENERATION'], true)) {
            foreach ($c['cards'] as $card) {
                if (!empty($card['link_url']) && $card['link_url'] !== $c['link_url']) {
                    self::fail('cards', 'All cards must use the same form or store destination.');
                }
            }
        }
    }

    public static function thumbnails(array $creative): array
    {
        return array_map(fn ($id) => ['element_id' => $id, 'element_crops' => ['100x100' => [[0, 0], [100, 100]]]], $creative['elements']);
    }

    public static function flexible(array $creative): array
    {
        $group = [
            'texts' => [
                ['text_type' => 'primary_text', 'text' => $creative['primary_text']],
                ['text_type' => 'headline', 'text' => $creative['headline']],
            ],
            'call_to_action' => ['type' => $creative['call_to_action'], 'value' => ['link' => $creative['link_url']]],
        ];
        foreach ($creative['assets'] as $asset) {
            [$kind, $id] = explode(':', strtolower($asset));
            $group[$kind.'s'][] = [$kind === 'image' ? 'hash' : 'video_id' => $id];
        }
        return ['groups' => [$group]];
    }

    private static function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages(['creative.'.$field => $message]);
    }
}
