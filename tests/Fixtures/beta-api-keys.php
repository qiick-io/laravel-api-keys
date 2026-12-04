<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;

// The product-owned reference schema published with v0.3.0-beta.4.
return static function (Blueprint $table): void {
    $table->id();
    $table->uuid('uuid')->unique();
    $table->string('name');
    $table->text('description')->nullable();
    $table->string('key_prefix', 32)->unique();
    $table->string('key_hash', 64)->unique();
    $table->unsignedSmallInteger('token_version')->default(1);
    $table->string('hash_algorithm', 16)->default('sha256');
    $table->string('previous_key_prefix', 32)->nullable()->index();
    $table->string('previous_key_hash', 64)->nullable();
    $table->dateTime('previous_key_valid_until')->nullable();
    $table->string('credential_kind', 16)->default('api_key');
    $table->uuid('oauth_client_id')->nullable()->index();
    $table->foreignUuid('owner_principal_id')->index()->constrained('principals')->restrictOnDelete();
    $table->foreignId('created_by')->nullable()->index()->constrained('users')->nullOnDelete();
    $table->json('scopes');
    $table->json('ip_allowlist')->nullable();
    $table->json('restrictions')->nullable();
    $table->unsignedInteger('rate_limit_per_minute')->nullable();
    $table->unsignedInteger('rate_limit_per_day')->nullable();
    $table->unsignedInteger('rate_limit_per_month')->nullable();
    $table->json('metadata')->nullable();
    $table->dateTime('expires_at')->nullable()->index();
    $table->timestamp('expiry_notified_at')->nullable();
    $table->timestamp('expiry_notice_claimed_at')->nullable();
    $table->string('expiry_notice_claim_token', 64)->nullable();
    $table->timestamp('last_used_at')->nullable();
    $table->string('last_used_ip', 45)->nullable();
    $table->string('last_used_user_agent', 512)->nullable();
    $table->timestamp('last_rotated_at')->nullable();
    $table->timestamp('exposed_at')->nullable()->index();
    $table->string('exposure_source', 64)->nullable();
    $table->timestamp('revoked_at')->nullable()->index();
    $table->foreignId('revoked_by')->nullable()->index()->constrained('users')->nullOnDelete();
    $table->string('revoked_reason', 32)->nullable();
    $table->text('revocation_note')->nullable();
    $table->timestamp('created_at');
    $table->timestamp('updated_at');
    $table->index(['credential_kind', 'revoked_at']);
};
