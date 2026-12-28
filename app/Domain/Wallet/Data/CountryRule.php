<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Data;

use InvalidArgumentException;

/**
 * Which countries a payout or deposit method is offered in: "only" these
 * (empty means every country), minus "except" these. Country codes are
 * ISO 3166-1 alpha-2, as on user profiles. The country itself must still
 * have withdrawals or deposits switched on in country settings.
 */
final readonly class CountryRule
{
    /**
     * @param  list<string>  $only
     * @param  list<string>  $except
     */
    public function __construct(
        public array $only = [],
        public array $except = [],
    ) {}

    public static function fromConfig(mixed $only, mixed $except, string $context): self
    {
        return new self(self::parse($only, $context), self::parse($except, $context));
    }

    public function allows(?string $countryCode): bool
    {
        if ($countryCode === null || $countryCode === '') {
            return false;
        }

        $code = strtoupper($countryCode);

        if ($this->only !== [] && ! in_array($code, $this->only, true)) {
            return false;
        }

        return ! in_array($code, $this->except, true);
    }

    /**
     * Accepts a list or a comma-separated string ("NP, IN").
     *
     * @return list<string>
     */
    private static function parse(mixed $value, string $context): array
    {
        if ($value === null || $value === '') {
            return [];
        }

        $items = is_array($value) ? $value : explode(',', (string) $value);
        $codes = [];

        foreach ($items as $item) {
            $code = strtoupper(trim((string) $item));

            if ($code === '') {
                continue;
            }

            if (preg_match('/^[A-Z]{2}$/', $code) !== 1) {
                throw new InvalidArgumentException("{$context} has an invalid country code [{$code}].");
            }

            $codes[] = $code;
        }

        return array_values(array_unique($codes));
    }
}
