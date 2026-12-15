<?php

namespace App\Services\Platform;

use App\Models\Platform\StoreAccessToken;
use App\Tenancy\Operations\TenantFiles;
use App\Tenancy\TenantAccessDenied;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

/** Private compatibility storage; no legacy/public filesystem fallback. */
final class EmployeePrivateMedia
{
    public const UPLOAD_ROUTES = ['POST api/employee/edit/employee/task/images', 'POST api/employee/edit/occurrence/task/images',
        'POST api/create/special/task', 'POST api/update/special/task',
        'POST api/employee/edit/employee/sub/task/images', 'POST api/employee/edit/occurrence/sub/task/images',
        'POST api/create/employee/task', 'POST api/create/employee/task/v2', 'POST api/edit/employee/task',
        'POST api/create/employee', 'POST api/edit/employee'];

    private array $created = [];

    public const FOLDERS = ['MetaRemote', 'SocialMessages', 'DepositReceipts', 'EmployeePointsEvidence', 'SpecialTasksAdminImages', 'SpecialTasksAudio', 'SupSpecialTasksAdminImages', 'NoteAttachments','customerImages/ID','customerImages/License','sellerImages/ID','sellerImages/License','Projects/Images', 'Projects/PartnershipPapers', 'AssetsMedia/images', 'AssetsMedia/videos', 'Expenses/ExpensesMedia/images', 'Expenses/ExpensesMedia/videos',
        'Expenses/InvoiceImages', 'DestructionsMedia/images', 'DestructionsMedia/videos', 'Pictures', 'Papers',
        'MaintenanceFiles', 'MaintenanceServiceMedia', 'IncomingCheckImages/front', 'IncomingCheckImages/back', 'OutgoingChecksImages', 'OutgoingChecksImages/back',
        'PurchaseEvidence', 'DebtsReceipts', 'EmployeeImages', 'EmployeeDocumetImages', 'EmployeeTasksImages', 'AdminEmployeeTasksImages',
        'EmployeeSubTasks/EmployeeImages', 'EmployeeSubTasks/AdminImages', 'employeeTasksAudio',
        'EmployeeSignatures/Originals', 'EmployeeSignatures/Processed', 'SalaryReceipts/SignatureOriginals', 'SalaryReceipts/Signatures', 'SupportAttachments', 'ImportedAssets', 'profit-sale-media', 'SalesOrderMedia', 'SalesOrderNotes', 'CustomerSupportImages', 'PublicProductImages', 'PublicProductVideos'];

    private const FIELDS = ['profile_picture_url', 'paper_image', 'media_url', 'employee_image', 'employee_img', 'admin_img', 'image', 'image_url', 'image_path',
        'photo', 'avatar', 'audio', 'images', 'admin_images', 'employee_images', 'document_img', 'document_image', 'url', 'path',
        'resolved_path', 'original_path', 'processed_path', 'employee_signature_path', 'employee_signature_original_path',
        'imageUrl', 'videoUrl', 'profile_image_path', 'ID_image', 'license_image', 'receipt_image', 'receipt_images',
        'partnership_papers', 'customer_img', 'seller_img', 'front_image', 'back_image', 'img', 'invoice_img', 'media', 'media_files', 'files', 'file', 'file_path', 'poster_path', 'video_path',
        'product_image', 'product_viewImages', 'product_normalImages', 'product_image3d', 'product_variantImages', 'product_video'];

    public static function matches(Request $request): bool
    {
        return in_array($request->method(), ['GET', 'HEAD'], true) && (bool) preg_match('~^api/platform-media/[a-f0-9-]{36}/[a-f0-9-]{36}/.+$~D', $request->path());
    }

