<?php

namespace App\Services\WhatsApp;

use App\Models\JourneyApiConnection;
use App\Models\WhatsAppFlowSession;
use App\Support\JourneySecrets;
use App\Support\Security\OutboundUrlGuard;
use App\Support\Security\UnsafeOutboundUrlException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Runs a journey's API Request node (2026-10-19, Connexxa parity): one outbound HTTP call built from
 * the node (plus its saved API connection, when it names one), the answer stored in the session's
 * variables, then the journey continues.
 *
 *  - Runs on the journeys worker only (the engine parks the session first, like an AI node), never
 *    inside the inbound webhook request.
 *  - The call goes through OutboundUrlGuard like webhooks and the live API tester: public http(s)
 *    addresses only, the connection pinned to the checked address, every redirect re-checked.
 *  - Secrets: header / query / body credentials are stored encrypted (JourneySecrets,
 *    JourneyApiConnectionSecrets) and decrypted here, in memory, for this call only. Nothing
 *    secret is written to the session, the execution history or a log.
 *  - Variables: `{{name}}`, `{{var_local.x}}`, `{{var_system.x}}` work in the URL (values are
 *    URL-encoded), header and query values and the body (in a JSON body a value that is exactly
 *    "{{name}}" keeps the variable's own type).
 *  - Result: `api_status` (HTTP status, 0 when no answer came), each Response mapping row
 *    (variable = json.path, e.g. `data.items[0].name`) and, optionally, the whole response in the
 *    node's `outputVariable`. A non-2xx answer does NOT stop the journey: branch on `api_status`
 *    with a Condition node.
 *  - Retries: a GET that got no answer or a 5xx is retried by the engine's normal backoff. A POST
 *    is never retried automatically (it may already have taken effect); it continues with the
 *    status it got (0 = no answer).
 */
class JourneyApiNodeRunner
{
    public const TIMEOUT_SECONDS = 15;

    /** A whole response larger than this is stored as truncated text, not parsed into a variable. */
    public const MAX_STORED_BYTES = 16_000;

    /** A single mapped value (string, or JSON of a list/object) is cut to this many characters. */
    public const MAX_MAPPED_CHARS = 4_000;

    public const STATUS_VARIABLE = 'api_status';

    public function __construct(private readonly OutboundUrlGuard $guard)
    {
    }

    /**
     * @param  array<string, mixed>  $node  the pinned version's node (secrets still encrypted)
     * @return array{context: array<string, mixed>, status: int, time_ms: int, method: string}
     *
     * @throws JourneyStepFailed with the engine's category / retry semantics
     */
    public function run(WhatsAppFlowSession $session, array $node): array
    {
        $nodeId = (string) ($node['id'] ?? '');
        $data = JourneySecrets::revealNode($node)['data'] ?? [];
        $data = is_array($data) ? $data : [];
        $context = is_array($session->context_data) ? $session->context_data : [];
        $varSystem = JourneyActionConfig::systemVariables($session->phone_number, (int) $session->account_id, (int) $session->flow_id, (int) $session->id);

        $method = strtoupper((string) ($data['method'] ?? 'GET')) === 'POST' ? 'POST' : 'GET';
        [$url, $headers, $query] = $this->withConnection((int) $session->account_id, $data, $nodeId);

        $render = static fn (mixed $value): string => JourneyActionConfig::renderText(is_scalar($value) ? (string) $value : '', $context, $varSystem);
        $url = $this->renderUrl($url, $context, $varSystem);

        if (! preg_match('#^https?://#i', $url)) {
            throw new JourneyStepFailed("Node '{$nodeId}' (api): the URL must start with https:// (or http://) once its variables are filled in.", 'invalid_configuration', false);
        }

        $headers = array_map($render, $headers);
        $query = array_map($render, $query);

        if ($query !== []) {
            $url .= (str_contains($url, '?') ? '&' : '?').http_build_query($query);
        }

        [$body, $contentType] = $method === 'POST' ? $this->renderBody($data['body'] ?? null, $context, $varSystem) : [null, null];

        $started = hrtime(true);
        $status = 0;
        $raw = '';
        $responseType = '';

        try {
            $response = $this->guard->send($method, $url, function () use ($headers, $body, $contentType) {
                $pending = Http::withHeaders($headers)->timeout(self::TIMEOUT_SECONDS)->withoutRedirecting();

                return $body === null ? $pending : $pending->withBody($body, $contentType ?? 'application/json');
            });
            $status = $response->status();
            $raw = $response->body();
            $responseType = strtolower((string) $response->header('Content-Type'));
        } catch (UnsafeOutboundUrlException $e) {
            throw new JourneyStepFailed("Node '{$nodeId}' (api): this address cannot be called — only public internet addresses are allowed ({$e->getMessage()}).", 'invalid_configuration', false);
        } catch (ConnectionException) {
            if ($method === 'GET') {
                throw new JourneyStepFailed("Node '{$nodeId}' (api): no answer within ".self::TIMEOUT_SECONDS.' seconds; it will be retried.', 'provider_failure', true);
            }
        } catch (Throwable $e) {
            if ($method === 'GET') {
                throw new JourneyStepFailed("Node '{$nodeId}' (api): the request failed (".class_basename($e).'); it will be retried.', 'provider_failure', true);
            }
        }

        if ($method === 'GET' && $status >= 500) {
            throw new JourneyStepFailed("Node '{$nodeId}' (api): the server answered {$status}; it will be retried.", 'provider_failure', true);
        }

        $json = null;
        if ($raw !== '' && (str_contains($responseType, 'json') || in_array(ltrim($raw)[0] ?? '', ['{', '['], true))) {
            $decoded = json_decode($raw, true);
            $json = is_array($decoded) ? $decoded : null;
        }

        $context[self::STATUS_VARIABLE] = $status;

        foreach ($this->pairs($data['responseMapping'] ?? null) as $variable => $path) {
            if (preg_match(JourneyActionConfig::VARIABLE_NAME_PATTERN, $variable)) {
                $context[$variable] = $this->storable($json === null ? null : self::pluck($json, $path));
            }
        }

        $output = trim((string) ($data['outputVariable'] ?? ''));
        if ($output !== '' && preg_match(JourneyActionConfig::VARIABLE_NAME_PATTERN, $output)) {
            $context[$output] = $json !== null && strlen($raw) <= self::MAX_STORED_BYTES ? $json : mb_strcut($raw, 0, self::MAX_STORED_BYTES);
        }

        return [
            'context' => $context,
            'status' => $status,
            'time_ms' => (int) round((hrtime(true) - $started) / 1e6),
            'method' => $method,
        ];
    }

    /**
     * A value at a dotted path: `data.items[0].name`, `data.items.0.name`, `$.data.name`.
     *
     * @param  array<int|string, mixed>  $json
     */
    public static function pluck(array $json, string $path): mixed
    {
        $path = trim($path);
        $path = preg_replace('/^\$\.?/', '', $path) ?? $path;
        $path = preg_replace('/\[(\d+)\]/', '.$1', $path) ?? $path;

        if ($path === '') {
            return $json;
        }

        $value = $json;
        foreach (explode('.', trim($path, '.')) as $segment) {
            if (! is_array($value) || ! array_key_exists($segment, $value)) {
                return null;
            }
            $value = $value[$segment];
        }

        return $value;
    }

    /**
     * URL, headers and query of the call: the node's own, filled in from its saved API connection
     * (base URL when the node's URL is empty or starts with '/'; a connection header / query value
     * unless the node sets its own).
     *
     * @param  array<string, mixed>  $data
     * @return array{0: string, 1: array<string, string>, 2: array<string, string>}
     */
    private function withConnection(int $accountId, array $data, string $nodeId): array
    {
        $url = trim((string) ($data['url'] ?? ''));
        $headers = $this->pairs($data['headers'] ?? null);
        $query = $this->pairs($data['query'] ?? null);

        $connectionId = $data['apiConnectionId'] ?? null;
        if ($connectionId === null || $connectionId === '') {
            return [$url, $headers, $query];
        }

        $connection = JourneyApiConnection::query()->forAccount($accountId)->find((int) $connectionId);
        if (! $connection) {
            throw new JourneyStepFailed("Node '{$nodeId}' (api): its saved API connection no longer exists.", 'invalid_configuration', false);
        }

        $base = rtrim((string) $connection->base_url, '/');
        if ($url === '') {
            $url = $base;
        } elseif (str_starts_with($url, '/') && $base !== '') {
            $url = $base.$url;
        }

        $reveal = static function (?array $pairs): array {
            $out = [];
            foreach ($pairs ?? [] as $pair) {
                if (is_array($pair) && is_string($pair['key'] ?? null) && trim($pair['key']) !== '') {
                    $out[trim($pair['key'])] = (string) JourneySecrets::reveal($pair['value'] ?? '');
                }
            }

            return $out;
        };

        return [$url, $this->merge($reveal($connection->headers), $headers), $this->merge($reveal($connection->query), $query)];
    }

    /**
     * Connection values, overridden by the node's own non-empty values (matched case-insensitively).
     *
     * @param  array<string, string>  $base
     * @param  array<string, string>  $own
     * @return array<string, string>
     */
    private function merge(array $base, array $own): array
    {
        foreach ($own as $key => $value) {
            foreach (array_keys($base) as $existing) {
                if (strcasecmp($existing, $key) === 0) {
                    if ($value === '') {
                        continue 2;
                    }
                    unset($base[$existing]);
                }
            }
            $base[$key] = $value;
        }

        return $base;
    }

    /**
     * [{key, value}] pairs or a name => value map, as name => value. A masked value
     * (a secret the browser never saw) counts as empty.
     *
     * @return array<string, string>
     */
    private function pairs(mixed $field): array
    {
        if (! is_array($field)) {
            return [];
        }

        $out = [];
        foreach ($field as $k => $entry) {
            [$key, $value] = is_array($entry) ? [$entry['key'] ?? null, $entry['value'] ?? null] : [$k, $entry];
            if (! is_string($key) || trim($key) === '') {
                continue;
            }
            $value = is_scalar($value) ? (string) $value : '';
            $out[trim($key)] = $value === JourneySecrets::MASK ? '' : $value;
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $varSystem
     */
    private function renderUrl(string $url, array $context, array $varSystem): string
    {
        return (string) preg_replace_callback('/\{\{\s*([A-Za-z0-9_.\-]+)\s*\}\}/', static function (array $m) use ($context, $varSystem): string {
            return rawurlencode(JourneyActionConfig::renderText($m[0], $context, $varSystem));
        }, trim($url));
    }

    /**
     * The request body with its variables filled in, and its content type.
     *
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $varSystem
     * @return array{0: string|null, 1: string|null}
     */
    private function renderBody(mixed $body, array $context, array $varSystem): array
    {
        if (is_array($body)) {
            $body = json_encode($body);
        }
        if (! is_string($body) || trim($body) === '') {
            return [null, null];
        }

        $trimmed = trim($body);
        $decoded = in_array($trimmed[0], ['{', '['], true) ? json_decode($trimmed, true) : null;

        if (is_array($decoded)) {
            array_walk_recursive($decoded, function (mixed &$value) use ($context, $varSystem): void {
                if (! is_string($value)) {
                    return;
                }
                if (preg_match('/^\{\{\s*([A-Za-z0-9_.\-]+)\s*\}\}$/', $value, $m)) {
                    $value = JourneyActionConfig::resolveVariable($m[1], $context, $varSystem);

                    return;
                }
                $value = JourneyActionConfig::renderText($value, $context, $varSystem);
            });

            return [json_encode($decoded, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 'application/json'];
        }

        $rendered = JourneyActionConfig::renderText($trimmed, $context, $varSystem);
        $form = preg_match('/^[^=&\s{}]+=[^&\r\n]*(&[^=&\s{}]+=[^&\r\n]*)*$/', $trimmed) === 1;

        return [$rendered, $form ? 'application/x-www-form-urlencoded' : 'text/plain'];
    }

    /** A plucked value as it may live in the session: scalars as-is, lists/objects as long as they stay small. */
    private function storable(mixed $value): mixed
    {
        if (is_string($value)) {
            return mb_substr($value, 0, self::MAX_MAPPED_CHARS);
        }
        if (is_array($value)) {
            $json = (string) json_encode($value);

            return strlen($json) <= self::MAX_MAPPED_CHARS ? $value : mb_substr($json, 0, self::MAX_MAPPED_CHARS);
        }

        return $value;
    }
}
