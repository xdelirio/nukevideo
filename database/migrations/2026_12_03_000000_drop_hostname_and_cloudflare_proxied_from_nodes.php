<?php

use App\Models\CdnDomain;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A proxy no longer has a hostname of its own: every {@see CdnDomain} names the whole fleet, and
 * whether Cloudflare proxies a name is set on the domain. Nothing has read these two columns since
 * CDN domains replaced them; they were kept one release so a worker still on the image before
 * could keep minting links until it was redeployed.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['cloudflare_proxied', 'hostname'] as $column) {
            if (Schema::hasColumn('nodes', $column)) {
                Schema::table('nodes', fn (Blueprint $table) => $table->dropColumn($column));
            }
        }
    }

    /**
     * The columns come back empty: which proxy had which name is not recorded anywhere any more.
     * The names themselves are still in `cdn_domains`, to set on the proxies by hand.
     */
    public function down(): void
    {
        if (Schema::hasColumn('nodes', 'hostname')) {
            return;
        }

        Schema::table('nodes', function (Blueprint $table) {
            $table->string('hostname')->nullable()->after('ip_address');
            $table->boolean('cloudflare_proxied')->nullable()->after('hostname');
        });
    }
};
