<?php

use App\Support\PointsDemo;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        PointsDemo::verifyDatabase();

        Schema::create('dxp_demo_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->restrictOnDelete();
            $table->unsignedInteger('balance')->default(0);
        });

        Schema::create('dxp_demo_operators', function (Blueprint $table) {
            $table->foreignId('admin_id')->primary()->constrained()->restrictOnDelete();
        });

        Schema::create('dxp_demo_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained('dxp_demo_accounts')->restrictOnDelete();
            $table->foreignId('operator_admin_id')->constrained('dxp_demo_operators', 'admin_id')->restrictOnDelete();
            $table->uuid('request_id');
            $table->integer('delta');
            $table->unsignedInteger('balance_after');
            $table->string('reason', 32);
            $table->dateTime('created_at');
            $table->index(['account_id', 'id']);
            $table->unique(['operator_admin_id', 'request_id'], 'dxp_demo_operator_request_unique');
        });

        DB::statement('ALTER TABLE dxp_demo_accounts ADD CONSTRAINT dxp_demo_balance_limit CHECK (balance <= 10000)');
        DB::statement('ALTER TABLE dxp_demo_entries ADD CONSTRAINT dxp_demo_entry_limits CHECK
            (delta BETWEEN -10000 AND 10000 AND delta <> 0 AND balance_after <= 10000)');
    }

    public function down(): void
    {
        PointsDemo::verifyDatabase();

        Schema::dropIfExists('dxp_demo_entries');
        Schema::dropIfExists('dxp_demo_operators');
        Schema::dropIfExists('dxp_demo_accounts');
    }
};
