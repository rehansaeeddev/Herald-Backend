<?php

namespace App\Http\Controllers\Herald;

use App\Http\Controllers\Controller;
use App\Http\Resources\ContactResource;
use App\Jobs\ImportContacts;
use App\Models\ContactImport;
use App\Models\Shop;
use App\Services\Contacts\ContactDirectory;
use App\Services\Contacts\ContactImporter;
use App\Services\Contacts\Exceptions\EmptyImport;
use App\Services\Contacts\Exceptions\NoPhoneColumn;
use App\Support\SearchTerm;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

/**
 * Contacts — list, stats and bulk consent (item 23a). CSV import is item 23b.
 */
class ContactController extends Controller
{
    public function __construct(
        private readonly ContactDirectory $contacts,
        private readonly ContactImporter $importer,
    ) {}

    /** GET /api/herald/contacts — paginated, filtered, sorted (shop-scoped). */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'consent' => ['sometimes', Rule::in(['subscribed', 'unsubscribed', 'none'])],
            'q' => ['sometimes', 'string', 'max:200'],
            'sort' => ['sometimes', Rule::in(array_keys(ContactDirectory::SORTS))],
            'dir' => ['sometimes', Rule::in(['asc', 'desc'])],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $paginator = $this->contacts->paginate($this->shop($request), [
            'consent' => $data['consent'] ?? null,
            // Under 3 chars we don't filter — no full-table LIKE for "a" (global rule).
            'search' => SearchTerm::usable($data['q'] ?? null),
            'sort' => $data['sort'] ?? null,
            'dir' => $data['dir'] ?? null,
            'per_page' => $data['per_page'] ?? 25,
        ]);

        return ContactResource::collection($paginator)->response();
    }

    /** GET /api/herald/contacts/stats — counts by consent + opt-in rate. */
    public function stats(Request $request): JsonResponse
    {
        return response()->json($this->contacts->stats($this->shop($request)));
    }

    /** POST /api/herald/contacts/consent — bulk consent change. */
    public function consent(Request $request): JsonResponse
    {
        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['integer'],
            'consent' => ['required', Rule::in(['subscribed', 'unsubscribed', 'none'])],
            'confirm_consent' => ['sometimes', 'boolean'],
        ]);

        // Subscribing needs the merchant to attest they have proof of opt-in.
        if ($data['consent'] === 'subscribed' && ! ($data['confirm_consent'] ?? false)) {
            return response()->json([
                'code' => 'consent_confirmation_required',
                'message' => __('errors.consent_confirmation_required'),
            ], 422);
        }

        $shop = $this->shop($request);
        $updated = $this->contacts->setConsent($shop, $data['ids'], $data['consent'], $shop->domain);

        return response()->json(['updated' => $updated]);
    }

    /** POST /api/herald/contacts/import — upload a CSV; processed by a queued job. */
    public function import(Request $request): JsonResponse
    {
        $request->validate([
            // Excel often saves .csv with mime application/vnd.ms-excel, so gate on
            // the extension and allow the mimes a real CSV upload actually carries.
            'file' => [
                'required', 'file', 'max:10240', // 10 MB
                'extensions:csv,txt',
                'mimetypes:text/plain,text/csv,application/csv,application/vnd.ms-excel',
            ],
            'confirm_consent' => ['sometimes', 'boolean'],
        ]);

        $shop = $this->shop($request);

        // One running import per shop.
        if ($shop->contactImports()->whereIn('status', ['pending', 'processing'])->exists()) {
            return $this->error('import_in_progress', 409);
        }

        $path = $request->file('file')->store('contact-imports');

        // Validate the header up front so the merchant gets immediate feedback.
        try {
            $this->importer->assertImportable((string) Storage::get($path));
        } catch (NoPhoneColumn $e) {
            Storage::delete($path);

            return $this->error('no_phone_column', 422);
        } catch (EmptyImport $e) {
            Storage::delete($path);

            return $this->error('empty_file', 422);
        }

        $confirm = $request->boolean('confirm_consent');

        $import = $shop->contactImports()->create([
            'status' => 'pending',
            'file_path' => $path,
            'original_filename' => $request->file('file')->getClientOriginalName(),
            'confirm_consent' => $confirm,
            'consent_confirmed_by' => $confirm ? $shop->domain : null,
            'consent_confirmed_at' => $confirm ? now() : null,
        ]);

        ImportContacts::dispatch($import->id);

        return response()->json(['import' => $this->importPayload($import->refresh())], 202);
    }

    /** GET /api/herald/contacts/imports/{import} — import status + per-row report. */
    public function importStatus(Request $request, string $import): JsonResponse
    {
        $model = $this->shop($request)->contactImports()->findOrFail($import);

        return response()->json(['import' => $this->importPayload($model)]);
    }

    /**
     * GET /api/herald/contacts/{contact}/export — the full data held for one
     * contact (contact + conversations + messages). Lets a merchant fulfil a
     * Shopify customers/data_request. Shop-scoped.
     */
    public function export(Request $request, string $contact): JsonResponse
    {
        $model = $this->shop($request)->contacts()->findOrFail($contact);
        $conversations = $model->conversations()->with('messages')->get();

        return response()->json([
            'contact' => new ContactResource($model),
            'conversations' => $conversations->map(fn ($conversation) => [
                'id' => $conversation->id,
                'status' => $conversation->status,
                'last_message_at' => $conversation->last_message_at?->toIso8601String(),
                'messages' => $conversation->messages->map(fn ($message) => [
                    'id' => $message->id,
                    'direction' => $message->direction,
                    'type' => $message->type,
                    'body' => $message->body,
                    'media_id' => $message->media_id,
                    'media_mime' => $message->media_mime,
                    'status' => $message->status,
                    'sent_at' => $message->sent_at?->toIso8601String(),
                    'created_at' => $message->created_at?->toIso8601String(),
                ])->all(),
            ])->all(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function importPayload(ContactImport $import): array
    {
        return [
            'id' => $import->id,
            'status' => $import->status,
            'filename' => $import->original_filename,
            'total_rows' => $import->total_rows,
            'processed_rows' => $import->processed_rows,
            'added' => $import->added,
            'updated' => $import->updated,
            'skipped' => $import->skipped,
            'subscribed' => $import->subscribed,
            'report' => $import->report ?? [],
            'error' => $import->error,
            'confirm_consent' => $import->confirm_consent,
            'consent_confirmed_by' => $import->consent_confirmed_by,
            'consent_confirmed_at' => $import->consent_confirmed_at?->toIso8601String(),
            'finished_at' => $import->finished_at?->toIso8601String(),
        ];
    }

    private function error(string $code, int $status = 422, array $replace = []): JsonResponse
    {
        return response()->json(['code' => $code, 'message' => __("errors.{$code}", $replace)], $status);
    }

    private function shop(Request $request): Shop
    {
        return $request->attributes->get('shop');
    }
}
