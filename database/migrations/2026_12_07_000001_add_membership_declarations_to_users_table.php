<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->boolean('declared_association_member')->nullable();
            $table->string('declared_association_name')->nullable();
            $table->boolean('declared_da_rcef_tractor_recipient')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn([
                'declared_association_member',
                'declared_association_name',
                'declared_da_rcef_tractor_recipient',
            ]);
        });
    }
};
