<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The ports where browsers reach the proxy of a server, when they are not 80 and 443 (a local
 * environment that found port 80 in use): the addresses of its applications carry them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('servers', function (Blueprint $table) {
            $table->unsignedInteger('public_http_port')->nullable();
            $table->unsignedInteger('public_https_port')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('servers', function (Blueprint $table) {
            $table->dropColumn(['public_http_port', 'public_https_port']);
        });
    }
};
