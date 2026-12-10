<?php

use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Modules\Core\Models\User;
use Modules\Financial\Gateways\Gateway;
use Modules\Financial\Gateways\GatewayCredentialValidator;
use Tests\TestCase;

require_once __DIR__.'/../Core/CoreTestHelpers.php';
require_once __DIR__.'/../Core/CoreHttpHelpers.php';

uses(TestCase::class, DatabaseTransactions::class);

final class FakeGatewayValidator implements GatewayCredentialValidator
{
    public static bool $ok = true;

    public function validate(Gateway $gateway, string $apiKey, string $apiSecret): bool
    {
        return self::$ok;
    }
}

beforeEach(function () {
    FakeGatewayValidator::$ok = true;
    app()->bind(GatewayCredentialValidator::class, FakeGatewayValidator::class);
    [$this->idA, $this->adminA] = coreHttpTenant('alpha');
    [$this->idB, $this->adminB] = coreHttpTenant('beta');
});

function taxBody(array $o = []): array
{
    return array_merge(['name' => 'VAT', 'rate' => '15', 'is_compound' => false, 'is_default' => true], $o);
}

it('lets a Tenant Admin create a tax rate (permission is granted on first use)', function () {
    $this->actingAs($this->adminA, 'workspace')->postJson(coreHost('alpha', '/financial/taxes'), taxBody())
        ->assertCreated()->assertJsonPath('name', 'VAT')->assertJsonPath('rate', '15')->assertJsonPath('is_default', true);
});

it('refuses a user without financial.settings.manage with 403', function () {
    $pat = coreHttpPlainUser('alpha');
    $this->actingAs($pat, 'workspace')->postJson(coreHost('alpha', '/financial/taxes'), taxBody())->assertForbidden();
    $this->actingAs($pat, 'workspace')->postJson(coreHost('alpha', '/financial/payment-gateways'), [])->assertForbidden();
});

it('keeps only one default tax rate per tenant', function () {
    $u = $this->actingAs($this->adminA, 'workspace');
    $u->postJson(coreHost('alpha', '/financial/taxes'), taxBody())->assertCreated();
    $u->postJson(coreHost('alpha', '/financial/taxes'), taxBody(['name' => 'Luxury', 'rate' => '10']))->assertCreated();

    expect(DB::table('financial_tax_rates')->where('tenant_id', $this->idA)->where('is_default', true)->pluck('name')->all())->toBe(['Luxury']);
});

it('refuses a second default at database level', function () {
    $this->actingAs($this->adminA, 'workspace')->postJson(coreHost('alpha', '/financial/taxes'), taxBody())->assertCreated();

    expect(fn () => coreInSavepoint(fn () => DB::table('financial_tax_rates')->insert([
        'id' => (string) \Illuminate\Support\Str::uuid(), 'tenant_id' => $this->idA, 'name' => 'Other', 'rate' => 5,
        'is_default' => true, 'created_at' => now(), 'updated_at' => now(),
    ])))->toThrow(\Illuminate\Database\QueryException::class);
});

it('orders compound rates after simple ones', function () {
    $u = $this->actingAs($this->adminA, 'workspace');
    $u->postJson(coreHost('alpha', '/financial/taxes'), taxBody(['name' => 'Levy', 'is_compound' => true, 'is_default' => false]))->assertCreated();
    $u->postJson(coreHost('alpha', '/financial/taxes'), taxBody(['name' => 'VAT']))->assertCreated();

    $names = collect($u->getJson(coreHost('alpha', '/financial/taxes'))->json('taxes'))->pluck('name')->all();
    expect($names)->toBe(['VAT', 'Levy']);
});

it('validates rate and name', function (array $o, string $field) {
    $this->actingAs($this->adminA, 'workspace')->postJson(coreHost('alpha', '/financial/taxes'), taxBody($o))
        ->assertStatus(422)->assertJsonPath('message', 'Validation failed')->assertJsonStructure(['errors' => [$field]]);
})->with([
    'negative rate' => [['rate' => '-1'], 'rate'],
    'text rate' => [['rate' => 'abc'], 'rate'],
    'blank name' => [['name' => ''], 'name'],
]);

it('rejects a duplicate name (case-insensitive) within a tenant but allows it in another', function () {
    $this->actingAs($this->adminA, 'workspace')->postJson(coreHost('alpha', '/financial/taxes'), taxBody())->assertCreated();
    $this->actingAs($this->adminA, 'workspace')->postJson(coreHost('alpha', '/financial/taxes'), taxBody(['name' => 'vat', 'is_default' => false]))->assertStatus(422);
    $this->actingAs($this->adminB, 'workspace')->postJson(coreHost('beta', '/financial/taxes'), taxBody())->assertCreated();
});

it('never shows another tenant\'s tax rates', function () {
    $this->actingAs($this->adminB, 'workspace')->postJson(coreHost('beta', '/financial/taxes'), taxBody())->assertCreated();

    $this->actingAs($this->adminA, 'workspace')->getJson(coreHost('alpha', '/financial/taxes'))->assertOk()->assertJsonCount(0, 'taxes');
});

