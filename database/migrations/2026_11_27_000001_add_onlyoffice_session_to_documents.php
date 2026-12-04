<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('documents', function (Blueprint $table) {
            $table->string('onlyoffice_edit_key', 64)->nullable();
            $table->string('onlyoffice_edit_source', 64)->nullable();
            $table->boolean('onlyoffice_edit_finalized')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('documents', function (Blueprint $table) {
            $table->dropColumn([
                'onlyoffice_edit_key',
                'onlyoffice_edit_source',
                'onlyoffice_edit_finalized',
            ]);
        });
    }
};
