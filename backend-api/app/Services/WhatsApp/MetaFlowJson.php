<?php

namespace App\Services\WhatsApp;

/**
 * Checks a Meta WhatsApp Flow JSON before it goes to Meta (2026-10-18), so the client sees plain
 * mistakes at once instead of a Meta error later -- Meta still runs its own full validation on
 * upload (MetaFlowService::upload). The rules here are the structural ones every flow must meet:
 *
 *  - a "version" and a non-empty "screens" list;
 *  - each screen has a unique id of letters and underscores (not the reserved "SUCCESS"), a
 *    SingleColumnLayout with children;
 *  - at least one screen is "terminal", and every terminal screen has a Footer whose action is
 *    "complete";
 *  - every "navigate" action points at a screen that exists.
 *
 * Flows that need a data endpoint (data_api_version / data_exchange) are refused: journeys open
 * flows with flow_action "navigate" only (WhatsAppJourneyEngine).
 */
final class MetaFlowJson
{
    /** The Flow JSON version WapHub writes (AI drafts, the blank starter). */
    public const VERSION = '6.3';

    /**
     * @param  mixed  $json  decoded Flow JSON
     * @return array{errors: list<string>, first_screen: ?string, screens: list<string>}
     */
    public static function check(mixed $json): array
    {
        $errors = [];
        if (! is_array($json)) {
            return ['errors' => ['The flow is not valid JSON.'], 'first_screen' => null, 'screens' => []];
        }

        if (! is_string($json['version'] ?? null) || trim($json['version']) === '') {
            $errors[] = 'Add the Flow JSON "version" (for example "'.self::VERSION.'").';
        }
        if (isset($json['data_api_version']) || isset($json['routing_model'])) {
            $errors[] = 'This flow needs a data endpoint (data_api_version / routing_model). Journeys open flows without an endpoint, so remove them and pass data between screens instead.';
        }

        $screens = $json['screens'] ?? null;
        if (! is_array($screens) || $screens === [] || ! array_is_list($screens)) {
            $errors[] = 'Add at least one screen in "screens".';

            return ['errors' => $errors, 'first_screen' => null, 'screens' => []];
        }

        $ids = [];
        foreach ($screens as $i => $screen) {
            $id = is_array($screen) ? ($screen['id'] ?? null) : null;
            $label = is_string($id) ? $id : 'screen '.($i + 1);
            if (! is_string($id) || preg_match('/^[A-Za-z_]+$/', $id) !== 1) {
                $errors[] = "{$label}: a screen id may use only letters and underscores.";
            } elseif ($id === 'SUCCESS') {
                $errors[] = 'SUCCESS is a reserved screen id; use another name.';
            } elseif (in_array($id, $ids, true)) {
                $errors[] = "{$id}: two screens have this id.";
            }
            if (is_string($id)) {
                $ids[] = $id;
            }
            if (! is_array($screen)) {
                continue;
            }
            if (($screen['layout']['type'] ?? null) !== 'SingleColumnLayout') {
                $errors[] = "{$label}: the layout type must be SingleColumnLayout.";
            }
            if (! is_array($screen['layout']['children'] ?? null) || $screen['layout']['children'] === []) {
                $errors[] = "{$label}: the screen has no components.";
            }
        }

        $terminal = array_values(array_filter($screens, fn ($s) => is_array($s) && ($s['terminal'] ?? false) === true));
        if ($terminal === []) {
            $errors[] = 'Mark the last screen as "terminal": true.';
        }
        foreach ($terminal as $screen) {
            $actions = self::actions($screen['layout']['children'] ?? [], 'Footer');
            if (! in_array('complete', $actions, true)) {
                $errors[] = ($screen['id'] ?? 'A terminal screen').': a terminal screen needs a Footer button with the "complete" action.';
            }
        }

        foreach ($screens as $screen) {
            if (! is_array($screen)) {
                continue;
            }
            foreach (self::navigateTargets($screen['layout']['children'] ?? []) as $target) {
                if (! in_array($target, $ids, true)) {
                    $errors[] = ($screen['id'] ?? 'A screen').": a button goes to \"{$target}\", which is not a screen of this flow.";
                }
            }
        }

        $first = is_array($screens[0]) && is_string($screens[0]['id'] ?? null) ? $screens[0]['id'] : null;

        return ['errors' => array_values(array_unique($errors)), 'first_screen' => $first, 'screens' => $ids];
    }

