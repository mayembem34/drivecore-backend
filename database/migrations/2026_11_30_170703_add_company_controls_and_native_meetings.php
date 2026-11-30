<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', fn (Blueprint $t) => $t->softDeletesTz());
        Schema::create('company_role_permissions', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->string('role_name');
            $t->json('permissions_json');
            $t->timestampsTz();
            $t->unique(['company_id', 'role_name']);
        });
        Schema::create('company_mail_settings', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('company_id')->unique()->constrained()->cascadeOnDelete();
            $t->string('provider');
            $t->string('host');
            $t->unsignedInteger('port');
            $t->string('encryption');
            $t->string('username')->nullable();
            $t->text('password_encrypted')->nullable();
            $t->string('from_name', 120);
            $t->string('from_address');
            $t->boolean('is_enabled')->default(false);
            $t->timestampTz('last_tested_at')->nullable();
            $t->string('last_test_status')->nullable();
            $t->timestampsTz();
        });
        Schema::create('meetings', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->foreignId('branch_id')->nullable()->constrained()->restrictOnDelete();
            $t->foreignId('organizer_user_id')->constrained('users')->restrictOnDelete();
            $t->string('title');
            $t->text('description')->nullable();
            $t->string('provider')->default('webrtc_native');
            $t->string('status')->default('scheduled');
            $t->string('room_slug')->nullable()->unique();
            $t->text('join_url')->nullable();
            $t->timestampTz('starts_at');
            $t->timestampTz('ends_at');
            $t->timestampsTz();
            $t->index(['company_id', 'starts_at']);
        });
        Schema::create('meeting_user', function (Blueprint $t): void {
            $t->foreignId('meeting_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->constrained()->restrictOnDelete();
            $t->primary(['meeting_id', 'user_id']);
        });
        Schema::create('meeting_peers', function (Blueprint $t): void {
            $t->string('peer_id', 64)->primary();
            $t->foreignId('meeting_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->constrained()->restrictOnDelete();
            $t->boolean('audio_enabled')->default(true);
            $t->boolean('video_enabled')->default(true);
            $t->boolean('screen_sharing')->default(false);
            $t->timestampTz('last_seen_at');
            $t->index(['meeting_id', 'last_seen_at']);
        });
        Schema::create('meeting_signals', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('meeting_id')->constrained()->cascadeOnDelete();
            $t->string('from_peer_id', 64);
            $t->string('to_peer_id', 64);
            $t->foreign('from_peer_id')->references('peer_id')->on('meeting_peers')->cascadeOnDelete();
            $t->foreign('to_peer_id')->references('peer_id')->on('meeting_peers')->cascadeOnDelete();
            $t->string('type');
            $t->json('payload');
            $t->timestampTz('created_at');
            $t->index(['meeting_id', 'to_peer_id', 'id']);
        });
    }

    public function down(): void
    {
        foreach (['meeting_signals', 'meeting_peers', 'meeting_user', 'meetings', 'company_mail_settings', 'company_role_permissions'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('users', fn (Blueprint $t) => $t->dropSoftDeletes());
    }
};
