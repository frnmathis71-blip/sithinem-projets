<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $default_amount_capacity
 * @property string $timezone
 * @property int $print_lead_minutes
 * @property bool $lao_ticket_button
 * @property string|null $contact_phone
 * @property int $offers_tab_position
 * @property int $menus_tab_position
 */
class RestaurantSetting extends Model
{
    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['default_amount_capacity' => 'integer', 'print_lead_minutes' => 'integer', 'lao_ticket_button' => 'boolean'];
    }

    /** "tel:" link for the public phone number, keeping only digits and a leading plus. */
    public function contactPhoneLink(): ?string
    {
        return $this->contact_phone ? 'tel:'.preg_replace('/(?!^\+)[^0-9]/', '', $this->contact_phone) : null;
    }

    /** The public phone number as French readers expect it: "09 72 15 68 19" (other formats are shown as typed). */
    public function contactPhoneLabel(): ?string
    {
        if (! $this->contact_phone) {
            return null;
        }
        $digits = (string) preg_replace('/\D/', '', $this->contact_phone);

        return strlen($digits) === 10 && str_starts_with($digits, '0') ? trim(chunk_split($digits, 2, ' ')) : $this->contact_phone;
    }
}
