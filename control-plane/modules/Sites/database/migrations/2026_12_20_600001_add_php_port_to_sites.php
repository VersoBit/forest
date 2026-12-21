<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Loopback port of a site's dedicated FrankenPHP process for opt-in PHP releases (PHP 8.6). Such sites are isolated
 * from the shared PHP 8.5 edge; their process listens on 127.0.0.1:<php_port> and the edge reverse-proxies to it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sites_sites', function (Blueprint $table) {
            $table->unsignedInteger('php_port')->nullable()->after('app_port');
        });
    }

    public function down(): void
    {
        Schema::table('sites_sites', function (Blueprint $table) {
            $table->dropColumn('php_port');
        });
    }
};
