<?php

use App\Domain\Risk\Contracts\IpCountryResolver;
use App\Domain\Risk\Contracts\ProxyDetector;
use App\Domain\Risk\Detectors\DatabaseIpCountry;
use App\Domain\Risk\Detectors\LocalProxyCheck;
use App\Domain\Risk\Enums\RiskEvent;
use App\Domain\Risk\Enums\RiskFlagKind;
use App\Domain\Risk\Enums\RiskFlagStatus;
use App\Domain\Risk\Models\RiskFlag;
use App\Domain\Risk\Models\RiskSignal;
use App\Domain\Risk\Services\DeviceIdentity;
use App\Domain\Risk\Services\RiskFlagService;
use App\Domain\Risk\Services\RiskSignalRecorder;
use App\Domain\Wallet\Services\WithdrawalService;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

const DEVICE_A = 'deviceAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA';
const DEVICE_B = 'deviceBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBB';

function riskRequest(string $ip = '203.0.113.10', ?string $device = DEVICE_A, ?string $fingerprint = null, array $headers = []): Request
{
    $cookies = [];

    if ($device !== null) {
        $cookies['ellipzo_device'] = $device;
    }

    if ($fingerprint !== null) {
        $cookies['ellipzo_fp'] = $fingerprint;
    }

    $server = ['REMOTE_ADDR' => $ip, 'HTTP_USER_AGENT' => 'Mozilla/5.0 Test'];

    foreach ($headers as $name => $value) {
        $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
    }

    return Request::create('/', 'GET', [], $cookies, [], $server);
}

function recordSignal(User $user, Request $request, RiskEvent $event = RiskEvent::Login): ?RiskSignal
{
    return app(RiskSignalRecorder::class)->record($user, $event, $request);
}

test('logging in records the IP address, browser and a hashed device id', function () {
    $user = User::factory()->create(['password' => 'Password!123']);

    $this->withCookie('ellipzo_device', DEVICE_A)
        ->withServerVariables(['REMOTE_ADDR' => '198.51.100.7'])
        ->withHeader('User-Agent', 'TestBrowser/1.0')
        ->post('/login', ['email' => $user->email, 'password' => 'Password!123'])
        ->assertRedirect(route('dashboard', absolute: false));

    $signal = RiskSignal::query()->sole();
    expect($signal->user_id)->toBe($user->id)
        ->and($signal->event)->toBe(RiskEvent::Login)
        ->and($signal->ip_address)->toBe('198.51.100.7')
        ->and($signal->user_agent)->toBe('TestBrowser/1.0')
        ->and($signal->device_hash)->toBe(DeviceIdentity::hash('device', DEVICE_A))
        ->and($signal->device_hash)->not->toContain(DEVICE_A);
});

test('a browser without a device id gets one, and it is used straight away', function () {
    config([
        'legal.documents.terms' => ['title' => 'Terms of Service', 'version' => 'test-terms-v1', 'published' => true],
        'legal.documents.privacy' => ['title' => 'Privacy Policy', 'version' => 'test-privacy-v1', 'published' => true],
    ]);

    $response = $this->post('/register', [
        'name' => 'Ada Lovelace',
        'email' => 'ada@example.com',
        'password' => 'Password!123',
        'password_confirmation' => 'Password!123',
        'terms' => true,
    ]);

    $response->assertCookie('ellipzo_device');

    $events = RiskSignal::query()->orderBy('id')->pluck('event')->map(fn (RiskEvent $e): string => $e->value)->all();
    expect($events)->toBe(['registered', 'login'])
        ->and(RiskSignal::query()->whereNull('device_hash')->count())->toBe(0);
});

test('submitting a task and asking for a withdrawal are recorded', function () {
    $campaign = $this->activeCampaign($this->fundedAdvertiser());
    $worker = $this->eligibleUser();

    $this->actingAs($worker)->withCookie('ellipzo_device', DEVICE_A)
        ->post('/tasks/'.$campaign->id.'/submissions', ['proof_text' => 'Followed as @ram'])
        ->assertRedirect('/tasks/'.$campaign->id);

    [$earner] = $this->fundedWithdrawalUser();
    $this->actingAs($earner)->withCookie('ellipzo_device', DEVICE_B)
        ->post('/withdrawals', ['method' => 'esewa', 'destination' => '9812345678', 'amount' => '5'])
        ->assertRedirect('/withdrawals');

    expect(RiskSignal::query()->where('user_id', $worker->id)->value('event'))->toBe(RiskEvent::TaskSubmitted)
        ->and(RiskSignal::query()->where('user_id', $earner->id)->value('event'))->toBe(RiskEvent::WithdrawalRequested);
});

