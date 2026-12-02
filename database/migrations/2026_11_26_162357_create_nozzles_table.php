<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('nozzles', function (Blueprint $table) {
            $table->id();

            $table->foreignId('company_id')
                ->constrained('companies')
                ->restrictOnDelete();

            $table->foreignId('station_id')
                ->constrained('stations')
                ->restrictOnDelete();

            $table->foreignId('pump_id')
                ->constrained('pumps')
                ->restrictOnDelete();

            $table->foreignId('fuel_product_id')
                ->constrained('fuel_products')
                ->restrictOnDelete();

            $table->foreignId('storage_tank_id')
                ->constrained('storage_tanks')
                ->restrictOnDelete();

            $table->string('name', 100);
            $table->string('code', 30);
            $table->string('status', 20)->default('active');

            $table->timestamps();

            $table->unique(
                ['pump_id', 'code'],
                'nozzles_pump_code_unique'
            );

            $table->index(
                ['company_id', 'station_id', 'status'],
                'nozzles_company_station_status_index'
            );

            $table->index(
                ['storage_tank_id', 'status'],
                'nozzles_tank_status_index'
            );

            $table->index(
                ['fuel_product_id', 'status'],
                'nozzles_product_status_index'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('nozzles');
    }
};
