<?php

namespace App\Services\WhatsApp;

use App\Models\Customer;
use App\Models\Seller;
use App\Models\User;
use App\Models\WhatsAppContact;
use App\Models\WhatsAppConversation;
use App\Models\WhatsAppMessage;
use App\Models\WhatsAppAccount;
use App\Models\MetaCatalogProductSync;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

class WhatsAppCloudApiService
{
    public function __construct(private readonly ?WhatsAppAccount $account = null, private readonly ?array $platformBinding = null)
    {
    }

    public function forAccount(?WhatsAppAccount $account): self
    {
        return new self($account, $this->platformBinding);
    }

    public function validateConfig(): void
    {
        $missing = collect([
            'WHATSAPP_API_VERSION' => config('whatsapp.api_version'),
            'WHATSAPP_ACCESS_TOKEN' => $this->accessToken(),
            'WHATSAPP_PHONE_NUMBER_ID' => $this->phoneNumberId(),
        ])->filter(fn ($value) => blank($value))->keys();

        if ($missing->isNotEmpty()) {
            throw new RuntimeException('WhatsApp configuration is missing: '.$missing->join(', '));
        }
    }

    public function normalizePhone(string $phone): string
    {
        $phone = preg_replace('/[^\d+]/', '', trim($phone));
        $phone = ltrim($phone, '+');
        if (str_starts_with($phone, '00')) {
            $phone = substr($phone, 2);
        }
        if (! preg_match('/^[1-9]\d{7,14}$/', $phone)) {
            throw new RuntimeException('Invalid phone number. Use international format including country code.');
        }
        return $phone;
    }

    public function sendText(
        string $phone,
        string $message,
        ?int $adminId = null,
        ?WhatsAppMessage $replyTo = null,
        bool $automatic = false,
        ?string $clientMessageId = null
    ): array
    {
        return $this->send($phone, [
            'context' => $replyTo?->meta_message_id ? ['message_id' => $replyTo->meta_message_id] : null,
            'type' => 'text',
            'text' => [
                'preview_url' => preg_match('~https?://[^\s]+~iu', $message) === 1,
                'body' => $message,
            ],
        ], [
            'message_type' => 'text',
            'body' => $message,
            'reply_to_message_id' => $replyTo?->id,
            'reply_to_meta_message_id' => $replyTo?->meta_message_id,
            'is_automatic' => $automatic,
            'client_message_id' => $clientMessageId,
        ], $adminId);
    }

    public function sendTemplate(string $phone, string $templateName, string $language = 'ar', array $components = [], ?int $adminId = null): array
    {
        return $this->send($phone, [
            'type' => 'template',
            'template' => array_filter([
                'name' => $templateName,
                'language' => ['code' => $language],
                'components' => $components ?: null,
            ]),
        ], [
            'message_type' => 'template',
            'template_name' => $templateName,
            'body' => $templateName,
        ], $adminId);
    }

    public function sendReaction(string $phone, string $messageId, string $emoji): array
    {
        $this->validateConfig();
        $response = $this->client()->post($this->endpoint(), [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $this->normalizePhone($phone),
            'type' => 'reaction',
            'reaction' => [
                'message_id' => $messageId,
                'emoji' => $emoji,
            ],
        ]);
        $data = $this->responseArray($response);
        if (! $response->successful()) {
            throw new RuntimeException(
                (string) (data_get($data, 'body.error.message') ?: 'WhatsApp reaction request failed')
            );
        }

        return $data;
    }

    public function sendMedia(
        string $phone,
        UploadedFile $file,
        ?string $caption = null,
        ?int $adminId = null,
        ?string $forcedType = null,
        ?int $durationSeconds = null,
        bool $voiceNote = false
    ): array
    {
        $this->validateConfig();
        $type = $forcedType ?: $this->mediaType($file->getMimeType());
        $extension = strtolower($file->getClientOriginalExtension());
        $uploadMime = match (true) {
            $type === 'audio' && $extension === 'ogg' => 'audio/ogg; codecs=opus',
            $type === 'audio' && in_array($extension, ['mp4', 'm4a'], true) => 'audio/mp4',
            default => $file->getMimeType(),
        };
        $uploadName = $type === 'audio' && $extension === 'mp4'
            ? pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME).'.m4a'
            : $file->getClientOriginalName();
        $upload = Http::withToken($this->accessToken())
            ->acceptJson()
            ->timeout(config('whatsapp.timeout', 20))
            ->attach('file', fopen($file->getRealPath(), 'r'), $uploadName, [
                'Content-Type' => $uploadMime,
            ])
            ->post($this->graphEndpoint($this->phoneNumberId().'/media'), [
                'messaging_product' => 'whatsapp',
            ]);

