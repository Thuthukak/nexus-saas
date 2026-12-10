<?php

declare(strict_types=1);

namespace Modules\Financial\Gateways;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Credentials are encrypted at rest (APP_KEY) and hidden from every serialisation. */
final class GatewayConfig extends Model
{
    use BelongsToTenant, HasUuids;

    protected $table = 'financial_gateway_configs';

    protected $fillable = ['gateway', 'api_key', 'api_secret', 'key_hint', 'is_enabled', 'validated_at'];

    protected $hidden = ['api_key', 'api_secret'];

    protected $casts = [
        'api_key' => 'encrypted',
        'api_secret' => 'encrypted',
        'is_enabled' => 'boolean',
        'validated_at' => 'datetime',
    ];
}
