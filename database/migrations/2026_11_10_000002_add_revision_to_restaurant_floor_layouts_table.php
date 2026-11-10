<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Optimistic-concurrency token of the 3D floor layout: a counter that grows by one on every
     * successful change (distinct from `schema_version`, the document format). Layouts that were
     * saved before this column existed start at revision 1; "no row yet" is revision 0 by contract.
     */
    public function up(): void
    {
        Schema::table('restaurant_floor_layouts', function (Blueprint $table) {
            $table->unsignedBigInteger('revision')->default(1)->after('schema_version');
        });
    }

    public function down(): void
    {
        Schema::table('restaurant_floor_layouts', function (Blueprint $table) {
            $table->dropColumn('revision');
        });
    }
};
