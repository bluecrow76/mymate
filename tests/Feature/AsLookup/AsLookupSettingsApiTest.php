<?php

namespace Tests\Feature\AsLookup;

use App\Actions\AsLookup\LoadAsList;
use App\Jobs\AsLookup\UpdateAsListJob;
use App\Models\User;
use App\Services\Tools\BgpToolsClient;
use App\Support\AsLookupSettings;
use App\Support\OutboundHostGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AsLookupSettingsApiTest extends TestCase
{
    use AsListFixture;
    use RefreshDatabase;

    private const URL = '/api/settings/as-lookup';

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Storage::fake('local');
        OutboundHostGuard::resolveUsing(static fn (): array => ['93.184.215.14']);
    }

    protected function tearDown(): void
    {
        OutboundHostGuard::resolveUsing(null);
        BgpToolsClient::fakeTransport(null);
        parent::tearDown();
    }

    /** @return array<string, mixed> */
    private function payload(array $with = []): array
    {
        return $with + [
            'enabled' => true, 'type' => 'local', 'auto_update' => true, 'interval' => 'month', 'warn_months' => 3,
            'source_url' => 'https://list.example.com/as.gz',
        ];
    }

    private function loadList(string $published = '2026-12-23T00:00:00Z'): void
    {
        config(['mymate.as_lookup.min_ranges' => 1]);
        $counts = app(LoadAsList::class)($this->listFile());
        app(AsLookupSettings::class)->putState($counts + [
            'published_at' => $published, 'loaded_at' => now()->toIso8601String(), 'checked_at' => now()->toIso8601String(), 'source' => 'upload',
        ]);
    }

    public function test_it_is_off_as_installed(): void
    {
        $this->actingAsUser();

        $this->getJson(self::URL)->assertOk()
            ->assertJsonPath('data.enabled', false)
            ->assertJsonPath('data.type', 'local')
            ->assertJsonPath('data.auto_update', true)
            ->assertJsonPath('data.interval', 'month')
            ->assertJsonPath('data.warn_months', 3)
            ->assertJsonPath('data.source_url', 'https://iptoasn.com/data/ip2asn-combined.tsv.gz')
            ->assertJsonPath('data.next_update_at', null)
            ->assertJsonPath('data.list', null);
    }

    public function test_only_admins_get_in(): void
    {
        $this->actingAs(User::factory()->create());

        $this->getJson(self::URL)->assertForbidden();
        $this->putJson(self::URL, $this->payload())->assertForbidden();
        $this->postJson(self::URL.'/list')->assertForbidden();
        $this->deleteJson(self::URL.'/list')->assertForbidden();
        $this->postJson(self::URL.'/test')->assertForbidden();
    }

    public function test_turning_local_on_starts_the_first_download_once(): void
    {
        $this->actingAsUser();

        $this->putJson(self::URL, $this->payload())->assertOk()->assertJsonPath('data.updating', true);
        $this->putJson(self::URL, $this->payload(['warn_months' => 0]))->assertOk()->assertJsonPath('data.warn_months', 0);

        Queue::assertPushed(UpdateAsListJob::class, 1);
    }

    public function test_remote_off_and_by_hand_download_nothing(): void
    {
        $this->actingAsUser();

        $this->putJson(self::URL, $this->payload(['type' => 'remote']))->assertOk();
        $this->putJson(self::URL, $this->payload(['enabled' => false]))->assertOk();
        $this->putJson(self::URL, $this->payload(['auto_update' => false]))->assertOk();

        Queue::assertNothingPushed();
    }

    public function test_it_refuses_bad_input(): void
    {
        $this->actingAsUser();

        $this->putJson(self::URL, $this->payload(['type' => 'both', 'interval' => 'day', 'warn_months' => 2, 'source_url' => 'ftp://x.example.com/a']))
            ->assertJsonValidationErrors(['type', 'interval', 'warn_months', 'source_url']);
        $this->putJson(self::URL, $this->payload(['source_url' => 'http://127.0.0.1/as.gz']))->assertJsonValidationErrors('source_url');
    }

    public function test_update_now_and_upload_queue_one_update(): void
    {
        $this->actingAsUser();
        $file = UploadedFile::fake()->createWithContent('as.tsv.gz', gzencode(self::LIST));

        $this->post(self::URL.'/list', ['file' => $file], ['Accept' => 'application/json'])->assertStatus(202)->assertJsonPath('data.updating', true);
        $this->postJson(self::URL.'/list')->assertStatus(409);

        Queue::assertPushed(UpdateAsListJob::class, 1);
        Queue::assertPushed(static fn (UpdateAsListJob $job): bool => Storage::disk('local')->exists($job->upload));
    }

    public function test_it_reports_the_list_and_its_age(): void
    {
        $this->actingAsUser();
        $this->travelTo('2027-03-22 12:00:00');
        $this->loadList();

        $this->getJson(self::URL)
            ->assertJsonPath('data.list.ranges_v4', 3)
            ->assertJsonPath('data.list.ranges_v6', 1)
            ->assertJsonPath('data.list.old', false);

        $this->travelTo('2027-03-24 12:00:00');
        $this->getJson(self::URL)->assertJsonPath('data.list.old', true);
        app(AsLookupSettings::class)->save(['warn_months' => 0]);
        $this->getJson(self::URL)->assertJsonPath('data.list.old', false);
    }

    public function test_the_list_can_be_removed_unless_it_would_come_straight_back(): void
    {
        $this->actingAsUser();
        $this->loadList();
        app(AsLookupSettings::class)->save(['enabled' => true]);

        $this->deleteJson(self::URL.'/list')->assertStatus(422);
        $this->assertSame(4, DB::table('as_ranges')->count());

        app(AsLookupSettings::class)->save(['enabled' => false]);
        $this->deleteJson(self::URL.'/list')->assertOk()->assertJsonPath('data.list', null);
        $this->assertSame(0, DB::table('as_ranges')->count() + DB::table('as_names')->count());
    }

    public function test_checking_the_remote_service(): void
    {
        $this->actingAsUser();
        BgpToolsClient::fakeTransport(static fn (): ?string => null);

        $this->postJson(self::URL.'/test')->assertStatus(422);

        app(AsLookupSettings::class)->save(['enabled' => true, 'type' => 'remote']);
        $this->postJson(self::URL.'/test')->assertOk()->assertJsonPath('ok', false);
        $this->assertNotNull($this->getJson(self::URL)->json('data.remote.failed_at'));

        BgpToolsClient::fakeTransport(static fn (): string => "64500 | 1.1.1.1 | 1.1.1.0/24 | US | ARIN | 2010-07-14 | Example\n");
        $this->postJson(self::URL.'/test')->assertOk()->assertJsonPath('ok', true)
            ->assertJsonPath('data.remote.failed_at', null)->assertJsonPath('data.remote.answers', 1);
    }
}
