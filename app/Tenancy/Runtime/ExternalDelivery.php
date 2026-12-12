<?php

namespace App\Tenancy\Runtime;

use App\Tenancy\Operations\OperationFailed;
use Illuminate\Mail\MailManager;
use Kreait\Firebase\Contract\Messaging;
use Kreait\Firebase\Factory;
use Kreait\Firebase\Messaging\CloudMessage;

/** No global credentials, fallback project, topics, or token supplied by an event. */
class ExternalDelivery
{
    public function mail(array $config, string $to, string $subject, string $body): void
    {
        $this->enabled();
        $this->smtp($config, $to, $subject, $body);
    }

    public function smtp(array $config, string $to, string $subject, string $body, ?string $template = null): void
    {
        $mailer = app(MailManager::class)->build([
            'transport' => 'smtp', 'scheme' => $config['port'] === 465 ? 'smtps' : 'smtp',
            'host' => $config['host'], 'port' => $config['port'],
            'username' => $config['username'], 'password' => $config['password'],
            'timeout' => 20, 'require_tls' => true,
        ]);
        $address = fn ($message) => $message->from($config['from_address'], $config['from_name'])->to($to)->subject($subject);
        if ($template === null) {
            $mailer->raw($body, $address);

            return;
        }
        $mailer->send(['html' => $template, 'raw' => $body], [
            'mailSubject' => $subject,
            'mailBody' => $body,
        ], $address);
    }

    public function push(array $config, string $token, array $data): void
    {
        $this->enabled();
        $messaging = $this->messaging($config);
        // Data-only: clients must verify shop/app/actor before showing anything.
        $messaging->send(CloudMessage::new()->withToken($token)->withData($data)
            ->withAndroidConfig(['priority' => 'high', 'ttl' => '300s'])
            ->withApnsConfig([
                'headers' => ['apns-push-type' => 'background', 'apns-priority' => '5'],
                'payload' => ['aps' => ['content-available' => 1]],
            ]));
    }

    protected function messaging(array $config): Messaging
    {
        return (new Factory)->withServiceAccount($config['service_account'])->withProjectId($config['project_id'])->createMessaging();
    }

    protected function enabled(): void
    {
        if (! config('platform_runtime.external_delivery_enabled')) {
            throw new OperationFailed('external_delivery_disabled');
        }
    }
}
