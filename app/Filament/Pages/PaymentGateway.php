<?php

namespace App\Filament\Pages;

use App\Services\PaymentGatewayFeeService;
use BackedEnum;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Facades\DB;
use UnitEnum;

class PaymentGateway extends Page
{
    public array $paymentFees = [];

    protected static ?string $title = 'Payment Gateway';

    protected static ?string $navigationLabel = 'Payment Gateway';

    protected static ?string $slug = 'payment-gateway';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-credit-card';

    protected static ?int $navigationSort = 12;

    protected static string|UnitEnum|null $navigationGroup = 'Layanan Digital';

    protected string $view = 'filament.pages.payment-gateway';

    public function mount(PaymentGatewayFeeService $fees): void
    {
        $this->paymentFees = $fees->all();
    }

    public function getViewData(): array
    {
        $transactions = DB::table('payment_gateway_transaksi');

        return [
            'paymentFeeMethods' => [
                'bca_va' => ['label' => 'BCA Virtual Account', 'type' => 'fixed', 'unit' => 'Rp', 'minimum' => 4000],
                'bni_va' => ['label' => 'BNI Virtual Account', 'type' => 'fixed', 'unit' => 'Rp', 'minimum' => 4000],
                'bri_va' => ['label' => 'BRI Virtual Account', 'type' => 'fixed', 'unit' => 'Rp', 'minimum' => 4000],
                'qris' => ['label' => 'QRIS', 'type' => 'percent', 'unit' => '%', 'minimum' => 0.70],
                'gopay' => ['label' => 'GoPay', 'type' => 'fixed', 'unit' => 'Rp', 'minimum' => 0],
                'dana' => ['label' => 'DANA', 'type' => 'fixed', 'unit' => 'Rp', 'minimum' => 0],
            ],
            'stats' => [
                'total' => (clone $transactions)->count(),
                'paid' => (clone $transactions)->where('status', 'paid')->count(),
                'pending' => (clone $transactions)->where('status', 'pending')->count(),
                'volume' => (float) (clone $transactions)->where('status', 'paid')->sum('total_bayar'),
                'fees' => (float) (clone $transactions)->where('status', 'paid')->sum('biaya_admin'),
            ],
            'recentTransactions' => (clone $transactions)
                ->orderByDesc('created_at')
                ->limit(10)
                ->get(),
        ];
    }

    public function savePaymentFees(PaymentGatewayFeeService $fees): void
    {
        $validated = $this->validate([
            'paymentFees.bca_va' => 'required|integer|min:4000|max:1000000',
            'paymentFees.bni_va' => 'required|integer|min:4000|max:1000000',
            'paymentFees.bri_va' => 'required|integer|min:4000|max:1000000',
            'paymentFees.qris' => 'required|numeric|min:0.70|max:100',
            'paymentFees.gopay' => 'required|integer|min:0|max:1000000',
            'paymentFees.dana' => 'required|integer|min:0|max:1000000',
        ]);

        $this->paymentFees = $fees->update($validated['paymentFees']);

        Notification::make()
            ->success()
            ->title('Biaya payment gateway diperbarui')
            ->body('Nilai baru tidak dapat lebih rendah dari biaya bawaan Xendit.')
            ->send();
    }
}
