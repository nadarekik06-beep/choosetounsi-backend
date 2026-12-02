<?php

namespace App\Services\Exchanges;

use App\Models\PlatformSetting;
use App\Support\Millimes;

/**
 * The admin "Exchanges" settings (platform_settings "exchanges.settings").
 * Amounts are frozen on each request when it is created: changing them never
 * alters an existing exchange.
 */
class ExchangeSettings
{
    public const KEY = 'exchanges.settings';

    public function all(): array
    {
        $d = config('exchanges.defaults');
        $s = (array) (PlatformSetting::getValue(self::KEY) ?? []);

        return [
            'enabled'                => (bool) ($s['enabled'] ?? $d['enabled']),
            'client_fee'             => Millimes::toFloat(Millimes::of($s['client_fee'] ?? $d['client_fee'])),
            'intigo_cost'            => Millimes::toFloat(Millimes::of($s['intigo_cost'] ?? $d['intigo_cost'])),
            'waive_fee_seller_fault' => (bool) ($s['waive_fee_seller_fault'] ?? $d['waive_fee_seller_fault']),
            'window_hours'           => max(1, (int) ($s['window_hours'] ?? $d['window_hours'])),
        ];
    }

    public function enabled(): bool
    {
        return $this->all()['enabled'];
    }

    /** What any visitor may know: never the delivery company's price. */
    public function publicInfo(): array
    {
        $s = $this->all();
        $policy = app(\App\Services\Returns\ReturnPolicy::class)->enabled();
        return [
            'enabled'                => $s['enabled'],
            'window_hours'           => $s['window_hours'],
            'exchange_fee'           => $s['client_fee'],
            'waive_fee_seller_fault' => $s['waive_fee_seller_fault'],
            'refund_window_hours'    => (int) \App\Models\Complaint::COMPLAINT_WINDOW_HOURS,
            'min_photos'             => $policy ? \App\Services\Returns\ReturnPolicy::MIN_PHOTOS : 1,
            'max_photos'             => $policy ? \App\Services\Returns\ReturnPolicy::MAX_PHOTOS : 5,
        ];
    }

    public function update(array $values, ?int $adminId): array
    {
        $next = array_merge($this->all(), array_intersect_key($values, config('exchanges.defaults')));
        PlatformSetting::setValue(self::KEY, [
            'enabled'                => (bool) $next['enabled'],
            'client_fee'             => Millimes::toDecimal(Millimes::of($next['client_fee'])),
            'intigo_cost'            => Millimes::toDecimal(Millimes::of($next['intigo_cost'])),
            'waive_fee_seller_fault' => (bool) $next['waive_fee_seller_fault'],
            'window_hours'           => max(1, (int) $next['window_hours']),
        ], $adminId);
        PlatformSetting::flushCache();

        return $this->all();
    }
}
