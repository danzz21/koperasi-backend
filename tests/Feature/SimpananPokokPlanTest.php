<?php

namespace Tests\Feature;

use App\Models\Simpanan;
use App\Models\SystemConfig;
use App\Models\User;
use App\Services\SimpananPokokPlanService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SimpananPokokPlanTest extends TestCase
{
    use DatabaseTransactions;

    public function test_plan_uses_fixed_target_and_deterministic_monthly_installments(): void
    {
        $member = User::factory()->create(['role' => 'anggota', 'status' => 'aktif']);
        $plans = app(SimpananPokokPlanService::class);

        $summary = $plans->createPlan($member, 3);

        $this->assertSame(500000.0, $summary['target_nominal']);
        $this->assertSame(166667, $plans->nextContribution($member)['nominal']);
        $this->assertSame(3, $plans->nextContribution($member)['tenor']);
    }

    public function test_other_savings_remain_locked_until_pokok_is_fully_paid(): void
    {
        $member = User::factory()->create(['role' => 'anggota', 'status' => 'aktif']);
        $plans = app(SimpananPokokPlanService::class);
        $plans->createPlan($member, 5);

        try {
            $plans->assertOtherSavingsUnlocked($member, 'wajib');
            $this->fail('Simpanan lain harus terkunci sebelum pokok lunas.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('simpanan', $exception->errors());
        }
    }

    public function test_tenor_cannot_change_while_a_first_installment_is_pending(): void
    {
        $member = User::factory()->create(['role' => 'anggota', 'status' => 'aktif']);
        $plans = app(SimpananPokokPlanService::class);
        $plans->createPlan($member, 3);
        $planId = DB::table('simpanan_pokok_plans')->where('id_anggota', $member->id)->value('id');
        Simpanan::query()->create([
            'id_anggota' => $member->id,
            'pokok_plan_id' => $planId,
            'pokok_cicilan_ke' => 1,
            'jenis' => 'pokok',
            'nominal' => 166667,
            'bunga' => 0,
            'status' => 'tidak_aktif',
        ]);

        try {
            $plans->createPlan($member, 5);
            $this->fail('Tenor tidak boleh berubah ketika cicilan pertama menunggu pembayaran.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('tenor', $exception->errors());
        }
    }

    public function test_fixed_pokok_installment_uses_configured_gateway_fee_and_posts_journal(): void
    {
        $member = User::factory()->create([
            'role' => 'anggota',
            'status' => 'aktif',
            'jenis_kelamin' => 'L',
            'tgl_lahir' => '1995-01-01',
            'pekerjaan' => 'Karyawan',
            'alamat' => 'Jl. Contoh No. 1',
        ]);
        Sanctum::actingAs($member, ['*']);
        SystemConfig::setValue('payment_gateway_fees', ['bca_va' => 2300]);

        $this->postJson('/api/anggota/simpanan/pokok/plan', ['tenor' => 3])
            ->assertCreated()
            ->assertJsonPath('data.cicilan_berikutnya', 166667);
        $this->getJson('/api/anggota/payment/fees')->assertOk()->assertJsonPath('data.bca_va', 2300);

        $this->postJson('/api/anggota/payment/proses-simpanan', [
            'jenis' => 'pokok',
            'nominal' => 166666,
            'payment_method' => 'bca_va',
        ])->assertUnprocessable();

        $orderId = $this->postJson('/api/anggota/payment/proses-simpanan', [
            'jenis' => 'pokok',
            'nominal' => 166667,
            'payment_method' => 'bca_va',
        ])->assertCreated()->json('order_id');

        $this->postJson('/api/anggota/payment/simulasi-bayar', ['order_id' => $orderId])->assertOk();
        $payment = DB::table('payment_gateway_transaksi')->where('order_id', $orderId)->first();
        $this->assertSame(2300.0, (float) $payment->biaya_admin);
        $this->assertSame(168967.0, (float) $payment->total_bayar);
        $this->assertSame(3, DB::table('akuntansi')->where('referensi_tipe', 'payment_gateway_transaksi')
            ->where('referensi_id', (string) $payment->id)->count());
        $this->assertSame('aktif', DB::table('simpanans')->where('id_anggota', $member->id)
            ->where('jenis', 'pokok')->value('status'));
    }
}
