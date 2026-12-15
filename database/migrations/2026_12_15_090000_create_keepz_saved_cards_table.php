<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('keepz_saved_cards', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('customer_id')->constrained('users')->cascadeOnDelete();
            $table->string('gateway_scope', 64);
            $table->string('token_hash', 64);
            $table->text('token')->nullable();
            $table->char('last_four', 4);
            $table->string('brand', 24)->nullable();
            $table->date('expires_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
            $table->unique(['customer_id', 'gateway_scope', 'token_hash'], 'keepz_saved_card_owner_token_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('keepz_saved_cards');
    }
};
