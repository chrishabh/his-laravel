<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('documents', function (Blueprint $table) {
            if (!Schema::hasColumn('documents', 'display_name')) {
                $table->string('display_name', 255)->nullable()->after('documentationOf');
            }
            if (!Schema::hasColumn('documents', 'deleted_at')) {
                $table->timestamp('deleted_at')->nullable()->after('display_name');
            }
            if (!Schema::hasColumn('documents', 'deleted_by')) {
                $table->unsignedBigInteger('deleted_by')->nullable()->after('deleted_at');
            }
            if (!Schema::hasColumn('documents', 's3_url')) {
                $table->string('s3_url', 512)->nullable()->after('deleted_by');
            }
            if (!Schema::hasColumn('documents', 's3_location')) {
                $table->string('s3_location', 512)->nullable()->after('s3_url');
            }
        });
    }

    public function down(): void
    {
        Schema::table('documents', function (Blueprint $table) {
            $cols = ['display_name', 'deleted_at', 'deleted_by', 's3_url', 's3_location'];
            foreach ($cols as $col) {
                if (Schema::hasColumn('documents', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
