<?php

namespace Modules\TaxModule\Services;

use App\Services\BaseService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;
use Modules\TaxModule\Entities\Tax;

class TaxService extends BaseService
{
    public function getList(array $filters = [], array $paginate = []): LengthAwarePaginator
    {
        return Tax::query()->where('is_active', 1)->latest()
            ->paginate($this->pageSize($paginate), ['*'], 'page', $this->pageNumber($paginate));
    }

    public function getActiveRates(array $taxIds): Collection
    {
        return Tax::query()->whereIn('id', $taxIds)->where('is_active', 1)->get(['id', 'name', 'tax_rate']);
    }

    public function getByIds(array $ids): Collection
    {
        if ($ids === []) {
            return new Collection;
        }

        // Existing product tax relations may refer to inactive/non-default rates.
        // Resolve the stored IDs faithfully; availability belongs to setup selection.
        return Tax::query()->whereIn('id', $ids)->get(['id', 'name', 'tax_rate'])->keyBy('id');
    }
}
