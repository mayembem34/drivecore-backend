<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table): void {
            $table->json('discount_approval_bands')->nullable();
            $table->json('operational_targets')->nullable();
        });
        Schema::table('approval_requests', function (Blueprint $table): void {
            $table->json('discount_policy')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('approval_requests', function (Blueprint $table): void {
            $table->dropColumn('discount_policy');
        });
        Schema::table('companies', function (Blueprint $table): void {
            $table->dropColumn(['discount_approval_bands', 'operational_targets']);
        });
    }
};
