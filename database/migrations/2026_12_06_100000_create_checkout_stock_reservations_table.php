<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('checkout_stock_reservations', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('order_id')->unique();
            $table->string('source', 32)->default('new_order');
            $table->string('status', 32)->default('reserved');
            $table->dateTime('expires_at');
            $table->dateTime('next_check_at')->nullable();
            $table->dateTime('cancel_requested_at')->nullable();
            $table->uuid('lease_token')->nullable();
            $table->dateTime('lease_expires_at')->nullable();
            $table->unsignedInteger('attempts')->default(0);
            $table->dateTime('restored_at')->nullable();
            $table->string('last_reason', 64)->nullable();
            $table->json('cart_snapshot')->nullable();
            $table->timestamps();
            $table->index(['status', 'next_check_at'], 'checkout_reservation_sweep');
            $table->index('expires_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('checkout_stock_reservations');
    }
};
