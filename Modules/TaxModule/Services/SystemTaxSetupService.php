<?php

namespace Modules\TaxModule\Services;

use App\Services\BaseService;
use Modules\TaxModule\Entities\SystemTaxSetup;
use Modules\TaxModule\Entities\Tax;

class SystemTaxSetupService extends BaseService
{
    public function findDefault(): ?SystemTaxSetup
    {
        return SystemTaxSetup::query()->where('is_active', 1)->where('is_default', 1)->first();
    }

    public function findActiveByTaxPayer(string $taxPayer): ?SystemTaxSetup
    {
        return SystemTaxSetup::query()->where('tax_payer', $taxPayer)->where('is_active', 1)->first();
    }

    public function findActiveByTaxPayerWithData(string $taxPayer, ?string $countryCode = null): ?SystemTaxSetup
    {
        return SystemTaxSetup::query()
            ->with('additionalData')
            ->when($countryCode, fn ($query) => $query->where('country_code', $countryCode))
            ->where('tax_payer', $taxPayer)
            ->where('is_active', 1)
            ->first();
    }

    public function getTaxSystemType(bool $getTaxVatList = true, string $taxPayer = 'vendor'): array
    {
        $result = ['productWiseTax' => false, 'categoryWiseTax' => false, 'taxVats' => []];

        if (! $this->isTaxModulePublished()) {
            return $result;
        }

        $setup = SystemTaxSetup::query()
            ->where('is_active', 1)
            ->where('tax_payer', $taxPayer)
            ->where('is_default', 1)
            ->first();

        if (! $setup || $setup->is_included == 1) {
            return $result;
        }

        if ($getTaxVatList) {
            $result['taxVats'] = Tax::query()
                ->where('is_active', 1)
                ->where('is_default', 1)
                ->get(['id', 'name', 'tax_rate']);
        }

        $result['productWiseTax'] = $setup->tax_type === 'product_wise';
        $result['categoryWiseTax'] = $setup->tax_type === 'category_wise';

        return $result;
    }

    public function findProductWiseDefault(): ?SystemTaxSetup
    {
        // Match the existing product-write contract: select the active default first,
        // then check its type. Do not select a different setup or change payer rules here.
        $setup = $this->findDefault();

        return $setup?->tax_type === 'product_wise' ? $setup : null;
    }

    protected function isTaxModulePublished(): bool
    {
        return (bool) addon_published_status('TaxModule');
    }
}
