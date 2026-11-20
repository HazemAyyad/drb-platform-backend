<?php

namespace App\Models\Platform;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PlatformAuditLog extends PlatformModel
{
    protected $fillable = ['actor_id', 'action', 'subject_type', 'subject_id', 'before', 'after', 'ip_address'];

    protected $casts = ['before' => 'array', 'after' => 'array'];

    public function actor(): BelongsTo
    {
        return $this->belongsTo(PlatformUser::class, 'actor_id');
    }

    public function getActionLabelAttribute(): string
    {
        $authentication = ['auth.login' => 'تسجيل دخول', 'auth.logout' => 'تسجيل خروج',
            'auth.login_failed' => 'محاولة دخول غير ناجحة', 'platform_admin.created' => 'إنشاء مدير منصة'];
        if (isset($authentication[$this->action])) {
            return $authentication[$this->action];
        }
        [$resource, $action] = array_pad(explode('.', $this->action, 2), 2, '');
        $names = ['organizations' => 'مؤسسة', 'stores' => 'محل', 'plans' => 'خطة', 'subscriptions' => 'اشتراك'];
        $verbs = ['created' => 'إضافة', 'updated' => 'تعديل', 'deleted' => 'حذف'];

        return isset($names[$resource], $verbs[$action]) ? $verbs[$action].' '.$names[$resource] : 'عملية مسجلة';
    }

    public function getSubjectLabelAttribute(): string
    {
        return ['Organization' => 'مؤسسة', 'Store' => 'محل', 'Plan' => 'خطة',
            'Subscription' => 'اشتراك', 'PlatformUser' => 'حساب منصة'][$this->subject_type] ?? 'عملية دخول';
    }
}