test('two accounts on one device are both flagged and their withdrawals paused', function () {
    [$first] = $this->fundedWithdrawalUser();
    [$second] = $this->fundedWithdrawalUser();
    $withdrawal = $this->withdrawals()->request($first, 'esewa', '9811111111', '5');

    recordSignal($first, riskRequest('203.0.113.10', DEVICE_A));
    recordSignal($second, riskRequest('198.51.100.20', DEVICE_A));

    $flags = RiskFlag::query()->where('kind', RiskFlagKind::SharedDevice->value)->orderBy('user_id')->get();
    expect($flags)->toHaveCount(2)
        ->and($flags[0]->user_id)->toBe($first->id)
        ->and($flags[0]->linkedUserIds())->toBe([$second->id])
        ->and($flags[1]->linkedUserIds())->toBe([$first->id])
        ->and($flags[0]->holds_withdrawals)->toBeTrue()
        ->and($flags[0]->summary)->toBe('Used the same browser or device as 1 other account.');

    $withdrawal->refresh();
    expect($withdrawal->isHeldForReview())->toBeTrue()
        ->and($withdrawal->review_reason)->toBe(WithdrawalService::ACCOUNT_REVIEW_REASON);

    // A new withdrawal from the flagged second account starts out paused.
    $next = $this->withdrawals()->request($second, 'khalti', '9822222222', '5');
    expect($next->isHeldForReview())->toBeTrue()
        ->and($next->review_reason)->toBe(WithdrawalService::ACCOUNT_REVIEW_REASON);
});

test('different devices and old device records raise nothing', function () {
    $first = User::factory()->create();
    $second = User::factory()->create();

    recordSignal($first, riskRequest('203.0.113.10', DEVICE_A));
    Carbon::setTestNow(now()->addDays(91));
    recordSignal($second, riskRequest('198.51.100.20', DEVICE_A));
    recordSignal($second, riskRequest('198.51.100.20', DEVICE_B));
    Carbon::setTestNow();

    expect(RiskFlag::query()->count())->toBe(0);
});

test('a matching browser fingerprint only counts together with the same IP address', function () {
    $first = User::factory()->create();
    $second = User::factory()->create();
    $third = User::factory()->create();
    $fp = str_repeat('ab', 16);

    recordSignal($first, riskRequest('203.0.113.10', null, $fp));
    recordSignal($second, riskRequest('198.51.100.20', null, $fp));
    expect(RiskFlag::query()->count())->toBe(0);

    recordSignal($third, riskRequest('203.0.113.10', null, $fp));
    expect(RiskFlag::query()->where('user_id', $third->id)->value('kind'))->toBe(RiskFlagKind::SharedDevice);
});

test('a shared IP address is flagged only from the configured number of accounts, without pausing withdrawals', function () {
    $users = User::factory()->count(3)->create();

    recordSignal($users[0], riskRequest('203.0.113.50', null));
    recordSignal($users[1], riskRequest('203.0.113.50', null));
    expect(RiskFlag::query()->count())->toBe(0);

    recordSignal($users[2], riskRequest('203.0.113.50', null));

    $flag = RiskFlag::query()->sole();
    expect($flag->kind)->toBe(RiskFlagKind::SharedIp)
        ->and($flag->user_id)->toBe($users[2]->id)
        ->and($flag->linkedUserIds())->toBe([$users[0]->id, $users[1]->id])
        ->and($flag->holds_withdrawals)->toBeFalse()
        ->and($flag->summary)->toContain('203.0.113.50');
});

test('an open flag grows instead of duplicating, and a cleared one only returns for a new account', function () {
    [$owner] = $this->fundedWithdrawalUser();
    $sibling = User::factory()->create();
    $stranger = User::factory()->create();
    $staff = $this->payoutStaff('administrator');

    recordSignal($sibling, riskRequest(device: DEVICE_A));
    recordSignal($owner, riskRequest(device: DEVICE_A));
    recordSignal($owner, riskRequest(device: DEVICE_A));

    $flag = RiskFlag::query()->where('user_id', $owner->id)->sole();
    app(RiskFlagService::class)->clear($staff, $flag, 'Brother and sister, one laptop');

    recordSignal($owner, riskRequest(device: DEVICE_A));
    expect(RiskFlag::query()->where('user_id', $owner->id)->count())->toBe(1);

    recordSignal($stranger, riskRequest(device: DEVICE_A));
    $open = RiskFlag::query()->where('user_id', $owner->id)->where('status', RiskFlagStatus::Open->value)->sole();
    expect($open->linkedUserIds())->toBe([$stranger->id]);
});

test('the local proxy check matches listed ranges and is off by default', function () {
    $user = User::factory()->create();
    $path = storage_path('framework/testing/proxy-ranges.txt');
    @mkdir(dirname($path), 0777, true);
    file_put_contents($path, "# data centres\n192.0.2.0/24\n");
    LocalProxyCheck::forgetCache();

    recordSignal($user, riskRequest('192.0.2.44', null));
    expect(RiskSignal::query()->latest('id')->value('proxy_reason'))->toBeNull();

    config(['risk.proxy.driver' => 'local', 'risk.proxy.ranges_path' => $path]);
    recordSignal($user, riskRequest('192.0.2.44', null));

    expect(RiskSignal::query()->latest('id')->value('proxy_reason'))->toContain('192.0.2.0/24')
        ->and(RiskFlag::query()->where('kind', RiskFlagKind::Proxy->value)->sole()->holds_withdrawals)->toBeFalse();

    @unlink($path);
    LocalProxyCheck::forgetCache();
});

