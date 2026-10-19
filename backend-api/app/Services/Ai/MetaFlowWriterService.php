<?php

namespace App\Services\Ai;

use App\Services\Ai\Billing\MeteredAiService;
use App\Services\Ai\Data\AiRequest;
use App\Services\Ai\Data\AiResponse;
use App\Services\WhatsApp\MetaFlowJson;

/**
 * Writes a Meta WhatsApp Flow JSON from a plain description (owner request 2026-10-18, like
 * Connexxa's Flow Assistant). Billed in AI credits like every client AI feature (MeteredAiService).
 * The answer is checked with MetaFlowJson; a draft that is not even structurally a flow is not
 * accepted (and not charged). The client then reviews, edits and sends it to Meta, which runs its
 * own full validation.
 */
class MetaFlowWriterService
{
    public const OPERATION = 'meta_flows.ai_generate';

    public function __construct(private readonly MeteredAiService $metered)
    {
    }

    /**
     * @param  array<string, mixed>|null  $current  the flow being edited, for "change it" requests
     * @return array{name: string, category: string, flow_json: array<string, mixed>, errors: list<string>, provider: string}
     */
    public function generate(AiAuthorization $authorization, string $operationKey, string $description, ?string $category, ?array $current = null): array
    {
        $request = new AiRequest(
            prompt: $this->userPrompt($description, $category, $current),
            system: $this->systemPrompt(),
            maxTokens: 3500,
            temperature: 0.3,
            operation: self::OPERATION,
            requiredKeys: ['name', 'category', 'flow_json'],
        );

        $result = $this->metered->generateStructured(
            $authorization,
            $request,
            $operationKey,
            accept: fn (AiResponse $response) => is_array($response->data['flow_json'] ?? null) && is_array($response->data['flow_json']['screens'] ?? null),
        );

        $data = $result->response->data ?? [];
        $json = $data['flow_json'];
        $json['version'] = is_string($json['version'] ?? null) ? $json['version'] : MetaFlowJson::VERSION;
        $category = strtoupper((string) ($data['category'] ?? $category ?? 'OTHER'));

        return [
            'name' => mb_substr(preg_replace('/[^A-Za-z0-9 _-]/', '', (string) ($data['name'] ?? 'New flow')) ?: 'New flow', 0, 50),
            'category' => in_array($category, \App\Models\MetaFlow::CATEGORIES, true) ? $category : 'OTHER',
            'flow_json' => MetaFlowJson::normalize($json),
            'errors' => MetaFlowJson::check($json)['errors'],
            'provider' => $result->response->provider,
        ];
    }

    private function systemPrompt(): string
    {
        $version = MetaFlowJson::VERSION;

        return <<<TXT
You design Meta WhatsApp Flows (forms that open inside WhatsApp). Reply with ONLY a JSON object:
{"name": string (max 50, letters/numbers/spaces), "category": one of SIGN_UP, SIGN_IN, APPOINTMENT_BOOKING, LEAD_GENERATION, CONTACT_US, CUSTOMER_SUPPORT, SURVEY, OTHER, "flow_json": object}

flow_json must be valid Meta Flow JSON version "{$version}" WITHOUT a data endpoint:
- {"version": "{$version}", "screens": [...]}; no "data_api_version", no "routing_model".
- Each screen: {"id": UPPERCASE_WITH_UNDERSCORES (never "SUCCESS"), "title": string, "data": {}, "layout": {"type": "SingleColumnLayout", "children": [...]}}.
- Put inputs inside one {"type": "Form", "name": "form", "children": [...]} per screen.
- Components you may use: TextHeading, TextSubheading, TextBody, TextCaption, TextInput (input-type: text, number, email, phone, password), TextArea, Dropdown, RadioButtonsGroup, CheckboxGroup, DatePicker, OptIn, Footer. Each input has a unique snake_case "name" and a "label"; Dropdown / RadioButtonsGroup / CheckboxGroup have "data-source": [{"id": "...", "title": "..."}].
- Every screen ends with a Footer inside its Form. On a non-last screen the Footer action is {"name": "navigate", "next": {"type": "screen", "name": "NEXT_SCREEN_ID"}, "payload": {...the values to carry...}}; the next screen declares those values in its "data" as {"field": {"type": "string", "__example__": "..."}} and reads them as "\${data.field}".
- The last screen has "terminal": true and its Footer action is {"name": "complete", "payload": {...every collected value, e.g. "full_name": "\${form.full_name}" or "\${data.full_name}"...}}.
- Keep it short: 1 to 3 screens, at most about 8 inputs per screen, clear labels in the user's language.
TXT;
    }

    private function userPrompt(string $description, ?string $category, ?array $current): string
    {
        $parts = ['Build this flow: '.$description];
        if ($category) {
            $parts[] = 'Category: '.$category;
        }
        if ($current) {
            $parts[] = "Change this existing flow as asked, keep everything else:\n".json_encode($current, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }

        return implode("\n\n", $parts);
    }
}
