<?php

namespace Tests\Feature;

use App\Filament\Pages\DashboardPpob;
use App\Filament\Resources\Simpanans\Pages\ListSimpanans;
use App\Models\Cicilan;
use App\Models\EwalletPayout;
use App\Models\EwalletTransaction;
use App\Models\Pinjaman;
use App\Models\Simpanan;
use App\Models\SystemConfig;
use App\Models\User;
use App\Services\PaymentGatewayFeeService;
use App\Support\EwalletService;
use App\Support\MidtransService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Alur E-Wallet Cooperation:
 * topup (menunggu verifikasi) → disetujui admin → dipakai bayar PPOB.
 */
class EwalletTest extends TestCase
{
    use DatabaseTransactions;

    private function anggota(): User
    {
        return User::factory()->create([
            'role' => 'anggota',
            'status' => 'aktif',
            'jenis_kelamin' => 'L',
            'tgl_lahir' => '1995-01-01',
            'pekerjaan' => 'Karyawan',
            'alamat' => 'Jl. Contoh No. 1',
        ]);
    }

    private function isiSaldo(User $user, float $nominal = 200000): void
    {
        $trx = app(EwalletService::class)->buatPermintaanTopup($user->id, $nominal, 'transfer');
        app(EwalletService::class)->setujuiTopup($trx);
    }

    public function test_saldo_awal_saldo_nol_saat_dompet_baru_dibuat(): void
    {
        $user = $this->anggota();
        Sanctum::actingAs($user, ['*']);

        $this->getJson('/api/anggota/ewallet')
            ->assertOk()
            ->assertJsonPath('data.saldo', 0)
            ->assertJsonPath('data.topup_pending', 0)
            ->assertJsonStructure(['data' => ['saldo', 'topup_pending', 'riwayat_singkat', 'total_topup', 'total_pembayaran']]);
    }

    public function test_permintaan_topup_berstatus_pending_sampai_disetujui(): void
    {
        $user = $this->anggota();
        Sanctum::actingAs($user, ['*']);

        $this->postJson('/api/anggota/ewallet/topup', ['nominal' => 150000, 'metode' => 'transfer_bca'])
            ->assertCreated()
            ->assertJsonPath('data.status', 'pending');

        // Saldo belum berubah sebelum disetujui
        $this->getJson('/api/anggota/ewallet')
            ->assertJsonPath('data.saldo', 0)
            ->assertJsonPath('data.topup_pending', 1);

        $trx = EwalletTransaction::where('id_anggota', $user->id)->latest('id')->first();
        app(EwalletService::class)->setujuiTopup($trx);

        $this->getJson('/api/anggota/ewallet')
            ->assertJsonPath('data.saldo', 150000)
            ->assertJsonPath('data.topup_pending', 0)
            ->assertJsonPath('data.total_topup', 150000);
    }

    public function test_topup_ditolak_tidak_mengubah_saldo(): void
    {
        $user = $this->anggota();
        Sanctum::actingAs($user, ['*']);

        $trx = app(EwalletService::class)->buatPermintaanTopup($user->id, 75000, 'qr');
        app(EwalletService::class)->tolakTopup($trx);

        $this->assertSame('gagal', $trx->fresh()->status);
        $this->getJson('/api/anggota/ewallet')->assertJsonPath('data.saldo', 0);
    }

