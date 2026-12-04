<?php

use App\Services\CertificateService;
use App\Services\CloudflareDns;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The hostnames viewers reach the CDN by, no longer one per proxy node. Every domain points at
 * every proxy ({@see CloudflareDns::syncAll()}), each proxy serves every domain with the one
 * certificate the API issues for it ({@see CertificateService}), and the proxies share their
 * caches among themselves, so a domain is a name for the whole fleet rather than for a machine.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('cdn_domains')) {
            Schema::create('cdn_domains', function (Blueprint $table) {
                $table->id();
                $table->string('hostname')->unique();
                $table->boolean('is_primary')->default(false);
                // Null follows the installation's setting (CloudflareSettings::$proxied).
                $table->boolean('cloudflare_proxied')->nullable();
                $table->text('certificate')->nullable();
                $table->text('private_key')->nullable();
                $table->timestamp('certificate_expires_at')->nullable();
                $table->text('certificate_error')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasColumn('nodes', 'private_address')) {
            Schema::table('nodes', function (Blueprint $table) {
                // The address the other proxies reach this one by on the private network: a
                // segment is cached on the one proxy the ring names, and the others fetch it
                // from there (EdgeConfigService::peers).
                $table->string('private_address')->nullable()->after('tailscale_ip');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('nodes', 'private_address')) {
            Schema::table('nodes', fn (Blueprint $table) => $table->dropColumn('private_address'));
        }

        Schema::dropIfExists('cdn_domains');
    }
};
