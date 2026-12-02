<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pumps', function (Blueprint $table) {
            $table->id();

            $table->foreignId('company_id')
                ->constrained('companies')
                ->restrictOnDelete();

            $table->foreignId('station_id')
                ->constrained('stations')
                ->restrictOnDelete();

            $table->string('name', 100);
            $table->string('code', 30);
            $table->string('status', 20)->default('active');

            $table->timestamps();

            $table->unique(
                ['station_id', 'code'],
                'pumps_station_code_unique'
            );

            $table->index(
                ['company_id', 'station_id', 'status'],
                'pumps_company_station_status_index'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pumps');
    }
};
