<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Risk\Support\IpAddress;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Loads an IP-to-country file into ip_country_ranges for
 * RISK_GEOIP_DRIVER=database. Each line is "start,end,country" (the
 * format of DB-IP's free "IP to Country Lite" CSV, which needs no
 * account; it is CC BY 4.0, so credit DB-IP if you use it). Plain .csv
 * or .csv.gz. The table is replaced in one transaction, so lookups never
 * see half a file.
 */
final class ImportIpCountriesCommand extends Command
{
    protected $signature = 'risk:import-ip-countries {path : A .csv or .csv.gz file of start,end,country lines}';

    protected $description = 'Import an IP-to-country CSV for the fraud checks\' country comparison.';

    public function handle(): int
    {
        $path = (string) $this->argument('path');

        if (! is_file($path) || ! is_readable($path)) {
            $this->error("Can't read {$path}.");

            return self::FAILURE;
        }

        $handle = fopen(str_ends_with(strtolower($path), '.gz') ? 'compress.zlib://'.$path : $path, 'rb');

        if ($handle === false) {
            $this->error("Can't open {$path}.");

            return self::FAILURE;
        }

        $imported = 0;
        $skipped = 0;

        try {
            DB::transaction(function () use ($handle, &$imported, &$skipped): void {
                DB::table('ip_country_ranges')->delete();

                $batch = [];

                while (($row = fgetcsv($handle, escape: '\\')) !== false) {
                    if (count($row) < 3) {
                        $skipped++;

                        continue;
                    }

                    $start = IpAddress::toBinary16((string) $row[0]);
                    $end = IpAddress::toBinary16((string) $row[1]);
                    $country = strtoupper(trim((string) $row[2]));

                    if ($start === null || $end === null || strcmp($start, $end) > 0 || preg_match('/^[A-Z]{2}$/', $country) !== 1 || $country === 'ZZ') {
                        $skipped++;

                        continue;
                    }

                    $batch[] = ['range_start' => $start, 'range_end' => $end, 'country_code' => $country];

                    if (count($batch) === 500) {
                        DB::table('ip_country_ranges')->insert($batch);
                        $imported += count($batch);
                        $batch = [];
                    }
                }

                if ($batch !== []) {
                    DB::table('ip_country_ranges')->insert($batch);
                    $imported += count($batch);
                }
            });
        } finally {
            fclose($handle);
        }

        $this->info("Imported {$imported} range(s), skipped {$skipped} line(s).");

        return $imported > 0 ? self::SUCCESS : self::FAILURE;
    }
}
