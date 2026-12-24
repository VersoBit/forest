<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('databases_kopia_repositories', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id')->unique();
            $table->ulid('storage_provider_id')->index();
            $table->string('prefix', 120)->default('kopia');
            $table->text('repository_password');
            $table->string('compression', 32)->default('zstd');
            $table->boolean('object_lock_enabled')->default(false);
            $table->unsignedSmallInteger('object_lock_days')->default(30);
            $table->boolean('default_for_new')->default(false);
            $table->unsignedSmallInteger('retention_hourly')->nullable()->default(24);
            $table->unsignedSmallInteger('retention_daily')->nullable()->default(14);
            $table->unsignedSmallInteger('retention_weekly')->nullable()->default(4);
            $table->unsignedSmallInteger('retention_monthly')->nullable()->default(6);
            $table->unsignedSmallInteger('retention_annual')->nullable()->default(0);
            $table->string('status', 24)->default('pending');
            $table->text('status_message')->nullable();
            $table->string('kopia_repo_id', 128)->nullable();
            $table->timestamp('initialized_at')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->timestamp('last_maintenance_at')->nullable();
            $table->string('last_maintenance_status', 24)->nullable();
            $table->text('last_maintenance_error')->nullable();
            $table->ulid('created_by')->nullable();
            $table->timestamps();
        });

        Schema::table('databases_backup_schedules', function (Blueprint $table) {
            $table->string('backend', 16)->default('fkb1')->after('storage_provider_id');
        });

        Schema::table('databases_backups', function (Blueprint $table) {
            $table->string('backend', 16)->default('fkb1')->after('storage_provider_id');
            $table->ulid('kopia_repository_id')->nullable()->index()->after('backend');
            $table->string('kopia_snapshot_id', 128)->nullable()->index()->after('kopia_repository_id');
            $table->string('kopia_root_id', 128)->nullable()->after('kopia_snapshot_id');
            $table->string('kopia_source_host', 128)->nullable()->after('kopia_root_id');
            $table->string('kopia_source_path', 255)->nullable()->after('kopia_source_host');
            $table->string('kopia_format', 32)->nullable()->after('kopia_source_path');
        });
    }

    public function down(): void
    {
        Schema::table('databases_backups', function (Blueprint $table) {
            $table->dropIndex(['kopia_repository_id']);
            $table->dropIndex(['kopia_snapshot_id']);
            $table->dropColumn([
                'backend',
                'kopia_repository_id',
                'kopia_snapshot_id',
                'kopia_root_id',
                'kopia_source_host',
                'kopia_source_path',
                'kopia_format',
            ]);
        });

        Schema::table('databases_backup_schedules', function (Blueprint $table) {
            $table->dropColumn('backend');
        });

        Schema::dropIfExists('databases_kopia_repositories');
    }
};