test('proxy headers count only when header heuristics are on', function () {
    $user = User::factory()->create();
    config(['risk.proxy.driver' => 'local', 'risk.proxy.ranges_path' => null]);

    recordSignal($user, riskRequest('198.51.100.9', null, headers: ['Via' => '1.1 squid']));
    expect(RiskFlag::query()->count())->toBe(0);

    config(['risk.proxy.header_heuristics' => true]);
    recordSignal($user, riskRequest('198.51.100.9', null, headers: ['Via' => '1.1 squid']));
    expect(RiskFlag::query()->where('kind', RiskFlagKind::Proxy->value)->count())->toBe(1);
});

test('a CDN country header that differs from the profile country is flagged', function () {
    $user = $this->withdrawalEligibleUser('NP');
    config(['risk.geoip.driver' => 'header', 'risk.geoip.header' => 'CF-IPCountry']);

    recordSignal($user, riskRequest(device: null, headers: ['CF-IPCountry' => 'NP']));
    recordSignal($user, riskRequest(device: null, headers: ['CF-IPCountry' => 'XX']));
    expect(RiskFlag::query()->count())->toBe(0);

    recordSignal($user, riskRequest(device: null, headers: ['CF-IPCountry' => 'in']));

    $flag = RiskFlag::query()->sole();
    expect($flag->kind)->toBe(RiskFlagKind::CountryMismatch)
        ->and($flag->summary)->toBe('Profile country is NP, but the IP address was in IN.')
        ->and(RiskSignal::query()->latest('id')->value('ip_country'))->toBe('IN');
});

test('an imported IP-to-country file answers lookups for IPv4 and IPv6', function () {
    $path = storage_path('framework/testing/ip-countries.csv.gz');
    @mkdir(dirname($path), 0777, true);
    file_put_contents($path, gzencode("1.0.0.0,1.0.0.255,AU\n27.34.0.0,27.34.127.255,NP\nbad,line\n2400:1a00::,2400:1a00:ffff:ffff:ffff:ffff:ffff:ffff,NP\n"));

    $this->artisan('risk:import-ip-countries', ['path' => $path])
        ->expectsOutputToContain('Imported 3 range(s), skipped 1 line(s).')
        ->assertSuccessful();

    expect(DatabaseIpCountry::lookup('27.34.10.1'))->toBe('NP')
        ->and(DatabaseIpCountry::lookup('1.0.0.9'))->toBe('AU')
        ->and(DatabaseIpCountry::lookup('2400:1a00::5'))->toBe('NP')
        ->and(DatabaseIpCountry::lookup('8.8.8.8'))->toBeNull();

    @unlink($path);
});

test('a provider class can be plugged in by name', function () {
    $detector = new class implements ProxyDetector
    {
        public function check(Request $request, string $ip): ?string
        {
            return 'provider says hosting';
        }
    };
    $countries = new class implements IpCountryResolver
    {
        public function countryFor(Request $request, string $ip): ?string
        {
            return 'US';
        }
    };
    app()->instance($detector::class, $detector);
    app()->instance($countries::class, $countries);
    config(['risk.proxy.driver' => $detector::class, 'risk.geoip.driver' => $countries::class]);

    $signal = recordSignal(User::factory()->create(), riskRequest(device: null));

    expect($signal->proxy_reason)->toBe('provider says hosting')
        ->and($signal->ip_country)->toBe('US');
});

test('an unknown driver is reported but never stops the login', function () {
    config(['risk.proxy.driver' => 'NoSuchProvider']);
    $user = User::factory()->create(['password' => 'Password!123']);

    $this->post('/login', ['email' => $user->email, 'password' => 'Password!123'])
        ->assertRedirect(route('dashboard', absolute: false));

    $this->assertAuthenticatedAs($user);
    expect(RiskSignal::query()->count())->toBe(0);
});

test('recording can be switched off', function () {
    config(['risk.enabled' => false]);

    expect(recordSignal(User::factory()->create(), riskRequest()))->toBeNull()
        ->and(RiskSignal::query()->count())->toBe(0);
});

test('old signals are pruned and flags are kept', function () {
    $first = User::factory()->create();
    $second = User::factory()->create();
    Carbon::setTestNow(now()->subDays(200));
    recordSignal($first, riskRequest(device: DEVICE_A));
    recordSignal($second, riskRequest(device: DEVICE_A));
    Carbon::setTestNow();
    recordSignal($first, riskRequest(device: DEVICE_B));

    $this->artisan('risk:prune-signals')->expectsOutputToContain('Deleted 2 signal(s)')->assertSuccessful();

    expect(RiskSignal::query()->count())->toBe(1)
        ->and(RiskFlag::query()->count())->toBe(2);
});