    public function authenticate(Request $request): StoreAccessToken
    {
        [$store, $tokenId, $relative, $expires, $signature] = $this->parts($request);
        $token = StoreAccessToken::find($tokenId);
        $expiryValid = ctype_digit($expires) && (int) $expires >= now()->timestamp && (int) $expires <= now()->timestamp + 900;
        $storeValid = $token && $token->store_id === $store;
        $signatureValid = $storeValid && preg_match('/^[a-f0-9]{64}$/D', $signature)
            && hash_equals($this->signature($store, $token, $relative, (int) $expires), $signature);
        if (! $expiryValid || ! $storeValid || ! $signatureValid) {
            Log::warning('tenant.private_media_denied', ['phase' => 'authentication', 'expiry_valid' => $expiryValid,
                'store_valid' => (bool) $storeValid, 'signature_valid' => (bool) $signatureValid,
                'expiry_length' => strlen($expires), 'signature_length' => strlen($signature),
                'raw_query_present' => (string) $request->server('QUERY_STRING', '') !== '']);
            throw new TenantAccessDenied('private_media_unavailable', 404);
        }

        return $token;
    }

    private function signature(string $store, StoreAccessToken $token, string $relative, int $expiry): string
    {
        $key = (string) config('app.key');
        if ($key === '') {
            throw new TenantAccessDenied('private_media_unavailable', 503);
        }

        return hash_hmac('sha256', $store.'|'.$token->id.'|'.$token->token_hash.'|'.$relative.'|'.$expiry, $key);
    }

    private function parts(Request $request): array
    {
        $path = explode('/', $request->path(), 5);
        $relative = rawurldecode($path[4] ?? '');
        $expires = (string) $request->query('expires', '');
        $signature = (string) $request->query('signature', '');
        // Some hosting layers discard query strings on image-extension requests.
        // Keep the capability in the path while accepting unexpired older links.
        $capability = explode('/', $relative, 3);
        if (count($capability) === 3 && ctype_digit($capability[0])
            && preg_match('/^[a-f0-9]{64}$/D', $capability[1])) {
            [$expires, $signature, $relative] = $capability;
        }
        $this->assertRelative($relative);
        return [$path[2] ?? '', $path[3] ?? '', $relative, $expires, $signature];
    }

    private function assertRelative(string $relative): void
    {
        if (! in_array(dirname($relative), self::FOLDERS, true)
            || strlen(basename($relative)) > 255
            || ! preg_match('/^[A-Za-z0-9_\x{0660}-\x{0669}\x{06f0}-\x{06f9}-](?:[A-Za-z0-9_. \x{0660}-\x{0669}\x{06f0}-\x{06f9}-]{0,253}[A-Za-z0-9_.\x{0660}-\x{0669}\x{06f0}-\x{06f9}-])?$/Du', basename($relative))
            || in_array(basename($relative), ['.', '..'], true)) {
            Log::warning('tenant.private_media_denied', ['phase' => 'path']);
            throw new TenantAccessDenied('private_media_unavailable', 404);
        }
    }

    public function path(string $relative): string
    {
        $this->assertRelative($relative);
        if (str_starts_with($relative, 'SocialMessages/')) {
            return app(MetaMedia::class)->path($relative);
        }
        if (str_starts_with($relative, 'MetaRemote/')) {
            return app(MetaRemoteMedia::class)->path($relative);
        }
        if (str_starts_with($relative, 'PublicProductImages/') || str_starts_with($relative, 'PublicProductVideos/')) {
            return app(PublicProductImages::class)->path($relative);
        }
        if (str_starts_with($relative, 'CustomerSupportImages/')) {
            return app(CustomerSupportImages::class)->path($relative);
        }
        if (str_starts_with($relative, 'ImportedAssets/')) {
            return app(ImportedMedia::class)->path($relative);
        }

        return app(TenantFiles::class)->path('employee-media/'.$relative);
    }

    public function remember(string $path): void
    {
        $this->created[] = $path;
    }

    public function finish(bool $committed): void
    {
        if (! $committed) {
            foreach ($this->created as $path) {
                if (is_file($path) && ! is_link($path)) {
                    @unlink($path);
                }
            }
        }
        $this->created = [];
    }

