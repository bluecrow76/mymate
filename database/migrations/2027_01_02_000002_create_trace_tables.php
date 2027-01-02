<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Stored traceroutes: the route to a device over time, to see what changed when it slows down.
 *
 *  - trace_sources: where traces start. Only the My Mate server for now; an agent or a router later.
 *  - trace_targets: what a source traces, its last healthy trace, and the last change of route.
 *  - trace_routes + trace_route_hops: each different route once.
 *  - trace_route_stats: running figures per target, route and day, with healthy traces and the ones
 *    taken during a problem counted apart, so a problem can't shift what's normal.
 *  - trace_runs + trace_run_alerts: the traces kept in full, and the alerts they belong to. Each
 *    carries the healthy trace it's compared with, as that one isn't kept anywhere else.
 *
 * The AS values on a hop are copies of what the AS lookup said, without a foreign key: the AS list
 * is replaced whole at every update.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('trace_sources', function (Blueprint $table): void {
            $table->id();
            $table->string('kind', 10); // server | agent | router
            $table->foreignId('agent_id')->nullable()->constrained('agents')->cascadeOnDelete();
            $table->foreignId('device_id')->nullable()->constrained('devices')->cascadeOnDelete();
            $table->string('name');
            $table->timestamps();
        });
        // One server, and each agent or router once.
        DB::statement('CREATE UNIQUE INDEX trace_sources_unique ON trace_sources (kind, COALESCE(agent_id, 0), COALESCE(device_id, 0))');

        Schema::create('trace_routes', function (Blueprint $table): void {
            $table->id();
            $table->char('hash', 40)->unique(); // of the hop addresses, silent hops included
            $table->smallInteger('hop_count');
            $table->timestamp('first_seen_at');
        });

        Schema::create('trace_route_hops', function (Blueprint $table): void {
            $table->foreignId('route_id')->constrained('trace_routes')->cascadeOnDelete();
            $table->smallInteger('position');
            $table->ipAddress('address')->nullable()->index(); // null: didn't answer
            $table->string('name')->nullable();
            $table->bigInteger('asn')->nullable();
            $table->string('as_name')->nullable();
            $table->primary(['route_id', 'position']);
        });

        Schema::create('trace_targets', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('source_id')->constrained('trace_sources')->cascadeOnDelete();
            $table->foreignId('device_id')->constrained('devices')->cascadeOnDelete();
            $table->ipAddress('address');
            $table->boolean('active')->default(true); // traced automatically
            $table->timestamp('next_run_at')->nullable()->index();
            $table->timestamp('last_run_at')->nullable();
            $table->foreignId('last_route_id')->nullable()->constrained('trace_routes')->nullOnDelete();
            $table->timestamp('last_healthy_at')->nullable();
            $table->foreignId('last_healthy_route_id')->nullable()->constrained('trace_routes')->nullOnDelete();
            $table->jsonb('last_healthy_hops')->nullable();
            // The last change of route: seen at, and the healthy trace on the route before it.
            $table->timestamp('changed_at')->nullable();
            $table->timestamp('changed_from_at')->nullable();
            $table->foreignId('changed_from_route_id')->nullable()->constrained('trace_routes')->nullOnDelete();
            $table->jsonb('changed_from_hops')->nullable();
            $table->timestamps();
            $table->unique(['source_id', 'device_id', 'address']);
            $table->index('device_id');
        });

        Schema::create('trace_route_stats', function (Blueprint $table): void {
            $table->foreignId('target_id')->constrained('trace_targets')->cascadeOnDelete();
            $table->foreignId('route_id')->constrained('trace_routes')->cascadeOnDelete();
            $table->date('day');
            $table->boolean('healthy');
            $table->integer('traces');
            $table->timestamp('first_seen_at');
            $table->timestamp('last_seen_at');
            // To the device. Of each trace's average, so one slow reply doesn't set the max.
            $table->float('min_ms');
            $table->float('avg_ms');
            $table->float('max_ms');
            $table->float('loss_pct');
            $table->jsonb('hops'); // per hop: n, min, avg, max, loss
            $table->primary(['target_id', 'route_id', 'day', 'healthy']);
            $table->index('day');
            $table->index('route_id');
        });

        Schema::create('trace_runs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('target_id')->constrained('trace_targets')->cascadeOnDelete();
            $table->foreignId('route_id')->nullable()->constrained('trace_routes')->nullOnDelete();
            $table->string('reason', 20); // App\Enums\TraceReason
            $table->timestamp('started_at');
            $table->boolean('healthy');
            $table->boolean('reached');
            $table->float('avg_ms')->nullable();
            $table->float('loss_pct')->nullable();
            $table->jsonb('hops'); // per hop: avg, loss
            $table->foreignId('baseline_route_id')->nullable()->constrained('trace_routes')->nullOnDelete();
            $table->timestamp('baseline_at')->nullable();
            $table->jsonb('baseline_hops')->nullable();
            $table->index(['target_id', 'started_at']);
            $table->index('route_id');
            $table->index('baseline_route_id');
            $table->index('started_at');
        });

        Schema::create('trace_run_alerts', function (Blueprint $table): void {
            $table->foreignId('run_id')->constrained('trace_runs')->cascadeOnDelete();
            $table->foreignId('alert_event_id')->constrained('alert_events')->cascadeOnDelete();
            $table->primary(['run_id', 'alert_event_id']);
            $table->index('alert_event_id');
        });
    }

    public function down(): void
    {
        foreach (['trace_run_alerts', 'trace_runs', 'trace_route_stats', 'trace_targets', 'trace_route_hops', 'trace_routes', 'trace_sources'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
