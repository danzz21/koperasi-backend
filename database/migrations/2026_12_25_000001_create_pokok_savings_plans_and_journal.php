<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('simpanan_pokok_plans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('id_anggota')->unique()->constrained('users')->cascadeOnDelete();
            $table->unsignedTinyInteger('tenor');
            $table->decimal('target_nominal', 15, 2)->default(500000);
            $table->unsignedTinyInteger('cicilan_lunas')->default(0);
            $table->string('status')->default('aktif');
            $table->timestamps();
        });

        Schema::table('simpanans', function (Blueprint $table) {
            $table->foreignId('pokok_plan_id')->nullable()->after('id_anggota')
                ->constrained('simpanan_pokok_plans')->nullOnDelete();
            $table->unsignedTinyInteger('pokok_cicilan_ke')->nullable()->after('pokok_plan_id');
            $table->unique(['pokok_plan_id', 'pokok_cicilan_ke'], 'simpanan_pokok_installment_unique');
        });

        Schema::create('akuntansi', function (Blueprint $table) {
            $table->id();
            $table->uuid('journal_id');
            $table->unsignedSmallInteger('line_number');
            $table->date('tanggal');
            $table->string('kode_akun', 30);
            $table->string('nama_akun', 150);
            $table->string('kelompok_akun', 20);
            $table->text('keterangan');
            $table->string('referensi_tipe', 80);
            $table->string('referensi_id', 100);
            $table->decimal('debit', 15, 2)->default(0);
            $table->decimal('kredit', 15, 2)->default(0);
            $table->boolean('saldo_awal')->default(false);
            $table->foreignId('dibuat_oleh')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['referensi_tipe', 'referensi_id', 'line_number'], 'akuntansi_reference_line_unique');
            $table->index(['tanggal', 'kelompok_akun'], 'akuntansi_date_group_index');
            $table->index(['journal_id', 'line_number'], 'akuntansi_journal_line_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('akuntansi');

        Schema::table('simpanans', function (Blueprint $table) {
            $table->dropUnique('simpanan_pokok_installment_unique');
            $table->dropConstrainedForeignId('pokok_plan_id');
            $table->dropColumn('pokok_cicilan_ke');
        });

        Schema::dropIfExists('simpanan_pokok_plans');
    }
};
