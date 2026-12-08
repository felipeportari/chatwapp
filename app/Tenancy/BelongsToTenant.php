<?php

namespace App\Tenancy;

use App\Models\Tenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Required on every business model (enforced by an architecture test).
 *
 * - Global scope filters by the current tenant (or throws without one).
 * - tenant_id is filled on create from the current context.
 * - A record can never be created for, or moved to, another tenant.
 *
 * @mixin Model
 */
trait BelongsToTenant
{
    public static function bootBelongsToTenant(): void
    {
        static::addGlobalScope(new TenantScope);

        static::creating(function (Model $model): void {
            $context = app(TenantContext::class);

            if ($context->isCrossTenant()) {
                if (blank($model->getAttribute('tenant_id'))) {
                    throw new TenantMismatchException('Cross-tenant creation requires an explicit tenant_id on ['.$model::class.'].');
                }

                return;
            }

            $current = $context->idOrFail($model::class);

            if (blank($model->getAttribute('tenant_id'))) {
                $model->setAttribute('tenant_id', $current);
            } elseif ((int) $model->getAttribute('tenant_id') !== $current) {
                throw new TenantMismatchException('Cannot create ['.$model::class.'] for another tenant.');
            }
        });

        static::updating(function (Model $model): void {
            if ($model->isDirty('tenant_id')) {
                throw new TenantMismatchException('tenant_id is immutable on ['.$model::class.'].');
            }
        });
    }

    /**
     * @return BelongsTo<Tenant, $this>
     */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
