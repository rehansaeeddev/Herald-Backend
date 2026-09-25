<?php

namespace App\Http\Controllers\Herald;

use App\Http\Controllers\Controller;
use App\Http\Resources\ContactResource;
use App\Http\Resources\ConversationResource;
use App\Http\Resources\MessageResource;
use App\Models\Shop;
use App\Services\WhatsApp\Exceptions\CategoryDisabled;
use App\Services\WhatsApp\Exceptions\CountryCodeRequired;
use App\Services\WhatsApp\Exceptions\InvalidPhoneNumber;
use App\Services\WhatsApp\Exceptions\NotOptedIn;
use App\Services\WhatsApp\Exceptions\TemplateNotApproved;
use App\Services\WhatsApp\Exceptions\WhatsAppApiException;
use App\Services\WhatsApp\Exceptions\WhatsAppInvalidMedia;
use App\Services\WhatsApp\Exceptions\WhatsAppNotConnected;
use App\Services\WhatsApp\Exceptions\WhatsAppReauthRequired;
use App\Services\WhatsApp\Exceptions\WindowClosed;
use App\Services\WhatsApp\Inbox;
use App\Services\WhatsApp\MediaType;
use App\Support\SearchTerm;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\UploadedFile;

class InboxController extends Controller
{
    /** Per-category media limits (MB) and MIME allowlist, per Meta. */
    private const MEDIA = [
        'image' => [5, ['image/jpeg', 'image/png']],
        'video' => [16, ['video/mp4', 'video/3gpp']],
        'audio' => [16, ['audio/aac', 'audio/mp4', 'audio/mpeg', 'audio/amr', 'audio/ogg']],
        'document' => [100, [
            'application/pdf', 'text/plain', 'application/msword', 'application/vnd.ms-excel',
            'application/vnd.ms-powerpoint',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        ]],
    ];

    public function __construct(private readonly Inbox $inbox) {}