    public function read(Request $request): mixed
    {
        if (config('platform.mode') !== 'platform' || ! app(TenantContext::class)->active()) {
            abort(404);
        }
        [, , $relative] = $this->parts($request);
        if(str_starts_with($relative,'NoteAttachments/')) {
            $actor=(int)$request->user()?->id;
            abort_unless($actor > 0 && \App\Models\NoteAttachment::where('disk','tenant-private')->where('path',$relative)
                ->whereHas('note',fn($q)=>$q->where(fn($q)=>$q->where('owner_user_id',$actor)->orWhere('visibility',\App\Models\Note::VISIBILITY_PUBLIC)
                    ->orWhereHas('collaborators',fn($q)=>$q->where('user_id',$actor))))->exists(),404);
        }
        $path = $this->path($relative);
        if (! is_file($path) || is_link($path)) {
            Log::warning('tenant.private_media_denied', ['phase' => 'file', 'exists' => is_file($path), 'linked' => is_link($path)]);
            throw new TenantAccessDenied('private_media_unavailable', 404);
        }
        $mime = mime_content_type($path);
        $inline = in_array($mime, ['image/png', 'image/jpeg', 'image/webp', 'image/gif', 'image/avif', 'image/bmp',
            'image/tiff', 'image/x-ms-bmp', 'image/heic', 'image/heif',
            'video/mp4', 'video/quicktime', 'video/webm', 'video/x-msvideo', 'video/x-matroska', 'video/x-ms-wmv', 'video/3gpp',
            'audio/mpeg', 'audio/mp4', 'audio/ogg', 'audio/wav', 'audio/x-wav', 'audio/x-m4a', 'audio/aac', 'audio/x-hx-aac'], true);
        $importedSvg = str_starts_with($relative, 'ImportedAssets/') && str_ends_with($relative, '.svg') && $mime === 'image/svg+xml';
        $noteArchive=str_starts_with($relative,'NoteAttachments/') && in_array($mime,['application/zip','application/x-rar-compressed','application/vnd.rar'],true);
        if (! $inline && ! $importedSvg && ! $noteArchive && ! in_array($mime, ['application/pdf', 'text/plain', 'application/msword',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/vnd.ms-excel',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'], true)) {
            Log::warning('tenant.private_media_denied', ['phase' => 'media_type']);
            throw new TenantAccessDenied('private_media_unavailable', 404);
        }

        $response = response()->file($path, ['Content-Type' => $mime, 'Cache-Control' => 'private, no-store, no-transform',
            'X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => "default-src 'none'; sandbox",
            'Content-Disposition' => ($inline ? 'inline' : 'attachment').'; filename="'.basename($path).'"']);
        $response->setPrivate();

        return $response;
    }

    public function url(string $relative): string
    {
        $this->assertRelative($relative);
        $context = app(TenantContext::class);
        $token = $context->token();
        // Identical signed URLs within a minute allow image clients to coalesce reads.
        // Never extend the grant or the original 15-minute capability lifetime.
        $expiry = min(intdiv(now()->timestamp, 60) * 60 + 900, $token->expires_at->timestamp);
        $store = $context->store()->id;

        return rtrim((string) config('app.url'), '/').'/api/platform-media/'.$store.'/'.$token->id.'/'.$expiry.'/'.
            $this->signature($store, $token, $relative, $expiry).'/'.
            implode('/', array_map('rawurlencode', explode('/', $relative)));
    }

