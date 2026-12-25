<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('takeoff_workspaces', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('created_by')->constrained('users')->cascadeOnDelete();
            $table->foreignId('project_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('client_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('estimate_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name');
            $table->timestamps();

            $table->index(['company_id', 'created_at']);
            $table->unique(['id', 'company_id']);
        });

        Schema::create('takeoff_drawings', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('workspace_id');
            $table->foreignId('uploaded_by')->constrained('users')->cascadeOnDelete();
            $table->uuid('drawing_group_uuid');
            $table->unsignedInteger('revision_number');
            $table->foreignId('previous_revision_id')->nullable()->constrained('takeoff_drawings')->nullOnDelete();
            $table->string('title');
            $table->string('original_filename');
            $table->string('format', 10);
            $table->string('format_version')->nullable();
            $table->string('mime_type', 100);
            $table->char('checksum', 64);
            $table->unsignedBigInteger('file_size');
            $table->string('storage_disk', 32)->default('local');
            $table->string('storage_path');
            $table->json('metadata')->nullable();
            $table->json('dependencies')->nullable();
            $table->string('parse_status', 32)->default('queued');
            $table->unsignedTinyInteger('parse_progress')->default(0);
            $table->unsignedInteger('parse_attempts')->default(0);
            $table->text('parse_error')->nullable();
            $table->char('idempotency_key', 64)->nullable();
            $table->timestamps();

            $table->unique(['workspace_id', 'drawing_group_uuid', 'revision_number']);
            $table->unique(['workspace_id', 'idempotency_key']);
            $table->index(['company_id', 'parse_status']);
            $table->foreign(['workspace_id', 'company_id'])
                ->references(['id', 'company_id'])
                ->on('takeoff_workspaces')
                ->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('takeoff_drawings');
        Schema::dropIfExists('takeoff_workspaces');
    }
};
