<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Crypto;

/**
 * A blockchain network a crypto deposit or payout method runs on. Knows
 * what a valid wallet address and transaction hash look like there, and
 * how to write them in one standard form so the same address or hash
 * always compares equal.
 *
 * Networks that need a memo or tag next to the address (TON, XRP and the
 * like) are left out on purpose: a missing memo loses the money.
 */
enum CryptoNetwork: string
{
    case Trc20 = 'trc20';
    case Bep20 = 'bep20';
    case Polygon = 'polygon';
    case Solana = 'solana';

    public function label(): string
    {
        return match ($this) {
            self::Trc20 => 'TRON (TRC20)',
            self::Bep20 => 'BNB Smart Chain (BEP20)',
            self::Polygon => 'Polygon',
            self::Solana => 'Solana',
        };
    }

    /**
     * Networks that share one address format: the same EVM address on
     * BEP20 and Polygon belongs to the same wallet owner.
     */
    public function family(): string
    {
        return match ($this) {
            self::Trc20 => 'tron',
            self::Bep20, self::Polygon => 'evm',
            self::Solana => 'solana',
        };
    }

    /**
     * The coin each transfer's network fee is paid in, which Ellipzo's
     * payout wallet must also hold.
     */
    public function gasCoin(): string
    {
        return match ($this) {
            self::Trc20 => 'TRX',
            self::Bep20 => 'BNB',
            self::Polygon => 'POL',
            self::Solana => 'SOL',
        };
    }

    public function addressHint(): string
    {
        return match ($this) {
            self::Trc20 => 'Starts with T, 34 characters',
            self::Bep20, self::Polygon => 'Starts with 0x, 42 characters',
            self::Solana => '32 to 44 letters and digits',
        };
    }

    /**
     * A public block explorer page for a transaction, for staff checking
     * a deposit or a payout. Only built from a hash that passed
     * normaliseTransactionHash(), so it can't carry anything else.
     */
    public function explorerTransactionUrl(string $hash): ?string
    {
        $hash = $this->normaliseTransactionHash($hash);

        if ($hash === null) {
            return null;
        }

        return match ($this) {
            self::Trc20 => 'https://tronscan.org/#/transaction/'.$hash,
            self::Bep20 => 'https://bscscan.com/tx/'.$hash,
            self::Polygon => 'https://polygonscan.com/tx/'.$hash,
            self::Solana => 'https://solscan.io/tx/'.$hash,
        };
    }

    /**
     * The address in standard form, or null when it isn't a valid
     * address on this network. EVM addresses are lowercased (they are not
     * case sensitive); TRON and Solana addresses are case sensitive and
     * kept as typed.
     */
    public function normaliseAddress(string $address): ?string
    {
        $address = trim($address);

        return match ($this->family()) {
            'tron' => self::isTronAddress($address) ? $address : null,
            'evm' => preg_match('/^0x[0-9a-fA-F]{40}$/', $address) === 1 && strtolower($address) !== '0x'.str_repeat('0', 40)
                ? strtolower($address)
                : null,
            'solana' => preg_match('/^[1-9A-HJ-NP-Za-km-z]{32,44}$/', $address) === 1 && self::isSolanaKey($address)
                ? $address
                : null,
        };
    }

    /**
     * The transaction hash in standard form, or null when it can't be one
     * on this network. TRON hashes are 64 hex characters (shown without
     * 0x on Tronscan); EVM hashes are 0x plus 64 hex characters; a Solana
     * transaction is identified by its 64-byte Base58 signature.
     */
    public function normaliseTransactionHash(string $hash): ?string
    {
        $hash = trim($hash);

        return match ($this->family()) {
            'tron' => preg_match('/^(?:0x)?([0-9a-fA-F]{64})$/', $hash, $m) === 1 ? strtolower($m[1]) : null,
            'evm' => preg_match('/^(?:0x)?([0-9a-fA-F]{64})$/', $hash, $m) === 1 ? '0x'.strtolower($m[1]) : null,
            'solana' => preg_match('/^[1-9A-HJ-NP-Za-km-z]{64,90}$/', $hash) === 1 && strlen((string) Base58::decode($hash)) === 64
                ? $hash
                : null,
        };
    }

    /**
     * 32 bytes, and not all zeros (the system program, which can't hold
     * tokens for anyone).
     */
    private static function isSolanaKey(string $address): bool
    {
        $raw = Base58::decode($address);

        return $raw !== null && strlen($raw) === 32 && $raw !== str_repeat("\0", 32);
    }

    /**
     * A TRON address is Base58Check: 0x41, 20 address bytes, and the
     * first four bytes of a double SHA-256 of those 21 bytes.
     */
    private static function isTronAddress(string $address): bool
    {
        if (preg_match('/^T[1-9A-HJ-NP-Za-km-z]{33}$/', $address) !== 1) {
            return false;
        }

        $raw = Base58::decode($address);

        if ($raw === null || strlen($raw) !== 25 || $raw[0] !== "\x41") {
            return false;
        }

        $payload = substr($raw, 0, 21);
        $checksum = substr(hash('sha256', hash('sha256', $payload, true), true), 0, 4);

        return hash_equals($checksum, substr($raw, 21, 4));
    }
}
