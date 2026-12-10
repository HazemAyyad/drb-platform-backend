<?php

namespace App\Tenancy\Runtime;

use App\Models\User;
use App\Tenancy\Operations\OperationFailed;
use Illuminate\Support\Facades\Schema;

class AccountMail
{
    public function ready(): bool
    {
        $file = (string) config('platform_account_mail.password_file');

        return config('platform.mode') === 'platform' && config('platform_account_mail.enabled')
            && config('platform_account_mail.host') === 'smtp.hostinger.com'
            && in_array(config('platform_account_mail.port'), [465, 587], true)
            && filter_var(config('platform_account_mail.username'), FILTER_VALIDATE_EMAIL)
            && $file !== '' && is_file($file) && ! is_link($file) && is_readable($file);
    }

    public function welcomeCustomer(User $user): void
    {
        if ($this->ready() && Schema::hasColumn('platform_mail_outbox', 'category')) {
            app(NotificationMailOutbox::class)->user($user, 'أهلًا بك',
                'تم إنشاء حسابك في المتجر بنجاح. يمكنك تسجيل الدخول بالبريد الإلكتروني الذي سجلت به.', 'account');
        }
    }

    public function welcomeEmployee(User $user): void
    {
        if ($this->ready() && Schema::hasColumn('platform_mail_outbox', 'category')) {
            app(NotificationMailOutbox::class)->user($user, 'حساب الموظف جاهز',
                'تم إنشاء حسابك. سجّل الدخول إلى تطبيق الإدارة ببريدك الإلكتروني. إذا احتجت تعيين كلمة مرور، استخدم «نسيت كلمة المرور» من شاشة الدخول.', 'account');
        }
    }

    public function send(string $to, string $subject, string $body): void
    {
        if (! app()->runningInConsole()) {
            throw new OperationFailed('account_mail_worker_required');
        }
        app(ExternalDelivery::class)->smtp($this->settings(), $to, $subject, $body, 'emails.platform_account');
    }

    public function settings(): array
    {
        if (! $this->ready()) {
            throw new OperationFailed('account_mail_unavailable');
        }
        $settings = config('platform_account_mail');
        $password = @file_get_contents($settings['password_file'], length: 1025);
        if ($password === false || ($password = rtrim($password, "\r\n")) === '' || strlen($password) > 1024
            || str_contains($password, "\n") || str_contains($password, "\r")) {
            throw new OperationFailed('account_mail_password_invalid');
        }
        return [
            'host' => $settings['host'], 'port' => $settings['port'], 'username' => $settings['username'],
            'password' => $password, 'from_address' => $settings['username'], 'from_name' => $settings['from_name'],
        ];
    }
}
