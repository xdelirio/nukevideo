<?php

use App\Services\CreateVideoStreamsService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `videos.aspect_ratio` was `VARCHAR(10)`, which breaks as soon as ffprobe reports a coprime
 * `display_aspect_ratio` with 5-digit terms (e.g. `44603:19200` on an anamorphic/cropped source,
 * 11 characters). Widening to 32 holds any reduced 32-bit rational (`2147483647:2147483647`, 21
 * chars) with room to spare while staying within MariaDB's 1-byte `utf8mb4` length prefix
 * (`32 * 4 = 128 <= 255` bytes) so the ALTER is instant. See
 * {@see CreateVideoStreamsService::sourceAspectRatio()}.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('videos', 'aspect_ratio')) {
            return;
        }

        Schema::table('videos', function (Blueprint $table) {
            $table->string('aspect_ratio', 32)->change();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('videos', 'aspect_ratio')) {
            return;
        }

        Schema::table('videos', function (Blueprint $table) {
            $table->string('aspect_ratio', 10)->change();
        });
    }
};
