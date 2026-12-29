<?php

namespace App\Services;

use App\Models\SystemConfig;
use App\Support\AuditLogger;

class PaymentGatewayFeeService
{
    public const DEFAULTS = [
        'bca_va' => 4000,
        'bni_va' => 4000,
        'bri_va' => 4000,
        'qris' => 0.70,
        'gopay' => 1000,
        'dana' => 1000,
    ];

    public const MINIMUMS = [
        'bca_va' => 4000,
        'bni_va' => 4000,
        'bri_va' => 4000,
        'qris' => 0.70,
        'gopay' => 0,
        'dana' => 0,
    ];

    public function all(): array
    {
        $configured = SystemConfig::getValue('payment_gateway_fees', []);
        if (is_string($configured)) {
            $configured = json_decode($configured, true) ?: [];
        }

        $fees = [];
        foreach (self::DEFAULTS as $method => $default) {
            $minimum = self::MINIMUMS[$method];
            $configuredValue = (float) ($configured[$method] ?? $default);
            $fees[$method] = $method === 'qris'
                ? max($minimum, round($configuredValue, 2))
                : max($minimum, (int) $configuredValue);
        }

        return $fees;
    }

    public function fee(string $method): int|float
    {
        return $this->all()[$method] ?? 0;
    }

    public function feeForAmount(string $method, int|float $amount): int|float
    {
        $fee = $this->fee($method);

        return $method === 'qris'
            ? (int) round(((float) $amount * (float) $fee) / 100)
            : (int) $fee;
    }

    public function update(array $fees): array
    {
        $normalized = [];
        foreach (self::DEFAULTS as $method => $default) {
            $minimum = self::MINIMUMS[$method];
            $value = (float) ($fees[$method] ?? $default);
            $normalized[$method] = $method === 'qris'
                ? max($minimum, round($value, 2))
                : max($minimum, (int) $value);
        }

        $old = SystemConfig::getValue('payment_gateway_fees', self::DEFAULTS);
        SystemConfig::setValue(
            'payment_gateway_fees',
            $normalized,
            'Biaya Payment Gateway',
            'Biaya admin yang dikenakan ke anggota berdasarkan metode pembayaran.',
        );
        AuditLogger::log('payment_gateway_fees.update', null, ['fees' => $old], ['fees' => $normalized]);

        return $normalized;
    }
}