    public function test_validasi_nominal_topup(): void
    {
        Sanctum::actingAs($this->anggota(), ['*']);

        $this->postJson('/api/anggota/ewallet/topup', ['nominal' => 5000, 'metode' => 'transfer'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['nominal']);

        $this->postJson('/api/anggota/ewallet/topup', ['nominal' => 99999999, 'metode' => 'transfer'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['nominal']);

        $this->postJson('/api/anggota/ewallet/topup', ['nominal' => 20000, 'metode' => 'dana'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['metode']);
    }

    public function test_anggota_belum_lengkap_dikunci_dari_endpoint_ewallet(): void
    {
        // Pendaftaran lewat formulir (belum lengkapi profil) → belum boleh pakai e-wallet
        $pending = User::factory()->create(['role' => 'anggota', 'status' => 'aktif']);
        Sanctum::actingAs($pending, ['*']);

        $this->getJson('/api/anggota/ewallet')
            ->assertForbidden()
            ->assertJsonPath('code', 'PROFILE_INCOMPLETE');
    }

    public function test_pembayaran_ppob_dengan_saldo_ewallet(): void
    {
        $user = $this->anggota();
        $this->isiSaldo($user, 200000);
        Sanctum::actingAs($user, ['*']);

        $before = DB::table('ewallets')->where('id_anggota', $user->id)->value('saldo');

        $response = $this->postJson('/api/anggota/ppob/order', [
            'kode_produk' => 'TSEL10',   // harga 11.000
            'jenis_produk' => 'pulsa',
            'nomor_tujuan' => '081234567890',
            'payment_method' => 'ewallet',
        ])->assertCreated();

        $this->assertTrue($response->json('paid'));
        // Saldo 200.000 dipotong 11.000 → 189.000
        $this->assertSame(189000.0, (float) app(EwalletService::class)->saldo($user->id));
        $this->assertEqualsWithDelta((float) $before, 200000, 0.01);

        // Transaksi PPOB langsung lunas & tercatat di mutasi e-wallet
        $ppob = DB::table('ppob_transaksi')->where('id_anggota', $user->id)->latest('id_transaksi')->first();
        $this->assertSame('success', $ppob->status);

        $payment = DB::table('payment_gateway_transaksi')->where('id_anggota', $user->id)->latest('id')->first();
        $this->assertSame('paid', $payment->status);
        $this->assertNotNull($payment->paid_at);

        $mutasi = EwalletTransaction::where('id_anggota', $user->id)->where('tipe', 'bayar')->first();
        $this->assertNotNull($mutasi);
        $this->assertSame(11000.0, (float) $mutasi->nominal);
        $this->assertSame(189000.0, (float) $mutasi->balance_after);
    }

    public function test_pembayaran_ditolak_bila_saldo_ewallet_kurang(): void
    {
        $user = $this->anggota();
        $this->isiSaldo($user, 12000);
        Sanctum::actingAs($user, ['*']);

        $jumlahAwal = DB::table('ppob_transaksi')->where('id_anggota', $user->id)->count();

        $this->postJson('/api/anggota/ppob/order', [
            'kode_produk' => 'TSEL50',   // harga 52.000 > saldo
            'jenis_produk' => 'pulsa',
            'nomor_tujuan' => '081234567890',
            'payment_method' => 'ewallet',
        ])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Saldo E-Wallet tidak cukup. Topup saldo dulu sebelum membeli produk ini.')
            ->assertJsonPath('kurang', 40000);

        // Tidak ada transaksi yatim & saldo tetap
        $this->assertSame($jumlahAwal, DB::table('ppob_transaksi')->where('id_anggota', $user->id)->count());
        $this->assertSame(12000.0, (float) app(EwalletService::class)->saldo($user->id));
    }

    public function test_dashboard_ppob_menampilkan_statistik_ewallet(): void
    {
        $user = $this->anggota();
        $this->isiSaldo($user, 300000);
        Sanctum::actingAs(User::factory()->admin()->create(), ['*']);

        $data = (new DashboardPpob)->getViewData();

        $this->assertArrayHasKey('ewalletStats', $data);
        $this->assertSame(300000.0, $data['ewalletStats']['total_saldo']);
        $this->assertSame(300000.0, $data['ewalletStats']['topup_bulan']);

        // HanyaTopup milik user ini yang diperiksa (DB dev bisa punya data lain)
        $pending = EwalletTransaction::where('id_anggota', $user->id)
            ->where('tipe', 'topup')
            ->where('status', 'pending')
            ->count();
        $this->assertSame(0, $pending);

        // Permintaan baru → masuk daftar pending dashboard
        $trx = app(EwalletService::class)->buatPermintaanTopup($user->id, 50000, 'transfer_bri');

        $data = (new DashboardPpob)->getViewData();
        $this->assertContains($trx->id, $data['ewalletPending']->pluck('id')->all());
    }

    public function test_admin_menyetujui_topup_dari_dashboard(): void
    {
        $user = $this->anggota();
        $trx = app(EwalletService::class)->buatPermintaanTopup($user->id, 120000, 'transfer');
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        (new DashboardPpob)->approveTopup($trx->id);

        $this->assertSame('sukses', $trx->fresh()->status);
        $this->assertSame(120000.0, (float) app(EwalletService::class)->saldo($user->id));

        // Menolak permintaan yang sudah diproses tidak boleh menggandakan saldo
        (new DashboardPpob)->approveTopup($trx->id);
        $this->assertSame(120000.0, (float) app(EwalletService::class)->saldo($user->id));
    }

    public function test_tombol_setujui_dari_dashboard_berfungsi(): void
    {
        $user = $this->anggota();
        $trx = app(EwalletService::class)->buatPermintaanTopup($user->id, 80000, 'transfer_bsi');

        $this->actingAs(User::factory()->admin()->create());
        Filament::setCurrentPanel('admin');

        Livewire::test(DashboardPpob::class)
            ->assertSuccessful()
            ->assertSee('Tracking E-Wallet')
            ->assertSee('Permintaan Topup Menunggu Verifikasi')
            ->call('approveTopup', $trx->id);

        $this->assertSame('sukses', $trx->fresh()->status);
        $this->assertSame(80000.0, (float) app(EwalletService::class)->saldo($user->id));
    }

    public function test_admin_can_save_gateway_fees_per_method_from_ppob_dashboard(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        Filament::setCurrentPanel('admin');

        Livewire::test(DashboardPpob::class)
            ->assertSee('Biaya Admin per Metode Pembayaran')
            ->set('paymentFees.bca_va', 4500)
            ->set('paymentFees.qris', 1.25)
            ->call('savePaymentFees')
            ->assertHasNoErrors();

        $fees = app(PaymentGatewayFeeService::class);
        $this->assertSame(4500, $fees->fee('bca_va'));
        $this->assertSame(1.25, $fees->fee('qris'));
    }

    public function test_halaman_dashboard_ppob_render_punya_http(): void
    {
        $this->actingAs(User::factory()->admin()->create());

        $response = $this->get('/admin/dashboard-ppob');

        $this->assertTrue(
            $response->isSuccessful(),
            'Dashboard PPOB gagal dengan HTTP '.$response->getStatusCode()
        );
        $response->assertSee('Tracking E-Wallet');
    }

    public function test_halaman_pengaturan_dan_payment_gateway_render_punya_http(): void
    {
        $this->actingAs(User::factory()->admin()->create());

        $this->get('/admin/pengaturan')
            ->assertSuccessful()
            ->assertSee('Backup Data');

        $this->get('/admin/payment-gateway')
            ->assertSuccessful()
            ->assertSee('Biaya per Metode Pembayaran')
            ->assertSee('0,70');
    }

    public function test_biaya_bawaan_xendit_tidak_bisa_diturunkan(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        Filament::setCurrentPanel('admin');

        Livewire::test(DashboardPpob::class)
            ->set('paymentFees.bca_va', 3999)
            ->set('paymentFees.qris', 0.69)
            ->call('savePaymentFees')
            ->assertHasErrors([
                'paymentFees.bca_va',
                'paymentFees.qris',
            ]);
    }

    public function test_admin_dapat_menghapus_simpanan_dari_halaman_manajemen(): void
    {
        $admin = User::factory()->admin()->create();
        $member = User::factory()->create();
        $saving = Simpanan::create([
            'id_anggota' => $member->id,
            'jenis' => 'sukarela',
            'nominal' => 125000,
            'bunga' => 0,
            'status' => 'aktif',
        ]);

        $this->actingAs($admin);
        Filament::setCurrentPanel('admin');

        Livewire::test(ListSimpanans::class)
            ->call('deleteSimpanan', $saving->id)
            ->assertHasNoErrors();

        $this->assertDatabaseMissing('simpanans', ['id' => $saving->id]);
    }

    /* ─────────────────── Topup dari simpanan sendiri (instan) ─────────────────── */

    private function simpanan(User $user, string $jenis, float $nominal): Simpanan
    {
        return Simpanan::create([
            'id_anggota' => $user->id,
            'jenis' => $jenis,
            'nominal' => $nominal,
            'bunga' => 0,
            'status' => 'aktif',
        ]);
    }

    public function test_pindah_dari_simpanan_menambah_saldo_seketika(): void
    {
        $user = $this->anggota();
        $this->simpanan($user, 'sukarela', 400000);
        Sanctum::actingAs($user, ['*']);

        $this->postJson('/api/anggota/ewallet/pindah', ['nominal' => 150000, 'jenis' => 'sukarela'])
            ->assertCreated()
            ->assertJsonPath('data.saldo', 150000);

        // Simpanan berkurang, saldo e-wallet bertambah
        $this->assertSame(250000.0, (float) $this->simpananTersedia($user, 'sukarela'));

        $mutasi = EwalletTransaction::where('id_anggota', $user->id)->where('tipe', 'pindah')->first();
        $this->assertSame('sukses', $mutasi->status);
        $this->assertSame(150000.0, (float) $mutasi->nominal);
    }

    public function test_pindah_dari_simpanan_menggunakan_antrean_fifo(): void
    {
        $user = $this->anggota();
        $lama = $this->simpanan($user, 'sukarela', 100000);
        $baru = $this->simpanan($user, 'sukarela', 200000);
        Sanctum::actingAs($user, ['*']);

        $this->postJson('/api/anggota/ewallet/pindah', ['nominal' => 150000, 'jenis' => 'sukarela'])
            ->assertCreated();

        $this->assertSame(0.0, (float) $lama->fresh()->nominal);
        $this->assertSame(150000.0, (float) $baru->fresh()->nominal);
    }

    public function test_pindah_ditolak_bila_saldo_simpanan_kurang(): void
    {
        $user = $this->anggota();
        $this->simpanan($user, 'sukarela', 30000);
        Sanctum::actingAs($user, ['*']);

        $this->postJson('/api/anggota/ewallet/pindah', ['nominal' => 75000, 'jenis' => 'sukarela'])
            ->assertUnprocessable()
            ->assertJsonPath('tersedia', 30000);

        $this->assertSame(0.0, (float) app(EwalletService::class)->saldo($user->id));
    }

    public function test_anggota_dapat_membayar_setoran_simpanan_dari_ewallet(): void
    {
        $user = $this->anggota();
        $this->simpanan($user, 'pokok', 500000);
        $this->isiSaldo($user, 100000);
        Sanctum::actingAs($user, ['*']);

        $this->postJson('/api/anggota/ewallet/bayar-simpanan', [
            'jenis' => 'sukarela',
            'nominal' => 25000,
        ])->assertCreated()
            ->assertJsonPath('saldo', 75000);

        $this->assertSame(75000.0, (float) app(EwalletService::class)->saldo($user->id));
        $this->assertSame(25000.0, $this->simpananTersedia($user, 'sukarela'));
        $this->getJson('/api/anggota/ewallet')
            ->assertJsonPath('data.total_topup', 100000)
            ->assertJsonPath('data.total_pembayaran', 25000);
    }

    public function test_anggota_dapat_membayar_cicilan_dari_ewallet(): void
    {
        $user = $this->anggota();
        $loan = Pinjaman::query()->create([
            'id_anggota' => $user->id,
            'tipe' => 'qard',
            'nominal' => 50000,
            'sisa_pinjaman' => 50000,
            'tenor' => 1,
            'angsuran' => 50000,
            'status' => 'aktif',
        ]);
        $installment = Cicilan::query()->create([
            'id_pinjaman' => $loan->id,
            'id_anggota' => $user->id,
            'cicilan_ke' => 1,
            'nominal' => 50000,
            'tgl_tempo' => now()->toDateString(),
            'status' => 'belumbayar',
        ]);
        $this->isiSaldo($user, 100000);
        Sanctum::actingAs($user, ['*']);

        $this->postJson('/api/anggota/ewallet/bayar-cicilan', [
            'id_cicilan' => $installment->id,
        ])->assertCreated()
            ->assertJsonPath('saldo', 50000);

        $this->assertSame('terbayar', $installment->fresh()->status);
        $this->assertSame('lunas', $loan->fresh()->status);
        $this->assertDatabaseHas('pembayarans', [
            'id_cicilan' => $installment->id,
            'nominal' => 50000,
            'metode' => 'e-wallet',
            'status' => 'selesai',
        ]);
        $this->assertSame(50000.0, (float) app(EwalletService::class)->saldo($user->id));
    }

    public function test_transfer_anggota_masuk_bukan_topup(): void
    {
        $sender = $this->anggota();
        $recipient = $this->anggota();
        $this->isiSaldo($sender, 100000);
        Sanctum::actingAs($sender, ['*']);

        $this->postJson('/api/anggota/ewallet/transfer', [
            'penerima' => $recipient->username,
            'nominal' => 20000,
            'request_key' => '3a6bc825-1552-41a2-93a6-68f75bfc701c',
        ])->assertCreated();

        $this->assertSame(80000.0, (float) app(EwalletService::class)->saldo($sender->id));
        $this->assertSame(20000.0, (float) app(EwalletService::class)->saldo($recipient->id));

        Sanctum::actingAs($recipient, ['*']);
        $this->getJson('/api/anggota/ewallet')
            ->assertJsonPath('data.total_topup', 0)
            ->assertJsonPath('data.total_transfer_masuk', 20000);
    }

    public function test_payout_gagal_mengembalikan_saldo_dan_dicatat_terpisah(): void
    {
        config([
            'services.xendit.enabled' => true,
            'services.xendit.secret_key' => 'test-secret',
            'services.xendit.webhook_token' => 'test-callback',
            'services.xendit.api_url' => 'https://api.xendit.co',
        ]);
        SystemConfig::setValue('ewallet_payout_fee', 2500);
        Http::fake([
            '*' => Http::response(['payout_id' => 'payout-test-1', 'status' => 'ACCEPTED'], 201),
        ]);

        $user = $this->anggota();
        $this->isiSaldo($user, 100000);
        Sanctum::actingAs($user, ['*']);

        $this->postJson('/api/anggota/ewallet/payout', [
            'nominal' => 10000,
            'channel_code' => 'bank_bca',
            'account_number' => '1234567890',
            'account_holder_name' => 'Nama Anggota',
            'request_key' => '14f23a30-91a6-438e-965b-9a9fc82241fc',
        ])->assertCreated()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.saldo', 87500);

        $payout = EwalletPayout::query()->firstOrFail();
        $this->postJson('/api/payment/xendit/payout-notify', [
            'event' => 'payout.failed',
            'data' => [
                'reference_id' => $payout->reference_id,
                'status' => 'FAILED',
                'failure_code' => 'INVALID_DESTINATION',
            ],
        ], ['x-callback-token' => 'test-callback'])->assertOk();

        $this->assertSame(100000.0, (float) app(EwalletService::class)->saldo($user->id));
        $this->assertSame('gagal', $payout->fresh()->status);
        $this->assertSame(12500.0, (float) EwalletTransaction::query()
            ->where('id_anggota', $user->id)->where('tipe', 'pengembalian')->value('nominal'));
        $this->getJson('/api/anggota/ewallet')
            ->assertJsonPath('data.total_topup', 100000)
            ->assertJsonPath('data.total_pengembalian', 12500);
    }

    public function test_payout_yang_dibalik_setelah_sukses_mengembalikan_saldo_satu_kali(): void
    {
        config([
            'services.xendit.enabled' => true,
            'services.xendit.secret_key' => 'test-secret',
            'services.xendit.webhook_token' => 'test-callback',
            'services.xendit.api_url' => 'https://api.xendit.co',
        ]);
        SystemConfig::setValue('ewallet_payout_fee', 2500);
        Http::fake([
            '*' => Http::response(['payout_id' => 'payout-test-reversed', 'status' => 'ACCEPTED'], 201),
        ]);

        $user = $this->anggota();
        $this->isiSaldo($user, 100000);
        Sanctum::actingAs($user, ['*']);
        $response = $this->postJson('/api/anggota/ewallet/payout', [
            'nominal' => 10000,
            'channel_code' => 'bank_bca',
            'account_number' => '1234567890',
            'account_holder_name' => 'Nama Anggota',
            'request_key' => '49a975e4-344f-4dcf-9917-b0a996be53b7',
        ])->assertCreated();

        $payout = EwalletPayout::query()->firstOrFail();
        $callback = ['x-callback-token' => 'test-callback'];
        $this->postJson('/api/payment/xendit/payout-notify', [
            'event' => 'v3_payout.succeeded',
            'data' => ['reference_id' => $payout->reference_id],
        ], $callback)->assertOk();
        $this->assertSame('sukses', $payout->fresh()->status);
        $this->assertSame(87500.0, (float) app(EwalletService::class)->saldo($user->id));

        $reversed = [
            'event' => 'v3_payout.reversed',
            'data' => ['reference_id' => $payout->reference_id, 'failure_code' => 'TRANSFER_ERROR'],
        ];
        $this->postJson('/api/payment/xendit/payout-notify', $reversed, $callback)->assertOk();
        $this->postJson('/api/payment/xendit/payout-notify', $reversed, $callback)->assertOk();

        $this->assertSame('gagal', $payout->fresh()->status);
        $this->assertSame(100000.0, (float) app(EwalletService::class)->saldo($user->id));
        $this->assertSame(1, EwalletTransaction::query()
            ->where('id_anggota', $user->id)->where('tipe', 'pengembalian')->count());
    }

    private function simpananTersedia(User $user, string $jenis): float
    {
        return (float) DB::table('simpanans')
            ->where('id_anggota', $user->id)
            ->where('jenis', $jenis)
            ->where('status', 'aktif')
            ->sum('nominal');
    }

    /* ─────────────────── Payment Gateway (Midtrans) ─────────────────── */

    /** Aktifkan Midtrans dengan server key palsu (dalam sandbox). */
    private function aktifkanMidtrans(): void
    {
        config([
            'services.midtrans.enabled' => true,
            'services.midtrans.server_key' => 'SB-Mid-server-TESTKEY123',
            'services.midtrans.api_url' => 'https://api.sandbox.midtrans.com/v2',
        ]);
    }

    private function notifikasi(string $orderId, string $status, string $statusCode = '200', string $amount = '100000'): array
    {
        $key = (string) config('services.midtrans.server_key');

        return [
            'order_id' => $orderId,
            'transaction_status' => $status,
            'status_code' => $statusCode,
            'gross_amount' => $amount,
            'payment_type' => 'bank_transfer',
            'fraud_status' => 'accept',
            'signature_key' => hash('sha512', $orderId.$statusCode.$amount.$key),
        ];
    }

    public function test_topup_qris_menolak_saat_gateway_belum_dikonfigurasi(): void
    {
        Sanctum::actingAs($this->anggota(), ['*']);

        // .env masih memakai placeholder → gateway belum aktif
        $this->assertFalse(app(MidtransService::class)->isConfigured());

        $this->postJson('/api/anggota/ewallet/topup', ['nominal' => 50000, 'metode' => 'midtrans_qris'])
            ->assertStatus(503);
    }

    public function test_charge_qris_membuat_permintaan_dengan_payment_url(): void
    {
        $this->aktifkanMidtrans();
        Http::fake([
            '*' => Http::response([
                'token' => 'abc-token-123',
                'redirect_url' => 'https://app.midtrans.com/snap/abc-token-123',
                'actions' => [
                    ['name' => 'qr_string', 'value' => '00020101BRID1234'],
                ],
                'expiry_time' => '2026-01-01 10:00:00',
            ], 201),
        ]);

        $user = $this->anggota();
        Sanctum::actingAs($user, ['*']);

        $this->postJson('/api/anggota/ewallet/topup', ['nominal' => 100000, 'metode' => 'midtrans_qris'])
            ->assertCreated()
            ->assertJsonPath('data.gateway', 'midtrans')
            ->assertJsonPath('data.payment_url', 'https://app.midtrans.com/snap/abc-token-123')
            ->assertJsonPath('data.qris_string', '00020101BRID1234');

        $this->assertSame(0.0, (float) app(EwalletService::class)->saldo($user->id));
    }

    public function test_webhook_menolak_signature_salah(): void
    {
        $this->aktifkanMidtrans();

        $payload = $this->notifikasi('TOPUP-123', 'capture');
        $payload['signature_key'] = 'signature-palsu';

        $this->postJson('/api/payment/midtrans/notify', $payload)->assertForbidden();
    }

    public function test_webhook_kreditkan_saldo_dan_hanya_sekali(): void
    {
        $this->aktifkanMidtrans();

        $user = $this->anggota();
        $trx = app(EwalletService::class)->buatPermintaanTopup($user->id, 100000, 'midtrans_qris');
        $trx->forceFill(['gateway' => 'midtrans'])->save();

        $payload = $this->notifikasi($trx->ref_id, 'capture', '200', '100000');

        $this->postJson('/api/payment/midtrans/notify', $payload)->assertOk();

        $this->assertSame(100000.0, (float) app(EwalletService::class)->saldo($user->id));
        $this->assertSame('sukses', $trx->fresh()->status);

        // Notifikasi berulang tidak boleh menambah saldo lagi
        $this->postJson('/api/payment/midtrans/notify', $payload)->assertOk();
        $this->assertSame(100000.0, (float) app(EwalletService::class)->saldo($user->id));
    }

    public function test_webhook_status_pending_tidak_mengubah_saldo(): void
    {
        $this->aktifkanMidtrans();

        $user = $this->anggota();
        $trx = app(EwalletService::class)->buatPermintaanTopup($user->id, 75000, 'va_bca');
        $trx->forceFill(['gateway' => 'midtrans'])->save();

        $this->postJson('/api/payment/midtrans/notify', $this->notifikasi($trx->ref_id, 'pending', '201', '75000'))
            ->assertOk();

        $this->assertSame('pending', $trx->fresh()->status);
        $this->assertSame(0.0, (float) app(EwalletService::class)->saldo($user->id));
    }

    public function test_webhook_status_gagal_menandai_topup_gagal(): void
    {
        $this->aktifkanMidtrans();

        $user = $this->anggota();
        $trx = app(EwalletService::class)->buatPermintaanTopup($user->id, 60000, 'va_bni');
        $trx->forceFill(['gateway' => 'midtrans'])->save();

        $this->postJson('/api/payment/midtrans/notify', $this->notifikasi($trx->ref_id, 'expire', '404', '60000'))
            ->assertOk();

        $this->assertSame('gagal', $trx->fresh()->status);
        $this->assertSame(0.0, (float) app(EwalletService::class)->saldo($user->id));
    }

    public function test_webhook_abaikan_order_yang_bukan_topup_ewallet(): void
    {
        $this->aktifkanMidtrans();

        $this->postJson('/api/payment/midtrans/notify', $this->notifikasi('PPOB-20260101-XXXX', 'capture'))
            ->assertOk();
    }

    /* ─────────── Topup manual: persetujuan admin opsional ─────────── */

    public function test_bukti_transfer_menunggu_admin_secara_default(): void
    {
        $user = $this->anggota();
        Sanctum::actingAs($user, ['*']);

        $trx = $this->topupManual($user, 90000);

        $this->postJson('/api/anggota/ewallet/bukti', [
            'id' => $trx->id,
            'bukti' => UploadedFile::fake()->image('bukti.jpg'),
        ])->assertOk()->assertJsonPath('status', 'pending');

        $this->assertSame('pending', $trx->fresh()->status);
        $this->assertNotNull($trx->fresh()->bukti_transfer);
        $this->assertSame(0.0, (float) app(EwalletService::class)->saldo($user->id));
    }

    public function test_bukti_transfer_langsung_kredit_bila_auto_approve_aktif(): void
    {
        config(['services.topup.auto_approve_manual' => true]);

        $user = $this->anggota();
        Sanctum::actingAs($user, ['*']);

        $trx = $this->topupManual($user, 120000);

        $this->postJson('/api/anggota/ewallet/bukti', [
            'id' => $trx->id,
            'bukti' => UploadedFile::fake()->image('bukti.jpg'),
        ])
            ->assertOk()
            ->assertJsonPath('status', 'sukses')
            ->assertJsonPath('saldo', 120000);

        $this->assertSame(120000.0, (float) app(EwalletService::class)->saldo($user->id));
        $this->assertSame(0, $this->pendingTopupCount($user));
    }

    public function test_respons_topup_meny_diinformasi_auto_approve(): void
    {
        $user = $this->anggota();
        Sanctum::actingAs($user, ['*']);

        // Default .env: middleware approval
        $this->getJson('/api/anggota/ewallet')->assertJsonPath('data.auto_approve', false);

        config(['services.topup.auto_approve_manual' => true]);
        $this->getJson('/api/anggota/ewallet')->assertJsonPath('data.auto_approve', true);
    }

    private function topupManual(User $user, float $nominal): EwalletTransaction
    {
        $trx = app(EwalletService::class)->buatPermintaanTopup($user->id, $nominal, 'transfer_bca');
        $trx->forceFill(['gateway' => 'manual', 'kode_va' => '88991234'])->save();

        return $trx;
    }

    private function pendingTopupCount(User $user): int
    {
        return EwalletTransaction::where('id_anggota', $user->id)
            ->where('tipe', 'topup')
            ->where('status', 'pending')
            ->count();
    }
}
