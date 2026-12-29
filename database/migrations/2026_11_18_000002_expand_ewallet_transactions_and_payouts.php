<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ewallet_transactions', function (Blueprint $table) {
            $table->string('tipe')->change();
            $table->foreignId('counterparty_id')->nullable()->after('id_anggota')
                ->constrained('users')->nullOnDelete();
            $table->string('transfer_group')->nullable()->index();
            $table->string('request_key')->nullable()->unique();
            $table->decimal('biaya_admin', 15, 2)->default(0);
        });

        Schema::create('ewallet_payouts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ewallet_transaction_id')->unique()
                ->constrained('ewallet_transactions')->cascadeOnDelete();
            $table->foreignId('id_anggota')->constrained('users')->cascadeOnDelete();
            $table->string('reference_id')->unique();
            $table->string('provider_payout_id')->nullable()->unique();
            $table->string('destination_type');
            $table->string('channel_code');
            $table->string('account_number');
            $table->string('account_holder_name');
            $table->decimal('nominal', 15, 2);
            $table->decimal('biaya_admin', 15, 2)->default(0);
            $table->string('status')->default('pending');
            $table->text('failure_reason')->nullable();
            $table->timestamps();

            $table->index(['id_anggota', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ewallet_payouts');

        Schema::table('ewallet_transactions', function (Blueprint $table) {
            $table->dropForeign(['counterparty_id']);
            $table->dropIndex(['transfer_group']);
            $table->dropUnique(['request_key']);
            $table->dropColumn(['counterparty_id', 'transfer_group', 'request_key', 'biaya_admin']);
            $table->enum('tipe', ['topup', 'bayar', 'pindah'])->change();
        });
    }
};
