<?php

namespace App\Tenancy;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

class TenantScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $context = app(TenantContext::class);

        if ($context->isCrossTenant()) {
            return;
        }

        $builder->where($model->qualifyColumn('tenant_id'), $context->idOrFail($model::class));
    }
}
