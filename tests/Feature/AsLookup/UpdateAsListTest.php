<?php

namespace Tests\Feature\AsLookup;

use App\Actions\AsLookup\UpdateAsList;
use App\Jobs\AsLookup\UpdateAsListJob;
use App\Support\AsLookupSettings;
use App\Support\OutboundHostGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class UpdateAsListTest extends TestCase
{
    use AsListFixture;
    use RefreshDatabase;

    private AsLookupSettings $settings;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-01-10 12:00:00');
        Storage::fake('local');
        Http::preventStrayRequests();
        OutboundHostGuard::resolveUsing(static fn (): array => ['93.184.215.14']);
        config(['mymate.as_lookup.min_ranges' => 1, 'mymate.as_lookup.source_url' => 'https://list.example.com/as.gz']);
        $this->settings = app(AsLookupSettings::class);
    }

    protected function tearDown(): void
    {
        OutboundHostGuard::resolveUsing(null);
        parent::tearDown();
    }

    private function turnOn(array $with = []): void
    {
        $this->settings->save(['enabled' => true] + $with);
    }

    private function serveList(string $modified = 'Tue, 05 Jan 2027 08:00:00 GMT'): void
    {
        Http::fake(['list.example.com/*' => Http::response(gzencode(self::LIST), 200, ['Last-Modified' => $modified])]);
    }

    public function test_a_download_loads_the_list_and_records_it(): void
    {
        $this->turnOn();
        $this->serveList();

        $this->assertTrue(app(UpdateAsList::class)());

        $s = $this->settings->state();
        $this->assertSame([3, 1, 2], [$s['ranges_v4'], $s['ranges_v6'], $s['names']]);
        $this->assertSame('2027-01-05', $this->settings->date('published_at')->toDateString());
        $this->assertSame('https://list.example.com/as.gz', $s['source']);
        $this->assertSame('2027-02-10', $this->settings->nextUpdate()->toDateString());
        $this->assertSame([], Storage::disk('local')->allFiles());
        Http::assertSent(static fn ($r): bool => ! $r->hasHeader('If-Modified-Since'));
    }

    public function test_an_unchanged_list_isnt_loaded_again(): void
    {
        $this->turnOn(['interval' => 'week']);
        Http::fakeSequence()
            ->push(gzencode(self::LIST), 200, ['Last-Modified' => 'Tue, 05 Jan 2027 08:00:00 GMT'])
            ->push('', 304);
        app(UpdateAsList::class)();
        $this->travelTo('2027-01-18 12:00:00');

        $this->assertTrue(app(UpdateAsList::class)());

        Http::assertSent(static fn ($r): bool => $r->header('If-Modified-Since') === ['Tue, 05 Jan 2027 08:00:00 GMT']);
        $this->assertSame('2027-01-10', $this->settings->date('loaded_at')->toDateString());
        $this->assertSame('2027-01-25', $this->settings->nextUpdate()->toDateString());
        $this->assertSame(4, DB::table('as_ranges')->count());
    }

    public function test_failures_keep_the_list_and_wait_longer_each_time(): void
    {
        $this->turnOn();
        Http::fakeSequence()
            ->push(gzencode(self::LIST))
            ->push('', 503)
            ->push('', 503)
            ->push('<html></html>');
        app(UpdateAsList::class)();

        $this->assertFalse(app(UpdateAsList::class)());
        $this->assertSame('2027-01-10 13:00', $this->settings->nextUpdate()->format('Y-m-d H:i'));
        $this->assertStringContainsString('503', $this->settings->state()['error']);

        app(UpdateAsList::class)();
        $this->assertSame('2027-01-10 14:00', $this->settings->nextUpdate()->format('Y-m-d H:i'));

        app(UpdateAsList::class)();
        $this->assertTrue($this->settings->state()['error_rejected']);
        $this->assertSame('2027-01-11 12:00', $this->settings->nextUpdate()->format('Y-m-d H:i'));
        $this->assertSame(4, DB::table('as_ranges')->count());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_no_answer_and_a_redirect_are_failures(): void
    {
        $this->turnOn();
        Http::fake(['list.example.com/*' => static fn () => throw new ConnectionException('refused')]);
        app(UpdateAsList::class)();
        $this->assertStringContainsString('didn\'t answer', $this->settings->state()['error']);

        $this->settings->save(['source_url' => 'https://moved.example.com/as.gz']);
        Http::fake(['moved.example.com/*' => Http::response('', 302, ['Location' => 'http://127.0.0.1/'])]);
        app(UpdateAsList::class)();
        $this->assertStringContainsString('somewhere else', $this->settings->state()['error']);
    }

    public function test_a_name_that_points_at_this_server_isnt_fetched(): void
    {
        $this->turnOn();
        OutboundHostGuard::resolveUsing(static fn (): array => ['127.0.0.1']);

        $this->assertFalse(app(UpdateAsList::class)());

        Http::assertNothingSent();
        $this->assertStringContainsString('isn\'t allowed', $this->settings->state()['error']);
    }

    public function test_an_uploaded_file_is_dated_by_its_gzip_header_and_removed(): void
    {
        $gz = gzencode(self::LIST);
        Storage::disk('local')->put('as-list/up', substr_replace($gz, pack('V', strtotime('2026-12-20 00:00:00 UTC')), 4, 4));

        $this->assertTrue(app(UpdateAsList::class)('as-list/up'));

        $this->assertSame('upload', $this->settings->state()['source']);
        $this->assertSame('2026-12-20', $this->settings->date('published_at')->toDateString());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_a_bad_upload_doesnt_put_off_the_next_download(): void
    {
        $this->turnOn();
        $this->serveList();
        app(UpdateAsList::class)();
        $due = $this->settings->nextUpdate();
        Storage::disk('local')->put('as-list/up', 'nonsense');

        $this->assertFalse(app(UpdateAsList::class)('as-list/up'));

        $this->assertEquals($due, $this->settings->nextUpdate());
    }

    public function test_the_schedule_only_queues_what_is_due(): void
    {
        Queue::fake();
        $run = fn () => $this->artisan('mymate:as-list:update --scheduled')->assertSuccessful()->run();

        $run(); // off, as installed
        $this->turnOn(['type' => 'remote']);
        $run();
        $this->turnOn(['type' => 'local', 'auto_update' => false]);
        $run();
        Queue::assertNothingPushed();

        $this->turnOn(['auto_update' => true]);
        $this->travel(1)->minutes();
        $run();
        $run(); // already on its way
        Queue::assertPushedOn('import', UpdateAsListJob::class);
        Queue::assertPushed(UpdateAsListJob::class, 1);

        $this->settings->putState(['updating_since' => null, 'loaded_at' => now()->toIso8601String(), 'checked_at' => now()->toIso8601String()]);
        $this->travel(27)->days();
        $run();
        Queue::assertPushed(UpdateAsListJob::class, 1);
        $this->travel(5)->days();
        $run();
        Queue::assertPushed(UpdateAsListJob::class, 2);
    }

    public function test_an_update_that_was_killed_doesnt_block_the_next(): void
    {
        Queue::fake();
        $this->assertTrue(UpdateAsListJob::start());
        $this->assertFalse(UpdateAsListJob::start());

        $this->travel(31)->minutes();
        $this->assertTrue(UpdateAsListJob::start());

        (new UpdateAsListJob)->failed(null);
        $this->assertFalse($this->settings->updating());
        $this->assertStringContainsString('cut off', $this->settings->state()['error']);
    }
}
