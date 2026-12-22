<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('omnichannel_courier_mappings')) {
            return;
        }

        Schema::create('omnichannel_courier_mappings', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 64);
            $table->string('label', 255);
            $table->json('aliases')->nullable();
            $table->boolean('in_filter')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();

            $table->unique('slug', 'omni_cour_map_slug_uq');
            $table->index(['in_filter', 'sort_order'], 'omni_cour_map_filter_idx');
        });

        (new \Database\Seeders\OmnichannelCourierMappingSeeder)->run();
    }

    public function down(): void
    {
        if (Schema::hasTable('omnichannel_courier_mappings')) {
            Schema::dropIfExists('omnichannel_courier_mappings');
        }
    }
};