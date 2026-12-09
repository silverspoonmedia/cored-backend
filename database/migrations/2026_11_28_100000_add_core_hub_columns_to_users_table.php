<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The consumer's half of the identity mirror.
 *
 * `external_id` is the hub's UUID for this person — the only value shared across
 * the two databases, never a foreign key. `identity_version` is what makes a
 * retried push safe: a snapshot whose version is not newer than this column is
 * dropped instead of replayed. `identity_snapshot` keeps the last applied shape
 * verbatim, so a stale read answers exactly what the hub last said.
 *
 * `users` is host-owned (published from the kernel), so the link lives in its own
 * migration: a `vendor:publish --force` replaces the published file and would
 * silently drop these columns.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            if (! Schema::hasColumn('users', 'external_id')) {
                $table->uuid('external_id')->nullable()->unique()->after('id');
            }

            if (! Schema::hasColumn('users', 'identity_version')) {
                $table->unsignedBigInteger('identity_version')->default(0)->after('external_id');
            }

            if (! Schema::hasColumn('users', 'identity_snapshot')) {
                $table->json('identity_snapshot')->nullable()->after('identity_version');
            }

            if (! Schema::hasColumn('users', 'identity_synced_at')) {
                $table->timestamp('identity_synced_at')->nullable()->after('identity_snapshot');
            }

            // A hub that disables a person says so in the snapshot; the mirror
            // keeps the flag next to the version so a stale read can honour it.
            if (! Schema::hasColumn('users', 'disabled_at')) {
                $table->timestamp('disabled_at')->nullable()->after('identity_synced_at');
            }
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            foreach (['disabled_at', 'identity_synced_at', 'identity_snapshot', 'identity_version', 'external_id'] as $column) {
                if (Schema::hasColumn('users', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
