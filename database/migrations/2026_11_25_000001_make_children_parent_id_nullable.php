<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * D-057: a child may be registered before a parent account exists.
 *
 * The foreign key and its RESTRICT delete behaviour are preserved; only the
 * NOT NULL constraint is removed. Existing rows are untouched.
 *
 * This migration is forward-only in spirit: restoring NOT NULL would reject
 * the approved unlinked-child data, so `down()` refuses while such rows exist.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE children ALTER COLUMN parent_id DROP NOT NULL');
    }

    public function down(): void
    {
        if (DB::table('children')->whereNull('parent_id')->exists()) {
            throw new \RuntimeException(
                'Cannot restore NOT NULL on children.parent_id while unlinked children exist.',
            );
        }

        DB::statement('ALTER TABLE children ALTER COLUMN parent_id SET NOT NULL');
    }
};
