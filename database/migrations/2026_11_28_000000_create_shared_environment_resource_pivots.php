<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('environment_runner_template', function (Blueprint $table): void {
            $table->foreignId('environment_id')->constrained()->cascadeOnDelete();
            $table->foreignId('runner_template_id')->constrained('runner_templates')->cascadeOnDelete();
            $table->primary(['environment_id', 'runner_template_id']);
            $table->timestamps();
        });

        Schema::create('environment_pool', function (Blueprint $table): void {
            $table->foreignId('environment_id')->constrained()->cascadeOnDelete();
            $table->foreignId('pool_id')->constrained('pools')->cascadeOnDelete();
            $table->primary(['environment_id', 'pool_id']);
            $table->timestamps();
        });

        DB::table('runner_templates')
            ->select(['id', 'environment_id'])
            ->orderBy('id')
            ->get()
            ->each(function (object $template): void {
                DB::table('environment_runner_template')->insertOrIgnore([
                    'environment_id' => $template->environment_id,
                    'runner_template_id' => $template->id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            });

        DB::table('pools')
            ->select(['id', 'environment_id'])
            ->orderBy('id')
            ->get()
            ->each(function (object $pool): void {
                DB::table('environment_pool')->insertOrIgnore([
                    'environment_id' => $pool->environment_id,
                    'pool_id' => $pool->id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            });
    }

    public function down(): void
    {
        Schema::dropIfExists('environment_pool');
        Schema::dropIfExists('environment_runner_template');
    }
};
