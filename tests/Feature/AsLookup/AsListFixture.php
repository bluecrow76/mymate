<?php

namespace Tests\Feature\AsLookup;

/** A small AS list in the IPtoASN format. The numbers and names are made up. */
trait AsListFixture
{
    private const LIST = "1.1.1.0\t1.1.1.255\t64500\tUS\tEXAMPLE-ONE - Example One, Inc.\n"
        ."5.0.0.0\t5.0.255.255\t0\tNone\tNot routed\n"
        ."8.8.0.0\t8.8.9.255\t64501\tNL\tEXAMPLE-TWO\n"
        ."9.9.9.0\t9.9.9.255\t64501\tNL\tEXAMPLE-TWO\n"
        ."2606:4700::\t2606:4700:ffff:ffff:ffff:ffff:ffff:ffff\t64500\tUS\tEXAMPLE-ONE - Example One, Inc.\n";

    private function listFile(string $content = self::LIST, bool $gzip = true): string
    {
        $path = tempnam(sys_get_temp_dir(), 'aslist');
        file_put_contents($path, $gzip ? gzencode($content) : $content);

        return $path;
    }
}
