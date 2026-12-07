<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('processes', function (Blueprint $table) {
            $table->id();
            $table->string('process_name')->unique(); // Contoh: STAMPING, WELDING, ASSY
            $table->string('process_code', 1)->unique(); // Kode 1 huruf unik untuk Nomor Lot (contoh: S, W, A)
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('processes');
    }
};