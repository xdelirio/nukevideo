<?php

use App\Settings\NodeSettings;
use Spatie\LaravelSettings\Migrations\SettingsMigration;

/**
 * Moves fleet dispatch concurrency into {@see NodeSettings} so operators can tune it live from
 * `Nodes → Environment` without SSH or a restart. Defaults to two videos per active worker node.
 */
return new class extends SettingsMigration
{
    public function up(): void
    {
        $this->migrator->add('node.videos_per_node', NodeSettings::DEFAULT_VIDEOS_PER_NODE);
    }

    public function down(): void
    {
        $this->migrator->delete('node.videos_per_node');
    }
};
