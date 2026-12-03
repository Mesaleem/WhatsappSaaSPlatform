<?php

namespace App\Services\WhatsApp;

use App\Support\MetaGraph;

use App\Models\Account;
use App\Models\MetaFlow;
use App\Models\WhatsAppSession;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * Meta WhatsApp Flows on the client's own WhatsApp Business Account (2026-10-18), with the same
 * credentials as template submission (WhatsAppSession: meta_waba_id + meta_access_token):
 *
 *   sync()      create the flow on Meta (once), set its name/categories, upload the Flow JSON;
 *               Meta answers with its validation errors, stored on the flow.
 *   publish()   make it live (Meta refuses while it has validation errors). Published flows are
 *               read-only on Meta: to change one, clone it as a new draft.
 *   preview()   a short-lived web preview link from Meta.
 *   remove()    delete a draft, or deprecate a published flow.
 *
 * Every Meta refusal is turned into a RuntimeException with Meta's own message.
 */
class MetaFlowService
{
    private const GRAPH = MetaGraph::BASE_URL;

    public function sync(MetaFlow $flow): MetaFlow
    {
        $http = $this->client($flow->account_id);
        $wabaId = $this->wabaId($flow->account_id);

        if ($flow->meta_flow_id === null) {
            $created = $this->call(fn () => $http->post(self::GRAPH."/{$wabaId}/flows", [
                'name' => $flow->name,
                'categories' => $flow->categories,
            ]), 'create the flow');
            $flow->meta_flow_id = (string) $created->json('id');
        } else {
            $this->call(fn () => $http->post(self::GRAPH."/{$flow->meta_flow_id}", [
                'name' => $flow->name,
                'categories' => $flow->categories,
            ]), 'update the flow details');
        }

        $upload = $this->call(fn () => $this->client($flow->account_id)
            ->attach('file', $flow->flow_json, 'flow.json', ['Content-Type' => 'application/json'])
            ->post(self::GRAPH."/{$flow->meta_flow_id}/assets", ['name' => 'flow.json', 'asset_type' => 'FLOW_JSON']), 'upload the Flow JSON');

        $flow->meta_validation_errors = collect($upload->json('validation_errors') ?? [])
            ->map(fn ($e) => trim(($e['error_type'] ?? $e['error'] ?? 'Error').': '.($e['message'] ?? '').(isset($e['line_start']) ? ' (line '.$e['line_start'].')' : '')))
            ->values()->all();
        $flow->synced_at = now();
        $flow->save();

        return $flow;
    }

    public function publish(MetaFlow $flow): MetaFlow
    {
        if ($flow->meta_flow_id === null) {
            throw new RuntimeException('Send the flow to Meta first.');
        }
        if (! empty($flow->meta_validation_errors)) {
            throw new RuntimeException('Fix the errors Meta found before publishing.');
        }

        $this->call(fn () => $this->client($flow->account_id)->post(self::GRAPH."/{$flow->meta_flow_id}/publish"), 'publish the flow');

        $flow->forceFill(['status' => MetaFlow::STATUS_PUBLISHED, 'published_at' => now()])->save();

        return $flow;
    }

    /** @return array{url: ?string, expires_at: ?string} */
    public function preview(MetaFlow $flow): array
    {
        if ($flow->meta_flow_id === null) {
            throw new RuntimeException('Send the flow to Meta first to get a preview link.');
        }
        $res = $this->call(fn () => $this->client($flow->account_id)->get(self::GRAPH."/{$flow->meta_flow_id}", ['fields' => 'preview.invalidate(false)']), 'get the preview');

        return ['url' => $res->json('preview.preview_url'), 'expires_at' => $res->json('preview.expires_at')];
    }

    /** Deletes a draft on Meta, or deprecates a published flow (Meta never deletes those). */
    public function remove(MetaFlow $flow): void
    {
        if ($flow->meta_flow_id === null) {
            return;
        }
        $http = $this->client($flow->account_id);
        if ($flow->status === MetaFlow::STATUS_PUBLISHED) {
            $this->call(fn () => $http->post(self::GRAPH."/{$flow->meta_flow_id}/deprecate"), 'deprecate the flow');
        } elseif ($flow->status === MetaFlow::STATUS_DRAFT) {
            $this->call(fn () => $http->delete(self::GRAPH."/{$flow->meta_flow_id}"), 'delete the flow');
        }
    }

    private function session(int $accountId): WhatsAppSession
    {
        $session = WhatsAppSession::query()->where('account_id', $accountId)->first();
        if (! $session || ! $session->meta_waba_id || ! $session->meta_access_token) {
            throw new RuntimeException('Connect your WhatsApp number with the official Meta API (WhatsApp Setup) first; flows are created on your WhatsApp Business Account.');
        }

        return $session;
    }

    private function wabaId(int $accountId): string
    {
        return (string) $this->session($accountId)->meta_waba_id;
    }

    private function client(int $accountId): PendingRequest
    {
        return Http::withToken((string) $this->session($accountId)->meta_access_token)->acceptJson()->timeout(20);
    }

    private function call(callable $request, string $what): Response
    {
        try {
            /** @var Response $response */
            $response = $request();
        } catch (Throwable) {
            throw new RuntimeException("Meta could not be reached to {$what}. Try again in a minute.");
        }

        if ($response->failed()) {
            $message = (string) ($response->json('error.error_user_msg') ?? $response->json('error.message') ?? 'Meta refused the request.');
            throw new RuntimeException("Meta could not {$what}: {$message}");
        }

        return $response;
    }
}
