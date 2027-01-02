<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * AS lookups: who announces a public address.
 *
 *  - `as_ranges` + `as_names`: the local list (Lookup type: Local), about 585,000 ranges and
 *    87,000 names. Ranges, not prefixes, as that's what the list holds. Both are replaced whole by
 *    App\Actions\AsLookup\LoadAsList, so nothing may point a foreign key at them.
 *  - `as_answers`: what the remote service said (Lookup type: Remote), one row per prefix, so an
 *    address isn't asked about twice. A null `asn` means nobody announces it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('as_ranges', function (Blueprint $table): void {
            $table->ipAddress('first_ip')->primary();
            $table->ipAddress('last_ip');
            $table->bigInteger('asn');
        });
        DB::statement('ALTER TABLE as_ranges ADD CONSTRAINT as_ranges_order CHECK (last_ip >= first_ip)');

        Schema::create('as_names', function (Blueprint $table): void {
            $table->bigInteger('asn')->primary();
            $table->text('name');
            $table->string('country', 2)->nullable();
        });

        DB::statement('CREATE TABLE as_answers (
            prefix cidr PRIMARY KEY,
            asn bigint NULL,
            name text NULL,
            country varchar(2) NULL,
            checked_at timestamp(0) NOT NULL
        )');
        DB::statement('CREATE INDEX as_answers_prefix_gist ON as_answers USING gist (prefix inet_ops)');
    }

    public function down(): void
    {
        Schema::dropIfExists('as_answers');
        Schema::dropIfExists('as_names');
        Schema::dropIfExists('as_ranges');
    }
};
