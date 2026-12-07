<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bulk_enquiries', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name', 120);
            $table->string('phone', 20);
            $table->string('email', 190)->nullable();
            $table->string('event_type', 20);
            $table->date('event_date')->nullable();
            $table->string('state', 80);
            $table->string('city', 80)->nullable();
            $table->unsignedInteger('guests')->nullable();
            $table->text('details');
            $table->string('status', 20)->default('new');
            $table->text('staff_note')->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bulk_enquiries');
    }
};
