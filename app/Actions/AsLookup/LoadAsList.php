<?php

namespace App\Actions\AsLookup;

use App\Services\AsLookup\AsListException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PDOException;

/**
 * Replace the local AS list with the one in a file: tab-separated "first address, last address, AS
 * number, country, AS name", plain or gzipped (the IPtoASN format). Ranges nobody announces (AS 0)
 * are left out.
 *
 * All or nothing. The rows go into new tables, which take the old ones' place only once the whole
 * file has been read and looks right, so lookups carry on against the old list until then and a
 * bad file changes nothing. All in Postgres' COPY: 585,000 rows take seconds.
 */
class LoadAsList
{
    /** Rows per COPY. Each one leaves part-filled pages behind: at 5,000 the list took half as much space again. */
    private const BATCH = 50000;

    /** @return array{ranges_v4: int, ranges_v6: int, names: int} */
    public function __invoke(string $path, int $currentRanges = 0): array
    {
        $in = @gzopen($path, 'rb'); // reads plain files too
        if ($in === false) {
            throw new AsListException('The file couldn\'t be read.', rejected: true);
        }

        try {
            return DB::transaction(function () use ($in, $path, $currentRanges): array {
                DB::statement('CREATE TABLE as_ranges_new (LIKE as_ranges INCLUDING ALL)');
                DB::statement('CREATE TABLE as_names_new (LIKE as_names INCLUDING ALL)');

                $counts = $this->copy($in, self::unpackedSize($path));
                $this->check($counts['ranges_v4'] + $counts['ranges_v6'], $currentRanges);

                // Everything slow happens before the swap: dropping a table makes its readers wait.
                DB::statement('ANALYZE as_ranges_new');
                DB::statement('ANALYZE as_names_new');
                foreach (['as_ranges', 'as_names'] as $table) {
                    DB::statement("DROP TABLE {$table}");
                    DB::statement("ALTER TABLE {$table}_new RENAME TO {$table}");
                }

                return $counts;
            });
        } catch (QueryException|PDOException) {
            // An address Postgres won't take, a range that ends before it starts, or one listed twice.
            throw new AsListException('The file has address ranges that aren\'t valid.', rejected: true);
        } finally {
            gzclose($in);
        }
    }

    /**
     * @param  resource  $in
     * @return array{ranges_v4: int, ranges_v6: int, names: int}
     */
    private function copy($in, ?int $expectedBytes): array
    {
        $maxBytes = (int) config('mymate.as_lookup.max_unpacked_mb', 1024) * 1024 * 1024;
        $bytes = $v4 = $v6 = 0;
        $rows = $names = [];

        while (($line = gzgets($in, 4096)) !== false) {
            // A small gzip can unpack to anything.
            if (($bytes += strlen($line)) > $maxBytes) {
                throw new AsListException('The file is far larger than an AS list should be.', rejected: true);
            }
            $line = rtrim($line, "\r\n");
            if ($line === '') {
                continue;
            }
            $f = explode("\t", $line);
            if (count($f) < 5 || ! ctype_digit($f[2]) || strlen($f[2]) > 10
                || ! filter_var($f[0], FILTER_VALIDATE_IP) || ! filter_var($f[1], FILTER_VALIDATE_IP)) {
                // The last line of a cut-off file is usually half a line: say so, rather than "wrong format".
                throw gzeof($in) && $expectedBytes !== null && $bytes !== $expectedBytes
                    ? self::damaged()
                    : new AsListException('The file isn\'t an AS list in the IPtoASN format.', rejected: true);
            }
            $asn = (int) $f[2];
            if ($asn === 0) {
                continue;
            }
            str_contains($f[0], ':') ? $v6++ : $v4++;
            $rows[] = "{$f[0]}\t{$f[1]}\t{$asn}";
            $names[$asn] ??= [$f[4], $f[3]];
            if (count($rows) >= self::BATCH) {
                $this->send('as_ranges_new', $rows);
                $rows = [];
            }
        }
        // PHP reads a cut-off gzip as one that simply ended, so compare with the size it should have.
        if (! gzeof($in) || ($expectedBytes !== null && $bytes !== $expectedBytes)) {
            throw self::damaged();
        }
        $this->send('as_ranges_new', $rows);

        $rows = [];
        foreach ($names as $asn => [$name, $country]) {
            $name = mb_substr(trim(mb_scrub($name, 'UTF-8')), 0, 255);
            $rows[] = $asn."\t".$this->escape($name !== '' ? $name : "AS{$asn}")."\t".(preg_match('/^[A-Z]{2}$/', $country) ? $country : '\\N');
            if (count($rows) >= self::BATCH) {
                $this->send('as_names_new', $rows);
                $rows = [];
            }
        }
        $this->send('as_names_new', $rows);

        return ['ranges_v4' => $v4, 'ranges_v6' => $v6, 'names' => count($names)];
    }

    private static function damaged(): AsListException
    {
        return new AsListException('The file is damaged or incomplete.', rejected: true);
    }

    /** The unpacked size a gzip file ends with; null for a plain file. */
    private static function unpackedSize(string $path): ?int
    {
        $f = fopen($path, 'rb');
        $gzip = fread($f, 2) === "\x1f\x8b";
        $tail = $gzip && fseek($f, -4, SEEK_END) === 0 ? (string) fread($f, 4) : '';
        fclose($f);

        return $gzip ? (strlen($tail) === 4 ? (int) unpack('V', $tail)[1] : 0) : null;
    }

    /** Too few ranges means a cut-off or wrong file, however well-formed. */
    private function check(int $ranges, int $current): void
    {
        $min = (int) config('mymate.as_lookup.min_ranges', 100000);
        if ($ranges < $min) {
            throw new AsListException('It had '.number_format($ranges).($ranges === 1 ? ' range' : ' ranges').', and a full list has at least '.number_format($min).'.', rejected: true);
        }
        if ($ranges < $current * 0.8) {
            throw new AsListException('It had '.number_format($ranges).' ranges, and the current one has '.number_format($current)
                .'. If that\'s right, remove the current list first.', rejected: true);
        }
    }

    /** @param list<string> $rows */
    private function send(string $table, array $rows): void
    {
        if ($rows !== [] && ! DB::connection()->getPdo()->pgsqlCopyFromArray($table, $rows, "\t", '\\\\N')) {
            throw new AsListException('The list couldn\'t be saved to the database.');
        }
    }

    private function escape(string $v): string
    {
        return str_replace(['\\', "\t", "\n", "\r", "\0"], ['\\\\', ' ', ' ', ' ', ''], $v);
    }
}