        if (! $upload->successful() || ! $upload->json('id')) {
            throw new RuntimeException($upload->json('error.message') ?: 'WhatsApp media upload failed.');
        }

        $mediaId = (string) $upload->json('id');
        $media = array_filter([
            'id' => $mediaId,
            'voice' => $type === 'audio' && $voiceNote ? true : null,
            'caption' => in_array($type, ['image', 'video', 'document'], true) ? $caption : null,
            'filename' => $type === 'document' ? $file->getClientOriginalName() : null,
        ]);

        return $this->send($phone, [
            'type' => $type,
            $type => $media,
        ], [
            'message_type' => $type,
            'body' => $type === 'document'
                ? ($caption ?: $file->getClientOriginalName())
                : $caption,
            'media_url' => $mediaId,
            'raw_payload' => [
                $type => array_filter([
                    'mime_type' => $uploadMime,
                    'filename' => $type === 'document' ? $file->getClientOriginalName() : null,
                    'file_size' => $file->getSize(),
                    'duration' => $durationSeconds,
                    'voice' => $type === 'audio' && $voiceNote ? true : null,
                ]),
            ],
        ], $adminId);
    }

    public function sendProductList(string $phone, array $products, ?int $adminId = null): array
    {
        $retailerIds = collect($products)
            ->map(fn ($product) => $this->productRetailerIdForCatalog($product))
            ->filter()
            ->values()
            ->all();

        return $this->sendCatalogProductRetailerIds($phone, $retailerIds, $adminId);
    }

    public function sendCatalogProductRetailerIds(string $phone, array $retailerIds, ?int $adminId = null): array
    {
        $catalogId = (string) ($this->account?->catalog_id ?: config('meta_commerce.catalog_id'));
        if ($catalogId === '') {
            throw new RuntimeException('META_CATALOG_ID is not configured.');
        }

        $rows = collect($retailerIds)
            ->filter()
            ->unique()
            ->take(30)
            ->map(fn ($retailerId) => ['product_retailer_id' => (string) $retailerId])
            ->values()
            ->all();

        if ($rows === []) {
            throw new RuntimeException('No selected products are synced to this WhatsApp catalog.');
        }

        return $this->send($phone, [
            'type' => 'interactive',
            'interactive' => [
                'type' => 'product_list',
                'header' => ['type' => 'text', 'text' => 'منتجات دكتور بايك'],
                'body' => ['text' => 'المنتجات التي اخترناها لك'],
                'footer' => ['text' => 'اضغط على المنتج لعرض التفاصيل'],
                'action' => [
                    'catalog_id' => $catalogId,
                    'sections' => [[
                        'title' => 'المنتجات',
                        'product_items' => $rows,
                    ]],
                ],
            ],
        ], [
            'message_type' => 'interactive',
            'body' => 'مشاركة '.count($rows).' منتجات',
        ], $adminId);
    }

    public function sendWelcomeMenu(string $phone): array
    {
        return $this->send($phone, [
            'type' => 'interactive',
            'interactive' => [
                'type' => 'list',
                'header' => [
                    'type' => 'text',
                    'text' => 'كيف يمكننا مساعدتك؟',
                ],
                'body' => [
                    'text' => 'اختر القسم المناسب حتى نوجّه طلبك بسرعة.',
                ],
                'footer' => [
                    'text' => 'د. بايك لخدمات الدراجات',
                ],
                'action' => [
                    'button' => 'اختر الخدمة',
                    'sections' => [[
                        'title' => 'الخدمات',
                        'rows' => [
                            [
                                'id' => 'products',
                                'title' => 'المنتجات',
                                'description' => 'استعراض وطلب منتجات د. بايك',
                            ],
                            [
                                'id' => 'maintenance',
                                'title' => 'الصيانة',
                                'description' => 'صيانة دراجة أو قطعة أو جهاز',
                            ],
                            [
                                'id' => 'sell',
                                'title' => 'بيع',
                                'description' => 'عرض شيء تملكه للبيع لد. بايك',
                            ],
                            [
                                'id' => 'inquiries',
                                'title' => 'الاستفسارات',
                                'description' => 'الأسئلة العامة والأسعار والخدمات',
                            ],
                            [
                                'id' => 'employee',
                                'title' => 'التواصل مع موظف',
                                'description' => 'تحويل المحادثة مباشرة إلى أحد الموظفين',
                            ],
                        ],
                    ]],
                ],
            ],
        ], [
            'message_type' => 'interactive',
            'body' => 'قائمة الخدمات: المنتجات، الصيانة، بيع، الاستفسارات، والتواصل مع موظف',
            'is_automatic' => true,
        ], null);
    }

    public function sendInteractiveList(
        string $phone,
        string $header,
        string $body,
        string $button,
        array $sections,
        ?string $footer = null
    ): array {
        return $this->send($phone, [
            'type' => 'interactive',
            'interactive' => array_filter([
                'type' => 'list',
                'header' => ['type' => 'text', 'text' => $header],
                'body' => ['text' => $body],
                'footer' => $footer ? ['text' => $footer] : null,
                'action' => [
                    'button' => $button,
                    'sections' => $sections,
                ],
            ]),
        ], [
            'message_type' => 'interactive',
            'body' => $header.': '.$body,
            'is_automatic' => true,
        ], null);
    }

    public function sendReplyButtons(string $phone, string $body, array $buttons): array
    {
        $buttons = collect($buttons)
            ->take(3)
            ->map(fn (array $button) => [
                'type' => 'reply',
                'reply' => [
                    'id' => (string) $button['id'],
                    'title' => mb_substr((string) $button['title'], 0, 20),
                ],
            ])
            ->values()
            ->all();

        return $this->send($phone, [
            'type' => 'interactive',
            'interactive' => [
                'type' => 'button',
                'body' => ['text' => $body],
                'action' => ['buttons' => $buttons],
            ],
        ], [
            'message_type' => 'interactive',
            'body' => $body,
            'is_automatic' => true,
        ], null);
    }

    public function downloadMedia(string $mediaId): array
    {
        $this->validateConfig();
        $metadata = Http::withToken($this->accessToken())
            ->acceptJson()->timeout(config('whatsapp.timeout', 20))
            ->get($this->graphEndpoint($mediaId));

        if (! $metadata->successful() || ! $metadata->json('url')) {
            throw new RuntimeException($metadata->json('error.message') ?: 'Unable to read WhatsApp media.');
        }

        $content = Http::withToken($this->accessToken())
            ->timeout(config('whatsapp.timeout', 20))
            ->get($metadata->json('url'));

        if (! $content->successful()) {
            throw new RuntimeException('Unable to download WhatsApp media.');
        }

        return [
            'body' => $content->body(),
            'mime_type' => $metadata->json('mime_type') ?: $content->header('Content-Type') ?: 'application/octet-stream',
            'file_size' => $metadata->json('file_size'),
        ];
    }

    public function businessPhoneNumber(): string
    {
        if ($this->account?->display_phone_number) {
            return $this->normalizePhone((string) $this->account->display_phone_number);
        }

        if (filled(config('whatsapp.display_phone_number'))) {
            return $this->normalizePhone((string) config('whatsapp.display_phone_number'));
        }

        $this->validateConfig();
        return Cache::remember('whatsapp.business_phone_number.'.$this->phoneNumberId(), now()->addHour(), function () {
            $response = Http::withToken($this->accessToken())->acceptJson()
                ->get($this->graphEndpoint($this->phoneNumberId()), [
                    'fields' => 'display_phone_number',
                ]);
            if (! $response->successful() || ! $response->json('display_phone_number')) {
                throw new RuntimeException($response->json('error.message') ?: 'Unable to read WhatsApp business number.');
            }
            return $this->normalizePhone($response->json('display_phone_number'));
        });
    }

    public function markAsRead(string $messageId): array
    {
        $this->validateConfig();
        $response = $this->client()->post($this->endpoint(), [
            'messaging_product' => 'whatsapp',
            'status' => 'read',
            'message_id' => $messageId,
        ]);
        return $this->responseArray($response);
    }

    public function sendTypingIndicator(string $messageId): array
    {
        $this->validateConfig();
        $response = $this->client()->post($this->endpoint(), [
            'messaging_product' => 'whatsapp',
            'status' => 'read',
            'message_id' => $messageId,
            'typing_indicator' => ['type' => 'text'],
        ]);
        return $this->responseArray($response);
    }

    public function findOrCreateContact(string $phone, ?string $name = null): WhatsAppContact
    {
        $phone = $this->normalizePhone($phone);
        $contact = WhatsAppContact::query()->firstOrNew(['phone' => $phone]);

        if (! $contact->exists) {
            $candidate = Customer::query()->where('phone', 'like', '%'.substr($phone, -8))->first();
            $seller = $candidate ? null : Seller::query()->where('phone', 'like', '%'.substr($phone, -8))->first();
            $employee = ($candidate || $seller) ? null : User::query()->where('phone', 'like', '%'.substr($phone, -8))->first();
            $contact->fill([
                'name' => $name ?: $candidate?->name ?: $seller?->name ?: $employee?->name,
                'customer_id' => $candidate?->id,
                'supplier_id' => $seller?->id,
                'employee_id' => $employee?->id,
            ]);
        } elseif ($name && ! $contact->name) {
            $contact->name = $name;
        }
        $contact->save();
        return $contact;
    }

    public function findOrCreateConversation(string $phone): WhatsAppConversation
    {
        $contact = $this->findOrCreateContact($phone);
        $conversation = WhatsAppConversation::query()
            ->where('whatsapp_account_id', $this->account?->id)
            ->where('whatsapp_contact_id', $contact->id)
            ->whereIn('status', ['open', 'pending'])
            ->latest('id')
            ->first();

        return $conversation ?: WhatsAppConversation::query()->create([
            'whatsapp_account_id' => $this->account?->id,
            'whatsapp_contact_id' => $contact->id,
            'phone' => $contact->phone,
            'status' => 'open',
        ]);
    }

    private function send(string $phone, array $payload, array $messageData, ?int $adminId): array
    {
        $this->validateConfig();
        $phone = $this->normalizePhone($phone);
        $contact = $this->findOrCreateContact($phone);
        $conversation = $this->findOrCreateConversation($phone);
        $messageData['raw_payload'] ??= $payload;
        $message = WhatsAppMessage::query()->create(array_merge($messageData, [
            'whatsapp_conversation_id' => $conversation->id,
            'whatsapp_account_id' => $this->account?->id,
            'whatsapp_contact_id' => $contact->id,
            'phone' => $phone,
            'direction' => 'outbound',
            'status' => 'pending',
            'sent_by' => $adminId,
        ]));

        try {
            $response = $this->client()->post($this->endpoint(), array_filter(array_merge([
                'messaging_product' => 'whatsapp',
                'recipient_type' => 'individual',
                'to' => $phone,
            ], $payload), fn ($value) => $value !== null));
            $data = $this->responseArray($response);
            $metaId = data_get($data, 'body.messages.0.id');
            $message->update([
                'meta_message_id' => $metaId,
                'meta_status' => $response->successful() ? 'accepted' : 'failed',
                'status' => $response->successful() ? 'sent' : 'failed',
                'response_payload' => $data['body'],
                'error_message' => $response->successful() ? null : (data_get($data, 'body.error.message') ?: 'Meta API request failed'),
            ]);
            if ($response->successful()) {
                $conversationUpdate = ['last_message' => $message->body, 'last_message_at' => now()];
                if ($adminId !== null) {
                    $conversationUpdate = array_merge($conversationUpdate, [
                        'automation_flow' => null,
                        'automation_step' => null,
                        'automation_completed_at' => now(),
                    ]);
                }
                $conversation->update($conversationUpdate);
                $contact->update(['last_message_at' => now()]);
            }
            return ['message' => $message->fresh(), 'api_response' => $data];
        } catch (\Throwable $e) {
            $message->update(['status' => 'failed', 'meta_status' => 'failed', 'error_message' => $e->getMessage()]);
            throw $e;
        }
    }

    private function client()
    {
        return Http::withToken($this->accessToken())
            ->acceptJson()
            ->asJson()
            ->timeout(config('whatsapp.timeout', 20));
    }

    private function endpoint(): string
    {
        return sprintf(
            'https://graph.facebook.com/%s/%s/messages',
            trim(config('whatsapp.api_version'), '/'),
            $this->phoneNumberId()
        );
    }

    private function graphEndpoint(string $path): string
    {
        return sprintf('https://graph.facebook.com/%s/%s', trim(config('whatsapp.api_version'), '/'), ltrim($path, '/'));
    }

    private function mediaType(?string $mime): string
    {
        return match (true) {
            str_starts_with((string) $mime, 'image/') => 'image',
            str_starts_with((string) $mime, 'audio/') => 'audio',
            str_starts_with((string) $mime, 'video/') => 'video',
            default => 'document',
        };
    }

    private function responseArray(Response $response): array
    {
        return ['successful' => $response->successful(), 'status_code' => $response->status(), 'body' => $response->json() ?: []];
    }

    private function productRetailerIdForCatalog($product): ?string
    {
        if (! $this->account) {
            return $product->meta_catalog_retailer_id;
        }

        return MetaCatalogProductSync::query()
            ->where('whatsapp_account_id', $this->account->id)
            ->where('product_id', $product->id)
            ->whereNull('variant_id')
            ->where('sync_status', 'synced')
            ->value('meta_catalog_retailer_id');
    }

    private function accessToken(): ?string
    {
        if ($this->platformBinding !== null) return $this->platformBinding['access_token'];
        return $this->account?->accessToken() ?: config('whatsapp.access_token');
    }

    private function phoneNumberId(): ?string
    {
        if ($this->platformBinding !== null) {
            if ($this->account && $this->account->phone_number_id !== $this->platformBinding['phone_number_id']) {
                throw new RuntimeException('WhatsApp account does not match the store binding');
            }
            return $this->platformBinding['phone_number_id'];
        }
        return $this->account?->phone_number_id ?: config('whatsapp.phone_number_id');
    }
}