    /** Conversation list — cursor-paginated, filtered, newest activity first. */
    public function index(Request $request): AnonymousResourceCollection
    {
        $filters = $request->validate([
            'status' => ['nullable', 'in:open,snoozed,closed'],
            'unread' => ['nullable', 'boolean'],
            'ai' => ['nullable', 'in:needs_you,answered'],
            'search' => ['nullable', 'string', 'max:100'],
            'updated_after' => ['nullable', 'date'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        // A too-short search returns the normal list, never a full-table scan.
        $filters['search'] = SearchTerm::usable($filters['search'] ?? null);

        $shop = $this->shop($request);

        return ConversationResource::collection($this->inbox->list($shop, $filters, (int) ($filters['per_page'] ?? 30)))
            // The unread chip needs a total the cursor page can't give — a cheap
            // indexed COUNT. ("All" has no knowable total with cursor pagination.)
            ->additional(['unread_count' => $shop->conversations()->where('unread', true)->count()]);
    }

    /** One thread: the conversation + its messages (paginated). 404 for another shop's id. */
    public function show(Request $request, string $conversation): AnonymousResourceCollection
    {
        $validated = $request->validate([
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $shop = $this->shop($request);
        $model = $shop->conversations()->with('contact')->findOrFail($conversation);

        return MessageResource::collection($this->inbox->thread($model, (int) ($validated['per_page'] ?? 50)))
            ->additional(['conversation' => new ConversationResource($model)]);
    }

    /** Reply: text | template | media. */
    public function reply(Request $request, string $conversation): JsonResponse
    {
        $type = (string) $request->input('type', 'text');

        $rules = [
            'type' => ['required', 'in:text,template,media'],
            'client_message_id' => ['nullable', 'string', 'max:100'],
        ];
        $rules += match ($type) {
            'text' => ['body' => ['required', 'string', 'max:4096']],
            'template' => [
                'template' => ['required', 'string', 'max:512'],
                'language' => ['required', 'string', 'max:10'],
                'components' => ['nullable', 'array'],
            ],
            'media' => [
                'file' => ['required', 'file'],
                'caption' => ['nullable', 'string', 'max:1024'],
            ],
            default => [],
        };
        $data = $request->validate($rules);

        $shop = $this->shop($request);
        $model = $shop->conversations()->with('contact')->findOrFail($conversation);

        $input = ['type' => $type, 'client_message_id' => $data['client_message_id'] ?? null];

        if ($type === 'text') {
            $input['body'] = $data['body'];
        } elseif ($type === 'template') {
            $input['template'] = $data['template'];
            $input['language'] = $data['language'];
            $input['components'] = $data['components'] ?? [];
        } else { // media
            /** @var UploadedFile $file */
            $file = $request->file('file');

            try {
                $mediaType = $this->validateMedia($file);
            } catch (WhatsAppInvalidMedia $e) {
                return $this->error('invalid_media', 422);
            }

            $input['media_type'] = $mediaType;
            $input['contents'] = (string) file_get_contents($file->getRealPath());
            $input['filename'] = $file->getClientOriginalName();
            $input['mime'] = $file->getMimeType() ?: $file->getClientMimeType();
            $input['caption'] = $data['caption'] ?? null;
        }

        try {
            $message = $this->inbox->reply($shop, $model, $input);
        } catch (WindowClosed $e) {
            return $this->error('window_closed', 422);
        } catch (TemplateNotApproved $e) {
            return $this->error('template_not_approved', 422, ['template' => $data['template'] ?? '']);
        } catch (NotOptedIn $e) {
            return $this->error('not_opted_in', 403);
        } catch (CategoryDisabled $e) {
            return $this->error('category_disabled', 403);
        } catch (WhatsAppReauthRequired $e) {
            return $this->error('reauth_required', 409);
        } catch (WhatsAppNotConnected $e) {
            return $this->error('not_connected', 422);
        } catch (WhatsAppApiException $e) {
            // Meta rejected the template itself (e.g. approved in our DB but not
            // at Meta) — say so honestly instead of a generic "try again".
            if ($e->isTemplateProblem()) {
                return $this->error('template_rejected', 422, ['template' => $data['template'] ?? '']);
            }

            return $this->error('send_failed', 502);
        }

        return response()->json(['message' => new MessageResource($message)], 201);
    }

    /** Start (or reopen) a thread with a customer. */
    public function start(Request $request): JsonResponse
    {
        $data = $request->validate([
            'wa_id' => ['required', 'string', 'max:40'],
            'name' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:40'],
            'email' => ['nullable', 'email', 'max:255'],
            'shopify_customer_id' => ['nullable', 'string', 'max:64'],
        ]);

        try {
            $conversation = $this->inbox->start($this->shop($request), $data);
        } catch (CountryCodeRequired $e) {
            return $this->error('country_code_required', 422);
        } catch (InvalidPhoneNumber $e) {
            return $this->error('invalid_phone', 422, ['value' => $e->value ?? '']);
        }

        return response()->json(['conversation' => new ConversationResource($conversation)], 201);
    }

    public function markRead(Request $request, string $conversation): JsonResponse
    {
        $shop = $this->shop($request);
        $this->inbox->markRead($shop, $shop->conversations()->findOrFail($conversation));

        return response()->json(['ok' => true]);
    }

    public function resolve(Request $request, string $conversation): JsonResponse
    {
        $shop = $this->shop($request);
        $model = $shop->conversations()->findOrFail($conversation);
        $this->inbox->resolve($model);

        return response()->json(['conversation' => new ConversationResource($model->refresh())]);
    }

    public function optIn(Request $request, string $conversation): JsonResponse
    {
        $data = $request->validate([
            'opt_in' => ['required', 'boolean'],
            'source' => ['nullable', 'string', 'max:40'],
        ]);

        $shop = $this->shop($request);
        $model = $shop->conversations()->with('contact')->findOrFail($conversation);
        $contact = $this->inbox->setOptIn($shop, $model, (bool) $data['opt_in'], $data['source'] ?? 'manual');

        return response()->json(['contact' => new ContactResource($contact)]);
    }

    /** Pause or resume the AI on one conversation (item 63) — an agent silencing
     *  the bot on a chat they're handling, without touching the global mode. */
    public function aiPause(Request $request, string $conversation): JsonResponse
    {
        $data = $request->validate(['paused' => ['required', 'boolean']]);

        $shop = $this->shop($request);
        $model = $shop->conversations()->with('contact')->findOrFail($conversation);
        $model->forceFill(['ai_paused' => (bool) $data['paused']])->save();

        return response()->json(['conversation' => new ConversationResource($model)]);
    }

    private function validateMedia(UploadedFile $file): MediaType
    {
        $mime = $file->getMimeType() ?: $file->getClientMimeType();
        $type = MediaType::fromMime($mime);
        [$limitMb, $allowed] = self::MEDIA[$type->value];

        if (! in_array($mime, $allowed, true)) {
            throw new WhatsAppInvalidMedia("Unsupported media type: {$mime}.");
        }
        if ($file->getSize() > $limitMb * 1024 * 1024) {
            throw new WhatsAppInvalidMedia("File exceeds the {$limitMb} MB limit for {$type->value}.");
        }

        return $type;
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
