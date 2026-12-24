<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('volumes_backup_schedules', function (Blueprint $table) {
            $table->string('backend', 16)->default('fkb1')->after('storage_provider_id');
        });

        Schema::table('volumes_backups', function (Blueprint $table) {
            $table->string('backend', 16)->default('fkb1')->after('storage_provider_id');
            $table->ulid('kopia_repository_id')->nullable()->index()->after('backend');
            $table->string('kopia_snapshot_id', 128)->nullable()->index()->after('kopia_repository_id');
            $table->string('kopia_root_id', 128)->nullable()->after('kopia_snapshot_id');
            $table->string('kopia_source_host', 128)->nullable()->after('kopia_root_id');
            $table->string('kopia_source_path', 255)->nullable()->after('kopia_source_host');
        });
    }

    public function down(): void
    {
        Schema::table('volumes_backups', function (Blueprint $table) {
            $table->dropIndex(['kopia_repository_id']);
            $table->dropIndex(['kopia_snapshot_id']);
            $table->dropColumn([
                'backend',
                'kopia_repository_id',
                'kopia_snapshot_id',
                'kopia_root_id',
                'kopia_source_host',
                'kopia_source_path',
            ]);
        });

        Schema::table('volumes_backup_schedules', function (Blueprint $table) {
            $table->dropColumn('backend');
        });
    }
};