    public function rewrite(mixed $response): void
    {
        if (! $response instanceof Response && ! $response instanceof JsonResponse) {
            return;
        }
        if (! in_array($response->getStatusCode(), [200, 201], true) || ! str_contains((string) $response->headers->get('Content-Type'), 'application/json')) {
            return;
        }
        $context = app(TenantContext::class);
        $data = $response instanceof JsonResponse ? $response->getData(true) : json_decode($response->getContent(), true);
        if (! $context->active() || ! is_array($data)) {
            return;
        }
        $imported = app(ImportedMedia::class);
        $walk = function ($value, string $field = '', string $container = '') use (&$walk, $imported) {
            if (is_array($value)) {
                if (array_key_exists('check_id', $value)) {
                    $incoming = array_key_exists('from_customer', $value) || array_key_exists('from_seller', $value);
                    $folders = $incoming ? ['front_image' => 'IncomingCheckImages/front', 'back_image' => 'IncomingCheckImages/back']
                        : ['img' => 'OutgoingChecksImages', 'back_image' => 'OutgoingChecksImages/back'];
                    foreach ($folders as $key => $folder) {
                        if (isset($value[$key]) && is_string($value[$key]) && ! str_contains($value[$key], '/')) {
                            $value[$key] = $folder.'/'.$value[$key];
                        }
                    }
                }
                $result = [];
                foreach ($value as $key => $item) {
                    if ($key === 'fcm_token') {
                        continue;
                    }
                    $result[$key] = $walk($item, is_string($key) ? $key : $field, is_string($key) ? $field : $container);
                }

                return $result;
            }
            if (! is_string($value) || ! in_array($field, self::FIELDS, true)) {
                return $value;
            }
            $relative = $imported->reference($value, $field) ?? app(PublicProductImages::class)->reference($value) ?? app(MetaMedia::class)->reference($value)
                ?? app(MetaRemoteMedia::class)->reference($value)
                ?? $this->relativeReference($value, $field, $container);
            if ($relative === null) {
                return $value;
            }

            return $this->url($relative);
        };
        $data = $walk($data);
        if ($response instanceof JsonResponse) {
            $response->setData($data);
        } else {
            $response->setContent(json_encode($data, JSON_THROW_ON_ERROR));
        }
        $response->headers->set('Cache-Control', 'private, no-store');
    }

    private function relativeReference(string $value, string $field, string $container): ?string
    {
        $path = parse_url($value, PHP_URL_PATH);
        if (! is_string($path)) {
            return null;
        }
        $path = ltrim(rawurldecode($path), '/');
        if (str_starts_with($path, 'public/')) {
            $path = substr($path, 7);
        }
        foreach (self::FOLDERS as $folder) {
            if (str_starts_with($path, $folder.'/') && dirname($path) === $folder) {
                $this->assertRelative($path);

                return $path;
            }
        }
        if ($field === 'receipt_images' && ! str_contains($path, '/')
            && preg_match('/\.(?:png|jpg|jpeg|webp|gif|heic|heif|pdf|mp4|mov|webm|3gp|m4v|avi|mkv)$/Di', $path)) {
            $this->assertRelative('DebtsReceipts/'.$path);

            return 'DebtsReceipts/'.$path;
        }
        if (! str_contains($path, '/') && preg_match('/\.(?:png|jpg|jpeg|webp|gif|mp4|mov|webm|mp3|m4a|aac|wav)$/Di', $path)) {
            $folder = $field === 'admin_img' ? 'AdminEmployeeTasksImages' : 'EmployeeTasksImages';
            if ($field === 'audio') {
                $folder = 'employeeTasksAudio';
            }
            if (in_array($field, ['document_img', 'document_image'], true)) {
                $folder = 'EmployeeDocumetImages';
            }
            if ($field === 'employee_img' && in_array($container, ['employee', 'employee_details', 'employees', 'user'], true)) {
                $folder = 'EmployeeImages';
            }
            if (str_contains($container, 'sub')) {
                $folder = 'EmployeeSubTasks/'.($field === 'admin_img' ? 'AdminImages' : 'EmployeeImages');
            }

            $this->assertRelative($folder.'/'.$path);

            return $folder.'/'.$path;
        }

        return null;
    }
}
