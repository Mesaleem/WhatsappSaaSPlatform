<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\Security\OutboundUrlGuard;
use App\Support\Security\UnsafeOutboundUrlException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\Rule;
use Throwable;

/**
 * The journey builder's live API tester (owner request 2026-10-18, like Connexxa's "Manage All
 * APIs"): build a request -- method, URL, query, headers, auth, body -- press Send and see the real
 * response (status, time, size, headers, body) before using it in an API node.
 *
 * The request runs from the server through OutboundUrlGuard, like webhooks: only public http(s)
 * addresses, the connection pinned to the checked address, every redirect re-checked -- the tester
 * can never reach the platform's own network. Nothing is stored.
 *
 *   POST /api/whatsapp/api-connections/test
 */
class JourneyApiTesterController extends Controller
{
    private const METHODS = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'HEAD', 'OPTIONS'];

    private const MAX_BODY_BYTES = 200_000;

    public function send(Request $request, OutboundUrlGuard $guard): JsonResponse
    {
        $data = $request->validate([
            'method' => ['required', Rule::in(self::METHODS)],
            'url' => ['required', 'string', 'max:2048', 'regex:/^https?:\/\//i'],
            'query' => ['nullable', 'array', 'max:50'],
            'query.*.key' => ['required_with:query', 'string', 'max:200'],
            'query.*.value' => ['nullable', 'string', 'max:2000'],
            'headers' => ['nullable', 'array', 'max:50'],
            'headers.*.key' => ['required_with:headers', 'string', 'max:200', 'regex:/^[A-Za-z0-9!#$%&\'*+.^_`|~-]+$/'],
            'headers.*.value' => ['nullable', 'string', 'max:4000'],
            'auth' => ['nullable', 'array'],
            'auth.type' => ['nullable', Rule::in(['none', 'bearer', 'basic', 'api_key'])],
            'auth.token' => ['nullable', 'string', 'max:4000'],
            'auth.username' => ['nullable', 'string', 'max:500'],
            'auth.password' => ['nullable', 'string', 'max:500'],
            'auth.key_name' => ['nullable', 'string', 'max:200'],
            'auth.key_value' => ['nullable', 'string', 'max:4000'],
            'auth.in' => ['nullable', Rule::in(['header', 'query'])],
            'body' => ['nullable', 'string', 'max:100000'],
            'body_type' => ['nullable', Rule::in(['json', 'text', 'form'])],
        ], ['url.regex' => 'Enter a full URL starting with https:// (or http://).']);

        $method = $data['method'];
        $query = collect($data['query'] ?? [])->filter(fn ($p) => ($p['key'] ?? '') !== '')->mapWithKeys(fn ($p) => [$p['key'] => (string) ($p['value'] ?? '')])->all();
        $headers = collect($data['headers'] ?? [])->filter(fn ($h) => ($h['key'] ?? '') !== '')->mapWithKeys(fn ($h) => [$h['key'] => (string) ($h['value'] ?? '')])->all();

        $auth = $data['auth'] ?? [];
        switch ($auth['type'] ?? 'none') {
            case 'bearer':
                $headers['Authorization'] = 'Bearer '.($auth['token'] ?? '');
                break;
            case 'basic':
                $headers['Authorization'] = 'Basic '.base64_encode(($auth['username'] ?? '').':'.($auth['password'] ?? ''));
                break;
            case 'api_key':
                if (($auth['key_name'] ?? '') !== '') {
                    if (($auth['in'] ?? 'header') === 'query') {
                        $query[$auth['key_name']] = (string) ($auth['key_value'] ?? '');
                    } else {
                        $headers[$auth['key_name']] = (string) ($auth['key_value'] ?? '');
                    }
                }
                break;
        }

        $url = $data['url'];
        if ($query !== []) {
            $url .= (str_contains($url, '?') ? '&' : '?').http_build_query($query);
        }

        $body = $data['body'] ?? null;
        $bodyType = $data['body_type'] ?? 'json';
        if ($body !== null && $body !== '' && $bodyType === 'json' && json_decode($body) === null && trim($body) !== 'null') {
            return response()->json(['message' => 'The body is not valid JSON.', 'errors' => ['body' => ['The body is not valid JSON.']]], 422);
        }

        $started = hrtime(true);
        try {
            $response = $guard->send($method, $url, function (string $m) use ($headers, $body, $bodyType) {
                $pending = Http::withHeaders($headers)->timeout(15)->withoutRedirecting();
                if ($body === null || $body === '' || in_array($m, ['GET', 'HEAD'], true)) {
                    return $pending;
                }

                return match ($bodyType) {
                    'form' => $pending->asForm()->withBody($body, 'application/x-www-form-urlencoded'),
                    'text' => $pending->withBody($body, 'text/plain'),
                    default => $pending->withBody($body, 'application/json'),
                };
            });
        } catch (UnsafeOutboundUrlException $e) {
            return response()->json(['message' => 'This address cannot be called: only public internet addresses are allowed ('.$e->getMessage().').', 'error_code' => 'UNSAFE_URL'], 422);
        } catch (ConnectionException) {
            return response()->json(['message' => 'Could not connect: the server did not answer within 15 seconds, or the address does not exist.', 'error_code' => 'CONNECTION_FAILED'], 422);
        } catch (Throwable $e) {
            return response()->json(['message' => 'The request failed: '.class_basename($e), 'error_code' => 'REQUEST_FAILED'], 422);
        }

        $ms = (int) round((hrtime(true) - $started) / 1e6);
        $raw = $response->body();
        $type = (string) $response->header('Content-Type');
        $json = str_contains(strtolower($type), 'json') ? json_decode($raw, true) : null;

        return response()->json(['data' => [
            'status' => $response->status(),
            'ok' => $response->successful(),
            'time_ms' => $ms,
            'size_bytes' => strlen($raw),
            'content_type' => $type,
            'headers' => collect($response->headers())->map(fn ($v) => implode(', ', (array) $v))->take(60)->all(),
            'body' => mb_strcut($raw, 0, self::MAX_BODY_BYTES),
            'truncated' => strlen($raw) > self::MAX_BODY_BYTES,
            'json' => $json,
        ]]);
    }
}
