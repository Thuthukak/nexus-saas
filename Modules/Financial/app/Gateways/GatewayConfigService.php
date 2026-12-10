<?php

declare(strict_types=1);

namespace Modules\Financial\Gateways;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

final class GatewayConfigService
{
    public function __construct(private readonly GatewayCredentialValidator $validator)
    {
    }

    /** @return Collection<int, GatewayConfig> */
    public function all(): Collection
    {
        return GatewayConfig::query()->orderBy('gateway')->get();
    }

    public static function hint(string $secret): string
    {
        return '••••'.substr($secret, -4);
    }

    /**
     * Save credentials. Enabling requires the gateway to accept them first; saving while disabled
     * stores them untested. Throws GatewayValidationFailed (nothing is written) on a bad pair.
     */
    public function configure(Gateway $gateway, string $apiKey, string $apiSecret, bool $enable): GatewayConfig
    {
        $validated = false;
        if ($enable) {
            if (! $this->validator->validate($gateway, $apiKey, $apiSecret)) {
                throw new GatewayValidationFailed();
            }
            $validated = true;
        }

        return DB::transaction(function () use ($gateway, $apiKey, $apiSecret, $enable, $validated) {
            $config = GatewayConfig::query()->where('gateway', $gateway->value)->lockForUpdate()->first() ?? new GatewayConfig();
            $config->fill([
                'gateway' => $gateway->value,
                'api_key' => $apiKey,
                'api_secret' => $apiSecret,
                'key_hint' => self::hint($apiSecret),
                'is_enabled' => $enable,
                'validated_at' => $validated ? now() : null,
            ])->save();

            return $config;
        });
    }

    /** Gateways a customer may be offered (enabled and validated). */
    public function enabled(): Collection
    {
        return GatewayConfig::query()->where('is_enabled', true)->get();
    }
}
