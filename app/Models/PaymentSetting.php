<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * The payment settings page (single row, id 1): editable without a deployment, every change is logged.
 *
 * @property bool $online_enabled
 * @property bool $onsite_enabled
 * @property string $sumup_mode
 * @property bool $onsite_requires_verified_phone
 * @property int $payment_timeout_minutes
 * @property string $online_disabled_message
 * @property string $online_label
 * @property string $online_description
 * @property string $onsite_label
 * @property string $onsite_description
 * @property string|null $notification_emails
 * @property bool $notify_success
 * @property bool $notify_failure
 */
class PaymentSetting extends Model
{
    public const MODES = ['test' => 'Test', 'live' => 'Production'];

    protected $guarded = [];

    public static function current(): self
    {
        return self::query()->findOrFail(1);
    }

    /** @return list<string> */
    public function notificationRecipients(): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/[,;\s]+/', (string) $this->notification_emails) ?: []), fn (string $email) => filter_var($email, FILTER_VALIDATE_EMAIL) !== false));
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'online_enabled' => 'boolean', 'onsite_enabled' => 'boolean', 'onsite_requires_verified_phone' => 'boolean',
            'payment_timeout_minutes' => 'integer', 'notify_success' => 'boolean', 'notify_failure' => 'boolean',
        ];
    }
}
