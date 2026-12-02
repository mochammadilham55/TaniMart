<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->enum('method', ['transfer', 'cod', 'qris'])->change();
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->string('gateway_order_id', 64)->nullable()->unique()->after('proof_image');
            $table->text('qr_url')->nullable()->after('gateway_order_id');
            $table->text('qr_string')->nullable()->after('qr_url');
            $table->timestamp('expires_at')->nullable()->after('qr_string');
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropUnique(['gateway_order_id']);
            $table->dropColumn(['gateway_order_id', 'qr_url', 'qr_string', 'expires_at']);
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->enum('method', ['transfer', 'cod'])->change();
        });
    }
};
