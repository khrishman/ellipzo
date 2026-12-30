<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Country;
use App\Models\CountryCapability;
use Illuminate\Console\Command;

/**
 * Opens (or with --disable, closes) Ellipzo in one or more countries.
 *
 * Every country starts fully closed (see CountrySeeder), and until the
 * admin panel has a country settings page this is the supported way to
 * open one, locally or on a server:
 *
 *   php artisan country:enable NP
 *   php artisan country:enable NP IN --only=advertising --only=deposits
 *   php artisan country:enable NP --disable --only=withdrawals
 *
 * Only the capability flags named are changed; the minimum age and any
 * flag not named stay as they are.
 */
final class EnableCountryCommand extends Command
{
    public const array CAPABILITIES = ['registration', 'earning', 'advertising', 'deposits', 'withdrawals'];

    protected $signature = 'country:enable
        {codes* : Two-letter country codes, e.g. NP}
        {--only=* : Only change these: registration, earning, advertising, deposits, withdrawals (default: all)}
        {--disable : Close the named capabilities instead of opening them}';

    protected $description = 'Open (or close) Ellipzo features in one or more countries.';

    public function handle(): int
    {
        $capabilities = $this->option('only') === [] ? self::CAPABILITIES : array_map('strtolower', $this->option('only'));
        $unknown = array_diff($capabilities, self::CAPABILITIES);

        if ($unknown !== []) {
            $this->error('Unknown capability: '.implode(', ', $unknown).'. Use: '.implode(', ', self::CAPABILITIES).'.');

            return self::INVALID;
        }

        if (Country::query()->doesntExist()) {
            $this->error('No countries found. Run php artisan db:seed first (or php artisan db:seed --class=CountrySeeder).');

            return self::FAILURE;
        }

        $value = ! $this->option('disable');
        $changes = [];
        foreach ($capabilities as $capability) {
            $changes["{$capability}_enabled"] = $value;
        }

        $status = self::SUCCESS;

        foreach ($this->argument('codes') as $code) {
            $code = mb_strtoupper(trim((string) $code));
            $country = Country::query()->where('code', $code)->first();

            if ($country === null) {
                $this->error("{$code}: not a known country code.");
                $status = self::FAILURE;

                continue;
            }

            $row = CountryCapability::query()->firstOrNew(['country_code' => $code]);
            if (! $row->exists) {
                $row->fill([
                    'registration_enabled' => false,
                    'earning_enabled' => false,
                    'advertising_enabled' => false,
                    'deposits_enabled' => false,
                    'withdrawals_enabled' => false,
                    'minimum_age' => 18,
                ]);
            }
            $row->fill($changes)->save();

            $open = array_filter(self::CAPABILITIES, fn (string $c): bool => (bool) $row->{"{$c}_enabled"});
            $this->info("{$country->name} ({$code}): ".($open === [] ? 'everything closed' : 'open for '.implode(', ', $open)).'.');
        }

        if ($status === self::SUCCESS) {
            $this->line('Signed-in users see the change on their next page load.');
        }

        return $status;
    }
}
