<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

class XenditPayoutGatewayService
{
    /**
     * Xendit routing values for Indonesian domestic payout channels.
     *
     * @var array<string, array{type: string, value: string, label: string}>
     */
    private const CHANNELS = [
        'bank_bca' => ['type' => 'BANK', 'value' => 'ID_BCA', 'label' => 'BCA'],
        'bank_bni' => ['type' => 'BANK', 'value' => 'ID_BNI', 'label' => 'BNI'],
        'bank_bri' => ['type' => 'BANK', 'value' => 'ID_BRI', 'label' => 'BRI'],
        'bank_mandiri' => ['type' => 'BANK', 'value' => 'ID_MANDIRI', 'label' => 'Mandiri'],
        'bank_bsi' => ['type' => 'BANK', 'value' => 'ID_BSI', 'label' => 'BSI'],
        'bank_cimb' => ['type' => 'BANK', 'value' => 'ID_CIMB', 'label' => 'CIMB Niaga'],
        'bank_permata' => ['type' => 'BANK', 'value' => 'ID_PERMATA', 'label' => 'Permata'],
        'wallet_dana' => ['type' => 'WALLET', 'value' => 'ID_DANA', 'label' => 'DANA'],
        'wallet_gopay' => ['type' => 'WALLET', 'value' => 'ID_GOPAY', 'label' => 'GoPay'],
        'wallet_ovo' => ['type' => 'WALLET', 'value' => 'ID_OVO', 'label' => 'OVO'],
        'wallet_linkaja' => ['type' => 'WALLET', 'value' => 'ID_LINKAJA', 'label' => 'LinkAja'],
        'wallet_shopeepay' => ['type' => 'WALLET', 'value' => 'ID_SHOPEEPAY', 'label' => 'ShopeePay'],
    ];

    public function isConfigured(): bool
    {
        return (bool) config('services.xendit.enabled')
            && (string) config('services.xendit.secret_key') !== '';
    }

    /**
     * @return list<array{code: string, label: string}>
     */
    public function channels(): array
    {
        return array_map(
            static fn (string $code, array $channel): array => [
                'code' => $code,
                'label' => $channel['label'],
            ],
            array_keys(self::CHANNELS),
            array_values(self::CHANNELS),
        );
    }

    /**
     * @param  array<string, string|int>  $data
     * @return array{response: Response|null, connection_error: bool}
     */
    public function createPayout(array $data): array
    {
        $channel = self::CHANNELS[$data['channel_code']];
        $nameParts = preg_split('/\s+/', trim($data['account_holder_name']), 2) ?: [];
        $recipient = [
            'type' => 'INDIVIDUAL',
            'given_name' => $nameParts[0] ?? $data['account_holder_name'],
            'surname' => $nameParts[1] ?? $nameParts[0] ?? $data['account_holder_name'],
            'relationship' => 'CUSTOMER',
            'account_details' => [
                'currency' => 'IDR',
                'account_country' => 'ID',
                'account_holder_name' => $data['account_holder_name'],
                'account_number' => $data['account_number'],
                'routing_type_1' => $channel['type'],
                'routing_value_1' => $channel['value'],
            ],
        ];

        $response = null;
        try {
            $response = Http::withBasicAuth((string) config('services.xendit.secret_key'), '')
                ->withHeaders([
                    'Idempotency-key' => $data['reference_id'],
                    'Api-version' => '2025-09-01',
                ])
                ->acceptJson()
                ->asJson()
                ->timeout(30)
                ->post(rtrim((string) config('services.xendit.api_url'), '/').'/v3/payouts', [
                    'reference_id' => $data['reference_id'],
                    'recipient' => $recipient,
                    'payout_details' => [
                        'source_currency' => 'IDR',
                        'source_amount' => (int) $data['amount'],
                        'destination_currency' => 'IDR',
                    ],
                    'source_of_fund' => (string) config('services.xendit.source_of_fund'),
                    'purpose_code' => (string) config('services.xendit.purpose_code'),
                    'description' => 'Pencairan saldo E-Wallet Koperasi',
                ]);
        } catch (ConnectionException) {
            return ['response' => null, 'connection_error' => true];
        }

        return ['response' => $response, 'connection_error' => false];
    }

    public function verifyWebhookToken(?string $token): bool
    {
        $expected = (string) config('services.xendit.webhook_token');

        return $expected !== '' && is_string($token) && hash_equals($expected, $token);
    }
}
