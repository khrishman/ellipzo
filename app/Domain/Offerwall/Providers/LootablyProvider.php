<?php

declare(strict_types=1);

namespace App\Domain\Offerwall\Providers;

use App\Domain\Offerwall\Contracts\OfferwallProvider;
use App\Domain\Offerwall\Data\OfferwallPostback;
use App\Domain\Offerwall\Services\OfferwallAmount;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * Lootably's offerwall. The wall link comes from the Lootably dashboard
 * (placement > integration link) with {USER_ID} in it. Postbacks are GET
 * requests whose hash is SHA-256 of userID + ip + revenue + currencyReward
 * + the placement's postback secret, computed over the values exactly as
 * sent. Lootably expects the body "1" back. status "0" marks a reversal
 * (Lootably says it only sends "1" today).
 */
final class LootablyProvider implements OfferwallProvider
{
    public function key(): string
    {
        return 'lootably';
    }

    public function label(): string
    {
        return (string) config('offerwalls.providers.lootably.label', 'Lootably');
    }

    public function isReady(): bool
    {
        return (bool) config('offerwalls.providers.lootably.enabled', false)
            && $this->secret() !== ''
            && $this->wallTemplate() !== null;
    }

    public function wallUrl(User $user): ?string
    {
        $template = $this->wallTemplate();

        if (! $this->isReady() || $template === null) {
            return null;
        }

        return str_replace('{USER_ID}', rawurlencode((string) $user->id), $template);
    }

    public function parsePostback(Request $request): ?OfferwallPostback
    {
        $secret = $this->secret();

        if ($secret === '') {
            return null;
        }

        $userId = self::text($request->query('user_id'));
        $transactionId = self::text($request->query('transaction_id'));
        $ip = self::text($request->query('ip')) ?? '';
        $revenue = self::text($request->query('revenue'));
        $reward = self::text($request->query('reward'));
        $hash = strtolower(self::text($request->query('hash')) ?? '');

        if ($userId === null || $transactionId === null || $revenue === null || $reward === null
            || preg_match('/^[0-9a-f]{64}$/', $hash) !== 1
            || ! hash_equals(hash('sha256', $userId.$ip.$revenue.$reward.$secret), $hash)
        ) {
            return null;
        }

        $revenueAtomic = OfferwallAmount::atomic($revenue);
        $rewardAtomic = OfferwallAmount::atomic($reward);

        if (! ctype_digit($userId) || preg_match('/^[A-Za-z0-9_.:-]{1,100}$/', $transactionId) !== 1 || $revenueAtomic === null || $rewardAtomic === null) {
            return null;
        }

        $offerName = self::text($request->query('offer_name'));

        return new OfferwallPostback(
            transactionId: $transactionId,
            userId: (int) $userId,
            revenueAtomic: $revenueAtomic,
            rewardAtomic: $rewardAtomic,
            reversal: self::text($request->query('status')) === '0',
            offerName: $offerName !== null ? mb_substr((string) preg_replace('/[\x00-\x1F\x7F]/u', '', $offerName), 0, 120) : null,
        );
    }

    public function acceptedResponse(): string
    {
        return '1';
    }

    private function wallTemplate(): ?string
    {
        $url = trim((string) config('offerwalls.providers.lootably.wall_url', ''));

        return $url !== '' && str_starts_with($url, 'https://') && str_contains($url, '{USER_ID}') ? $url : null;
    }

    private function secret(): string
    {
        return (string) config('offerwalls.providers.lootably.postback_secret', '');
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) && $value !== '' && strlen($value) <= 255 ? $value : null;
    }
}
