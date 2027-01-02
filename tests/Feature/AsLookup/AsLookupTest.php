<?php

namespace Tests\Feature\AsLookup;

use App\Actions\AsLookup\LoadAsList;
use App\Services\AsLookup\AsLookup;
use App\Services\Tools\BgpToolsClient;
use App\Support\AsLookupSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AsLookupTest extends TestCase
{
    use AsListFixture;
    use RefreshDatabase;

    /** @var list<string> what was sent to the remote service */
    private array $sent = [];

    private ?string $reply = null;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config(['mymate.as_lookup.min_ranges' => 1]);
        BgpToolsClient::fakeTransport(function (string $request): ?string {
            $this->sent[] = $request;

            return $this->reply;
        });
    }

    protected function tearDown(): void
    {
        BgpToolsClient::fakeTransport(null);
        parent::tearDown();
    }

    private function use(string $type): void
    {
        app(AsLookupSettings::class)->save(['enabled' => true, 'type' => $type]);
    }

    public function test_off_looks_nothing_up(): void
    {
        app(LoadAsList::class)($this->listFile());

        $this->assertSame([], app(AsLookup::class)->find(['1.1.1.1']));
        $this->assertSame([], $this->sent);
    }

    public function test_local_answers_from_the_list_and_never_asks_outside(): void
    {
        app(LoadAsList::class)($this->listFile());
        $this->use('local');

        $found = app(AsLookup::class)->find([
            '1.1.1.0', '1.1.1.255', '1.1.2.0', '8.8.8.8', '2606:4700::1111', '2001:4860::1', '1.0.0.1', '10.0.0.1',
        ]);

        $this->assertEqualsCanonicalizing(['1.1.1.0', '1.1.1.255', '8.8.8.8', '2606:4700::1111'], array_keys($found));
        $this->assertSame([64501, 'EXAMPLE-TWO', 'NL'], [$found['8.8.8.8']->asn, $found['8.8.8.8']->name, $found['8.8.8.8']->country]);
        $this->assertSame([], $this->sent);
    }

    public function test_remote_asks_once_for_public_addresses_and_keeps_the_answers(): void
    {
        $this->use('remote');
        $this->reply = "64500   | 1.1.1.1          | 1.1.1.0/24          | US | ARIN     | 2010-07-14 | Example One, Inc.\r\n"
            ."64501   | 2606:4700::1111  | 2606:4700::/32      | NL | RIPE     | 2010-07-14 | Example Two\n"
            ."0       | 5.5.5.5          | <nil>               |    | Unknown  | 0001-01-01 | ERR_AS_NAME_NOT_FOUND\n";
        $ask = ['1.1.1.1', '2606:4700::1111', '5.5.5.5', '192.168.1.1', '100.64.0.1', '::ffff:10.0.0.1', 'not an ip'];

        $found = app(AsLookup::class)->find($ask);

        $this->assertSame(["begin\r\n1.1.1.1\r\n2606:4700::1111\r\n5.5.5.5\r\nend\r\n"], $this->sent);
        $this->assertEqualsCanonicalizing(['1.1.1.1', '2606:4700::1111'], array_keys($found));
        $this->assertSame('Example One, Inc.', $found['1.1.1.1']->name);

        // The unknown one is remembered too, and a neighbour is covered by the prefix.
        app(AsLookup::class)->find([...$ask, '1.1.1.77']);
        $this->assertCount(1, $this->sent);

        $this->travel(31)->days();
        app(AsLookup::class)->find(['1.1.1.1']);
        $this->assertCount(2, $this->sent);
        $this->assertSame(1, DB::table('as_answers')->count()); // the old ones are cleared out
    }

    public function test_an_answer_with_a_prefix_that_doesnt_fit_is_kept_for_that_address_only(): void
    {
        $this->use('remote');
        $this->reply = "64500 | 1.1.1.1 | 0.0.0.0/0 | US | ARIN | 2010-07-14 | Example\n64501 | 8.8.8.8 | 9.9.9.0/24 | US | ARIN | 2010-07-14 | Example\n";

        $this->assertCount(2, app(AsLookup::class)->find(['1.1.1.1', '8.8.8.8']));
        $this->assertEqualsCanonicalizing(['1.1.1.1/32', '8.8.8.8/32'], DB::table('as_answers')->pluck('prefix')->all());
    }

    public function test_a_silent_service_is_left_alone_for_a_while(): void
    {
        $this->use('remote');
        $settings = app(AsLookupSettings::class);

        $this->assertSame([], app(AsLookup::class)->find(['1.1.1.1']));
        app(AsLookup::class)->find(['1.1.1.1']);
        $this->assertCount(1, $this->sent);
        $this->assertNotNull($settings->date('remote_failed_at'));

        $this->travel(6)->minutes();
        $this->reply = "64500 | 1.1.1.1 | 1.1.1.0/24 | US | ARIN | 2010-07-14 | Example\n";
        $this->assertCount(1, app(AsLookup::class)->find(['1.1.1.1']));
        $this->assertNull($settings->date('remote_failed_at'));
    }
}
