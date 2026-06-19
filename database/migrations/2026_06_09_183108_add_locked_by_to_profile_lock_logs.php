<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Table already exists with columns: id, pid, username, timestamp, type
        // No schema changes needed; controller updated to use existing columns.
    }

    public function down(): void
    {
        //
    }
};
