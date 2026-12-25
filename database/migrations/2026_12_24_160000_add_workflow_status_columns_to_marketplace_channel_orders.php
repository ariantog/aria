<?php

use App\Models\MarketplaceChannelOrder;
use App\Services\Marketplace\MarketplaceChannelOrderWorkflowResolver;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('marketplace_channel_orders')) {
            return;
        }

        Schema::table('marketplace_channel_orders', function (Blueprint $table): void {
            if (! Schema::hasColumn('marketplace_channel_orders', 'workflow_status')) {
                $table->string('workflow_status', 32)->default('ready_to_process');
            }
            if (! Schema::hasColumn('marketplace_channel_orders', 'error_status')) {
                $table->string('error_status', 32)->nullable();
            }
            if (! Schema::hasColumn('marketplace_channel_orders', 'error_message')) {
                $table->string('error_message', 255)->nullable();
            }
        });

        if (
            Schema::hasColumn('marketplace_channel_orders', 'workflow_status')
            && Schema::hasColumn('marketplace_channel_orders', 'updated_at')
        ) {
            Schema::table('marketplace_channel_orders', function (Blueprint $table): void {
                $table->index(['workflow_status', 'updated_at'], 'mco_workflow_status_updated_idx');
            });
        }

        if (
            Schema::hasColumn('marketplace_channel_orders', 'error_status')
            && Schema::hasColumn('marketplace_channel_orders', 'updated_at')
        ) {
            Schema::table('marketplace_channel_orders', function (Blueprint $table): void {
                $table->index(['error_status', 'updated_at'], 'mco_error_status_updated_idx');
            });
        }

        if (! Schema::hasColumn('marketplace_channel_orders', 'workflow_status')) {
            return;
        }

        $resolver = app(MarketplaceChannelOrderWorkflowResolver::class);

        MarketplaceChannelOrder::query()
            ->orderBy('id')
            ->chunkById(500, function ($orders) use ($resolver): void {
                foreach ($orders as $order) {
                    $patch = $resolver->computePatch($order);
                    DB::table('marketplace_channel_orders')
                        ->where('id', $order->id)
                        ->update(array_merge($patch, [
                            'workflow_status' => $patch['workflow_status'],
                            'error_status' => $patch['error_status'],
                            'error_message' => $patch['error_message'],
                        ]));
                }
            });
    }

    public function down(): void
    {
        if (! Schema::hasTable('marketplace_channel_orders')) {
            return;
        }

        if (Schema::hasColumn('marketplace_channel_orders', 'workflow_status')) {
            Schema::table('marketplace_channel_orders', function (Blueprint $table): void {
                $table->dropIndex('mco_workflow_status_updated_idx');
            });
        }

        if (Schema::hasColumn('marketplace_channel_orders', 'error_status')) {
            Schema::table('marketplace_channel_orders', function (Blueprint $table): void {
                $table->dropIndex('mco_error_status_updated_idx');
            });
        }

        // Production-safe: do not drop columns on partitioned/legacy tables.
    }
};
