<?php

namespace App\Http\Controllers\Api\Industry;

use App\Http\Controllers\Concerns\ResolvesTenantAccount;
use App\Http\Controllers\Controller;
use App\Jobs\SendEducationAlertsJob;
use App\Models\ContactGroup;
use App\Models\Education\EducationAnnouncement;
use App\Models\Education\EducationGroup;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Education → Announcements (2026-10-19): holiday, timing change, notes (PDF / image) or any notice
 * to classes / batches — parents, students or both — and optionally a WhatsApp group.
 *
 *   GET  /industry/education/announcements          the recent ones with their sent / failed counts (?kind=homework)
 *   POST /industry/education/announcements          multipart: kind, audience, group_ids[], message, file?, contact_group_id?
 *   GET  /industry/education/announcements/groups   the school's WhatsApp / contact groups to post in
 */
class EducationAnnouncementController extends Controller
{
    use ResolvesTenantAccount;

    private const FILE_MIMES = ['pdf', 'jpg', 'jpeg', 'png', 'webp', 'doc', 'docx', 'xls', 'xlsx'];

    public function index(Request $request): JsonResponse
    {
        $account = $this->requireTargetAccount($request);

        $kind = $request->validate(['kind' => ['nullable', Rule::in(EducationAnnouncement::KINDS)]])['kind'] ?? null;

        return response()->json(['data' => EducationAnnouncement::query()->forAccount($account->id)
            ->when($kind, fn ($q, $k) => $q->where('kind', $k))
            ->latest('id')->limit(50)->get()]);
    }

    public function groups(Request $request): JsonResponse
    {
        $account = $this->requireTargetAccount($request);

        return response()->json(['data' => ContactGroup::query()->where('account_id', $account->id)->orderBy('name')->get(['id', 'name', 'group_type'])]);
    }

    public function store(Request $request): JsonResponse
    {
        $account = $this->requireTargetAccount($request);
        $data = $request->validate([
            'kind' => ['required', Rule::in(EducationAnnouncement::FORM_KINDS)],
            // Homework (2026-12-02): a subject, an optional due date, and at least one class / batch.
            'subject' => ['nullable', 'required_if:kind,homework', 'string', 'max:120'],
            'due_date' => ['nullable', 'date'],
            'audience' => ['required', Rule::in(EducationAnnouncement::AUDIENCES)],
            'group_ids' => ['nullable', 'array', 'max:100'],
            'group_ids.*' => ['integer'],
            'message' => ['required', 'string', 'min:3', 'max:2000'],
            'file' => ['nullable', 'file', 'max:5120', 'mimes:'.implode(',', self::FILE_MIMES)],
            'contact_group_id' => ['nullable', 'integer'],
        ], ['file.max' => 'The file can be at most 5 MB.']);

        $groupIds = array_values(array_unique(array_map('intval', $data['group_ids'] ?? [])));
        abort_if($data['kind'] === 'homework' && $groupIds === [], 422, 'Choose the class / batch this homework is for.');
        if ($groupIds !== [] && EducationGroup::query()->forAccount($account->id)->whereIn('id', $groupIds)->count() !== count($groupIds)) {
            abort(422, 'Choose your own classes / batches.');
        }
        if (! empty($data['contact_group_id'])) {
            abort_unless(ContactGroup::query()->where('account_id', $account->id)->whereKey($data['contact_group_id'])->exists(), 422, 'Choose one of your WhatsApp groups.');
        }

        [$url, $type, $name] = [null, null, null];
        if ($request->hasFile('file')) {
            $file = $request->file('file');
            $ext = strtolower($file->getClientOriginalExtension() ?: $file->extension() ?: 'bin');
            // Served by the public media route (/api/media/social/...), like Social Media uploads.
            $path = $file->storeAs("social-media/{$account->id}/edu-notes", Str::uuid()->toString().'.'.$ext, (string) config('social.media.disk', 'public'));
            $url = url('/api/media/social/'.$path);
            $type = in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true) ? 'image' : 'document';
            $name = mb_substr($file->getClientOriginalName(), 0, 255);
        }

        $announcement = EducationAnnouncement::create([
            'account_id' => $account->id,
            'kind' => $data['kind'],
            'audience' => $data['audience'],
            'group_ids' => $groupIds ?: null,
            'message' => $data['message'],
            'subject' => $data['kind'] === 'homework' ? trim((string) $data['subject']) : null,
            'due_date' => $data['kind'] === 'homework' ? ($data['due_date'] ?? null) : null,
            'media_url' => $url, 'media_type' => $type, 'media_name' => $name,
            'contact_group_id' => $data['contact_group_id'] ?? null,
            'status' => 'queued',
            'created_by_user_id' => $request->user()?->id,
        ]);
        SendEducationAlertsJob::dispatch('announcement', (int) $account->id, ['announcement_id' => $announcement->id]);

        return response()->json(['message' => 'Sending on WhatsApp now. The counts update when it finishes.', 'data' => $announcement->fresh()], 202);
    }
}
