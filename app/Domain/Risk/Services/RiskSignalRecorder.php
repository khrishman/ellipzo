<?php

declare(strict_types=1);

namespace App\Domain\Risk\Services;

use App\Domain\Risk\Contracts\IpCountryResolver;
use App\Domain\Risk\Contracts\ProxyDetector;
use App\Domain\Risk\Enums\RiskEvent;
use App\Domain\Risk\Models\RiskSignal;
use App\Domain\Risk\Support\IpAddress;
use App\Models\User;
use Illuminate\Http\Request;
use Throwable;

/**
 * Records where a sign-up, login, task submission or withdrawal request
 * came from, then runs the duplicate-account checks. A failure here is
 * reported and swallowed: a fraud check must never stop someone logging
 * in or getting paid.
 */
final class RiskSignalRecorder
{
    public function __construct(private readonly DuplicateAccountDetector $detector) {}

    public function record(User $user, RiskEvent $event, Request $request): ?RiskSignal
    {
        if (! config('risk.enabled', true) || ! $user->exists) {
            return null;
        }

        try {
            $ip = $request->ip();
            $ip = is_string($ip) && IpAddress::isValid($ip) ? $ip : null;
            $deviceId = DeviceIdentity::deviceId($request);
            $fingerprint = DeviceIdentity::fingerprint($request);
            $userAgent = mb_substr(trim((string) $request->userAgent()), 0, 255);

            // Resolved here, inside the try: a misconfigured driver is
            // reported, not thrown at the person logging in.
            $country = $ip !== null ? app(IpCountryResolver::class)->countryFor($request, $ip) : null;
            $country = is_string($country) && preg_match('/^[A-Z]{2}$/', $country) === 1 ? $country : null;
            $proxyReason = $ip !== null ? app(ProxyDetector::class)->check($request, $ip) : null;

            $signal = new RiskSignal;
            $signal->forceFill([
                'user_id' => $user->id,
                'event' => $event,
                'ip_address' => $ip,
                'ip_country' => $country,
                'device_hash' => $deviceId !== null ? DeviceIdentity::hash('device', $deviceId) : null,
                'fingerprint_hash' => $fingerprint !== null ? DeviceIdentity::hash('fingerprint', $fingerprint) : null,
                'user_agent' => $userAgent !== '' ? $userAgent : null,
                'proxy_reason' => $proxyReason !== null ? mb_substr($proxyReason, 0, 255) : null,
            ])->save();

            $this->detector->analyse($user, $signal);

            return $signal;
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }
    }
}