    /**
     * Turns the Flow JSON back into what Meta expects after PHP decoded it into arrays: an empty
     * object ({}) decodes to an empty list ([]), and Meta refuses `"data": []` / `"payload": []`.
     * Screen "data" and every action "payload" are objects, so empty ones become {} again.
     */
    public static function normalize(array $json): array
    {
        if (is_array($json['screens'] ?? null)) {
            foreach ($json['screens'] as $i => $screen) {
                if (! is_array($screen)) {
                    continue;
                }
                if (! array_key_exists('data', $screen) || $screen['data'] === []) {
                    $json['screens'][$i]['data'] = (object) [];
                }
                if (is_array($screen['layout']['children'] ?? null)) {
                    $json['screens'][$i]['layout']['children'] = self::normalizeComponents($screen['layout']['children']);
                }
            }
        }

        return $json;
    }

    /** Empty action payloads become {} again, through nested children. */
    private static function normalizeComponents(array $children): array
    {
        foreach ($children as $i => $c) {
            if (! is_array($c)) {
                continue;
            }
            foreach (['on-click-action', 'on-select-action'] as $key) {
                if (isset($c[$key]) && is_array($c[$key]) && ($c[$key]['payload'] ?? null) === []) {
                    $children[$i][$key]['payload'] = (object) [];
                }
            }
            if (is_array($c['children'] ?? null)) {
                $children[$i]['children'] = self::normalizeComponents($c['children']);
            }
        }

        return $children;
    }

    /** A blank one-screen form to start from. */
    public static function blank(): array
    {
        return [
            'version' => self::VERSION,
            'screens' => [[
                'id' => 'DETAILS',
                'title' => 'Your details',
                'terminal' => true,
                'data' => (object) [],
                'layout' => [
                    'type' => 'SingleColumnLayout',
                    'children' => [[
                        'type' => 'Form',
                        'name' => 'form',
                        'children' => [
                            ['type' => 'TextInput', 'name' => 'full_name', 'label' => 'Full name', 'required' => true],
                            ['type' => 'TextInput', 'name' => 'email', 'label' => 'Email', 'input-type' => 'email', 'required' => false],
                            ['type' => 'Footer', 'label' => 'Submit', 'on-click-action' => [
                                'name' => 'complete',
                                'payload' => ['full_name' => '${form.full_name}', 'email' => '${form.email}'],
                            ]],
                        ],
                    ]],
                ],
            ]],
        ];
    }

    /** The action names of the given component type, searched through nested children. */
    private static function actions(mixed $children, string $type): array
    {
        $found = [];
        foreach (is_array($children) ? $children : [] as $c) {
            if (! is_array($c)) {
                continue;
            }
            if (($c['type'] ?? null) === $type && is_string($c['on-click-action']['name'] ?? null)) {
                $found[] = $c['on-click-action']['name'];
            }
            $found = [...$found, ...self::actions($c['children'] ?? [], $type)];
        }

        return $found;
    }

    /** Every screen a "navigate" action points at, searched through nested children. */
    private static function navigateTargets(mixed $children): array
    {
        $found = [];
        foreach (is_array($children) ? $children : [] as $c) {
            if (! is_array($c)) {
                continue;
            }
            foreach (['on-click-action', 'on-select-action'] as $key) {
                if (($c[$key]['name'] ?? null) === 'navigate' && is_string($c[$key]['next']['name'] ?? null)) {
                    $found[] = $c[$key]['next']['name'];
                }
            }
            $found = [...$found, ...self::navigateTargets($c['children'] ?? [])];
        }

        return $found;
    }
}
