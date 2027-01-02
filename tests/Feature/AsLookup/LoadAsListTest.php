<?php

namespace Tests\Feature\AsLookup;

use App\Actions\AsLookup\LoadAsList;
use App\Services\AsLookup\AsListException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LoadAsListTest extends TestCase
{
    use AsListFixture;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['mymate.as_lookup.min_ranges' => 1]);
    }

    public function test_it_loads_announced_ranges_and_names(): void
    {
        $this->assertSame(['ranges_v4' => 3, 'ranges_v6' => 1, 'names' => 2], app(LoadAsList::class)($this->listFile()));

        $this->assertSame(4, DB::table('as_ranges')->count());
        $this->assertSame(0, DB::table('as_ranges')->where('asn', 0)->count());
        $this->assertSame('EXAMPLE-ONE - Example One, Inc.', DB::table('as_names')->where('asn', 64500)->value('name'));
    }

    public function test_a_plain_file_and_awkward_names_load(): void
    {
        app(LoadAsList::class)($this->listFile("1.1.1.0\t1.1.1.255\t64500\tNone\tBack\\slash \\N \xff\r\n2.2.2.0\t2.2.2.9\t64502\tUS\t\n", gzip: false));

        $row = DB::table('as_names')->where('asn', 64500)->first();
        $this->assertStringStartsWith('Back\\slash \\N ', $row->name);
        $this->assertNull($row->country);
        $this->assertSame('AS64502', DB::table('as_names')->where('asn', 64502)->value('name'));
    }

    public function test_loading_again_replaces_everything(): void
    {
        app(LoadAsList::class)($this->listFile());
        app(LoadAsList::class)($this->listFile("2.2.2.0\t2.2.2.255\t64502\tUS\tNEW\n"));
        app(LoadAsList::class)($this->listFile("3.3.3.0\t3.3.3.255\t64503\tUS\tNEWER\n"));

        $this->assertSame([64503], DB::table('as_ranges')->pluck('asn')->all());
        $this->assertSame([64503], DB::table('as_names')->pluck('asn')->all());
    }

    /** @return array<string, array{string, string}> */
    public static function badFiles(): array
    {
        return [
            'a web page' => ['<html><body>Sign in</body></html>', 'IPtoASN format'],
            'not an address' => ["1.1.1.0\t1.1.1.999\t64500\tUS\tX\n", 'IPtoASN format'],
            'ends before it starts' => ["1.1.1.9\t1.1.1.0\t64500\tUS\tX\n", 'aren\'t valid'],
            'the same range twice' => ["1.1.1.0\t1.1.1.9\t64500\tUS\tX\n1.1.1.0\t1.1.1.9\t64501\tUS\tY\n", 'aren\'t valid'],
            'empty' => ['', 'It had 0 ranges'],
        ];
    }

    #[DataProvider('badFiles')]
    public function test_a_bad_file_is_refused_and_the_list_stays(string $content, string $message): void
    {
        app(LoadAsList::class)($this->listFile());

        try {
            app(LoadAsList::class)($this->listFile($content));
            $this->fail('The file was accepted.');
        } catch (AsListException $e) {
            $this->assertStringContainsString($message, $e->getMessage());
            $this->assertTrue($e->rejected);
        }
        $this->assertSame(4, DB::table('as_ranges')->count());
    }

    public function test_a_cut_off_gzip_is_refused(): void
    {
        $lines = '';
        for ($i = 0; $i < 5000; $i++) {
            $ip = long2ip(ip2long('11.0.0.0') + $i * 256);
            $lines .= "{$ip}\t{$ip}\t".random_int(1, 99999)."\tUS\t".bin2hex(random_bytes(8))."\n";
        }
        $whole = gzencode($lines);

        // Wherever the cut falls: mid-line, or after a complete one.
        foreach (range(1, 20) as $i) {
            $path = $this->listFile(gzip: false, content: substr($whole, 0, intdiv(strlen($whole), 2) + $i * 7));
            try {
                app(LoadAsList::class)($path);
                $this->fail('The file was accepted.');
            } catch (AsListException $e) {
                $this->assertSame('The file is damaged or incomplete.', $e->getMessage());
            }
        }
        $this->assertSame(0, DB::table('as_ranges')->count());
    }

    public function test_a_list_much_smaller_than_the_current_one_is_refused(): void
    {
        app(LoadAsList::class)($this->listFile(), 5); // 4 of 5 is just enough

        $this->expectExceptionMessage('remove the current list first');
        app(LoadAsList::class)($this->listFile(), 6);
    }

    public function test_a_list_under_the_minimum_is_refused(): void
    {
        config(['mymate.as_lookup.min_ranges' => 5]);

        $this->expectExceptionMessage('at least 5');
        app(LoadAsList::class)($this->listFile());
    }

    public function test_a_file_that_unpacks_to_too_much_is_refused(): void
    {
        config(['mymate.as_lookup.max_unpacked_mb' => 1]);

        $this->expectExceptionMessage('far larger');
        app(LoadAsList::class)($this->listFile(str_repeat("\n", 20).str_repeat("1.1.1.0\t1.1.1.255\t0\tUS\t".str_repeat('x', 1000)."\n", 1100)));
    }
}
