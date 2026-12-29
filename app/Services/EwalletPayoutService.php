<?php

namespace App\Services;

use App\Exceptions\InsufficientBalanceException;
use App\Models\EwalletPayout;
use App\Models\EwalletTransaction;
use App\Models\SystemConfig;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class EwalletPayoutService
{
    public const MIN_AMOUNT = 10000;

    public const MAX_AMOUNT = 10000000;

    public function __construct(
        private readonly EwalletService $ewallet,
        private readonly XenditPayoutGatewayService $xendit,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function options(): array
    {
        return [
            'aktif' => $this->xendit->isConfigured(),
            'channels' => $this->xendit->channels(),
            'biaya_admin' => $this->fee(),
            'minimum' => self::MIN_AMOUNT,
            'maksimum' => self::MAX_AMOUNT,
        ];
    }

    /**
     * @param  array{nominal: int, channel_code: string, account_number: string, account_holder_name: string, request_key: string}  $data
     * @return array{status: int, payload: array<string, mixed>}
     */
    public function request(User $user, array $data): array
    {
        if (! $this->xendit->isConfigured()) {
            return [
                'status' => 503,
                'payload' => ['message' => 'Pencairan belum tersedia karena konfigurasi Xendit belum lengkap.'],
            ];
        }

        if (! collect($this->xendit->channels())->contains('code', $data['channel_code'])) {
            throw ValidationException::withMessages([
                'channel_code' => 'Bank atau e-wallet tujuan tidak didukung.',
            ]);
        }

        $fee = $this->fee();

        try {
            $reserved = $this->ewallet->reservePayout(
                $user,
                (int) $data['nominal'],
                $fee,
                $data['request_key'],
                [
                    'destination_type' => str_starts_with($data['channel_code'], 'wallet_') ? 'ewallet' : 'bank',
                    'channel_code' => $data['channel_code'],
                    'channel_label' => collect($this->xendit->channels())
                        ->firstWhere('code', $data['channel_code'])['label'],
                    'account_number' => $data['account_number'],
                    'account_holder_name' => $data['account_holder_name'],
                ],
            );
        } catch (InsufficientBalanceException $exception) {
            return [
                'status' => 422,
                'payload' => [
                    'message' => 'Saldo E-Wallet tidak cukup untuk nominal dan biaya pencairan.',
                    'saldo' => $exception->saldo,
                    'dibutuhkan' => $exception->dibutuhkan,
                    'kurang' => $exception->dibutuhkan - $exception->saldo,
                ],
            ];
        }

        /** @var EwalletPayout $payout */
        $payout = $reserved['payout'];
        if ($payout->status !== 'pending') {
            return $this->response($reserved['transaction'], $payout, 200);
        }

        $result = $this->xendit->createPayout([
            'reference_id' => $payout->reference_id,
            'channel_code' => $payout->channel_code,
            'account_number' => $payout->account_number,
            'account_holder_name' => $payout->account_holder_name,
            'amount' => (int) $payout->nominal,
        ]);

        if ($result['connection_error']) {
            return $this->response($reserved['transaction'], $payout, 202, 'Permintaan sedang diproses. Status akan diperbarui setelah Xendit mengirim konfirmasi.');
        }

        $response = $result['response'];
        $body = $response->json() ?? [];
        if (! $response->successful()) {
            $message = data_get($body, 'message')
                ?? data_get($body, 'errors.0.message')
                ?? 'Xendit menolak permintaan pencairan.';

            if ($response->status() < 500) {
                $this->ewallet->finishPayout($payout, false, $message);

                return [
                    'status' => 422,
                    'payload' => ['message' => $message],
                ];
            }

            Log::warning('Respons Xendit payout belum dapat dipastikan.', [
                'reference_id' => $payout->reference_id,
                'status' => $response->status(),
            ]);

            return $this->response($reserved['transaction'], $payout, 202, 'Permintaan sedang diproses. Status akan diperbarui setelah Xendit mengirim konfirmasi.');
        }

        $providerId = (string) ($body['payout_id'] ?? '');
        if ($providerId !== '') {
            $this->ewallet->setPayoutProviderId($payout, $providerId);
        }

        $providerStatus = strtoupper((string) ($body['status'] ?? 'ACCEPTED'));
        if ($providerStatus === 'SUCCEEDED') {
            $this->ewallet->finishPayout($payout, true);
        } elseif ($providerStatus === 'REVERSED') {
            $this->ewallet->reversePayout($payout, 'Pencairan dibalik oleh jaringan pembayaran.');
        } elseif (in_array($providerStatus, ['FAILED', 'REJECTED', 'COMPLIANCE_REJECTED', 'CANCELLED'], true)) {
            $this->ewallet->finishPayout($payout, false, 'Pencairan ditolak Xendit.');
        }

        return $this->response(
            $reserved['transaction']->fresh(),
            $payout->fresh(),
            201,
            'Permintaan pencairan dikirim ke Xendit.',
        );
    }

    /**
     * Apply Xendit payout webhook; duplicate and non-terminal events are safe.
     *
     * @param  array<string, mixed>  $payload
     * @return array{status: int, message: string}
     */
    public function handleWebhook(array $payload, ?string $token): array
    {
        if (! $this->xendit->verifyWebhookToken($token)) {
            return ['status' => 403, 'message' => 'Token webhook tidak valid.'];
        }

        $reference = (string) (data_get($payload, 'data.reference_id')
            ?? $payload['reference_id']
            ?? '');
        $status = strtoupper((string) (data_get($payload, 'data.status')
            ?? $payload['status']
            ?? str_replace('V3_PAYOUT.', '', strtoupper((string) ($payload['event'] ?? '')))));
        if ($reference === '') {
            return ['status' => 422, 'message' => 'Referensi payout tidak ditemukan.'];
        }

        $payout = EwalletPayout::query()->where('reference_id', $reference)->first();
        if (! $payout) {
            return ['status' => 200, 'message' => 'Payout tidak dikenal, notifikasi diabaikan.'];
        }

        if (in_array($status, ['SUCCEEDED', 'SUCCESS'], true)) {
            $this->ewallet->finishPayout($payout, true);
        } elseif ($status === 'REVERSED') {
            $reason = (string) (data_get($payload, 'data.failure_code')
                ?? data_get($payload, 'data.failure_reason')
                ?? 'Pencairan dibalik oleh jaringan pembayaran.');
            $this->ewallet->reversePayout($payout, $reason);
        } elseif (in_array($status, ['FAILED', 'REJECTED', 'COMPLIANCE_REJECTED', 'CANCELLED'], true)) {
            $reason = (string) (data_get($payload, 'data.failure_code')
                ?? data_get($payload, 'data.failure_reason')
                ?? 'Pencairan gagal di Xendit.');
            $this->ewallet->finishPayout($payout, false, $reason);
        }

        return ['status' => 200, 'message' => 'Notifikasi payout diterima.'];
    }

    private function fee(): int
    {
        $value = SystemConfig::getValue('ewallet_payout_fee', 0);

        return max(0, (int) $value);
    }

    /**
     * @return array{status: int, payload: array<string, mixed>}
     */
    private function response(EwalletTransaction $transaction, EwalletPayout $payout, int $status, ?string $message = null): array
    {
        return [
            'status' => $status,
            'payload' => [
                'message' => $message,
                'data' => [
                    'reference_id' => $payout->reference_id,
                    'status' => $payout->status,
                    'nominal' => (float) $payout->nominal,
                    'biaya_admin' => (float) $payout->biaya_admin,
                    'saldo' => app(EwalletService::class)->saldo((int) $payout->id_anggota),
                ],
            ],
        ];
    }
}