it('enables a gateway only when its credentials validate, and returns GatewayConfiguredPayload', function () {
    $body = ['gateway' => 'paystack', 'api_key' => 'pk_test_1234', 'api_secret' => 'sk_test_abcd9999', 'is_enabled' => true];
    $this->actingAs($this->adminA, 'workspace')->postJson(coreHost('alpha', '/financial/payment-gateways'), $body)
        ->assertOk()->assertExactJson(['gateway' => 'paystack', 'is_enabled' => true]);
});

it('answers 422 and stores nothing when the gateway rejects the credentials', function () {
    FakeGatewayValidator::$ok = false;
    $this->actingAs($this->adminA, 'workspace')->postJson(coreHost('alpha', '/financial/payment-gateways'),
        ['gateway' => 'paystack', 'api_key' => 'k', 'api_secret' => 's', 'is_enabled' => true])
        ->assertStatus(422)->assertJsonPath('message', 'The supplied credentials could not be validated with the gateway');

    expect(DB::table('financial_gateway_configs')->count())->toBe(0);
});

it('stores credentials encrypted and never returns them', function () {
    $secret = 'sk_test_SUPERSECRET9999';
    $u = $this->actingAs($this->adminA, 'workspace');
    $u->postJson(coreHost('alpha', '/financial/payment-gateways'), ['gateway' => 'paystack', 'api_key' => 'pk_live_ABC', 'api_secret' => $secret, 'is_enabled' => true])->assertOk();

    $raw = DB::table('financial_gateway_configs')->first();
    expect($raw->api_secret)->not->toContain('SUPERSECRET')->and($raw->api_key)->not->toContain('pk_live_ABC');

    $json = $u->getJson(coreHost('alpha', '/financial/payment-gateways'))->assertOk()->getContent();
    expect($json)->not->toContain('SUPERSECRET')->and($json)->not->toContain('pk_live_ABC')->and($json)->toContain('9999');
});

it('lets two gateways be enabled at once', function () {
    $u = $this->actingAs($this->adminA, 'workspace');
    foreach (['paystack', 'paysharp'] as $g) {
        $u->postJson(coreHost('alpha', '/financial/payment-gateways'), ['gateway' => $g, 'api_key' => 'k1', 'api_secret' => 'secret-'.$g, 'is_enabled' => true])->assertOk();
    }
    expect(DB::table('financial_gateway_configs')->where('tenant_id', $this->idA)->where('is_enabled', true)->count())->toBe(2);
});

it('saves credentials without validating when not enabling, and replaces them on a second save', function () {
    FakeGatewayValidator::$ok = false;
    $u = $this->actingAs($this->adminA, 'workspace');
    $u->postJson(coreHost('alpha', '/financial/payment-gateways'), ['gateway' => 'paysharp', 'api_key' => 'k', 'api_secret' => 'old-secret', 'is_enabled' => false])
        ->assertOk()->assertJsonPath('is_enabled', false);
    $u->postJson(coreHost('alpha', '/financial/payment-gateways'), ['gateway' => 'paysharp', 'api_key' => 'k', 'api_secret' => 'new-secret', 'is_enabled' => false])->assertOk();

    expect(DB::table('financial_gateway_configs')->where('tenant_id', $this->idA)->count())->toBe(1);
});

it('rejects an unknown gateway with 422', function () {
    $this->actingAs($this->adminA, 'workspace')->postJson(coreHost('alpha', '/financial/payment-gateways'),
        ['gateway' => 'stripe', 'api_key' => 'k', 'api_secret' => 's', 'is_enabled' => true])->assertStatus(422);
});

it('fails closed for Paysharp when no test endpoint is configured', function () {
    config(['financial.gateways.paysharp.test_url' => null]);
    Http::fake();

    expect((new \Modules\Financial\Gateways\HttpGatewayCredentialValidator())->validate(Gateway::Paysharp, 'k', 's'))->toBeFalse();
    Http::assertNothingSent();
});

it('accepts credentials when the gateway answers 2xx', function () {
    config(['financial.gateways.paystack.test_url' => 'https://api.paystack.co/balance']);
    Http::fake(['api.paystack.co/*' => Http::response(['status' => true], 200)]);

    expect((new \Modules\Financial\Gateways\HttpGatewayCredentialValidator())->validate(Gateway::Paystack, 'pk', 'sk'))->toBeTrue();
});

it('rejects credentials when the gateway answers 401', function () {
    config(['financial.gateways.paystack.test_url' => 'https://api.paystack.co/balance']);
    Http::fake(['api.paystack.co/*' => Http::response(['status' => false], 401)]);

    expect((new \Modules\Financial\Gateways\HttpGatewayCredentialValidator())->validate(Gateway::Paystack, 'pk', 'sk'))->toBeFalse();
});

it('syncs permissions idempotently via the command', function () {
    $this->artisan('financial:sync-permissions')->assertSuccessful();
    $this->artisan('financial:sync-permissions')->expectsOutput('Granted 0 permission(s).')->assertSuccessful();
});
