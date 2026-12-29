<?php

namespace Tests\Feature;

use App\Models\Pinjaman;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CicilanApiTest extends TestCase
{
    use DatabaseTransactions;

    public function test_active_loan_without_existing_schedule_appears_in_installments(): void
    {
        $member = User::factory()->create([
            'role' => 'anggota',
            'status' => 'aktif',
            'jenis_kelamin' => 'L',
            'tgl_lahir' => '1995-01-01',
            'pekerjaan' => 'Karyawan',
            'alamat' => 'Jl. Contoh No. 1',
        ]);
        $loan = Pinjaman::create([
            'id_anggota' => $member->id,
            'tipe' => 'murabahah',
            'nominal' => 100,
            'sisa_pinjaman' => 100,
            'tenor' => 3,
            'bunga_per_bulan' => 0,
            'angsuran' => 100 / 3,
            'status' => 'aktif',
            'tgl_cair' => Carbon::parse('2026-01-31')->toDateString(),
        ]);

        Sanctum::actingAs($member, ['*']);

        $response = $this->getJson('/api/anggota/cicilan')
            ->assertOk()
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('data.0.tipe_pinjaman', 'murabahah')
            ->assertJsonPath('data.0.total_pinjaman', 100);

        $this->assertSame(
            [33.34, 33.33, 33.33],
            array_map(fn (array $row): float => (float) $row['nominal'], $response->json('data')),
        );
        $this->assertDatabaseCount('cicilans', 3);

        $this->getJson('/api/anggota/cicilan')->assertOk()->assertJsonCount(3, 'data');
        $this->assertDatabaseCount('cicilans', 3);
        $this->assertSame($loan->id, $response->json('data.0.id_pinjaman'));
    }
}
