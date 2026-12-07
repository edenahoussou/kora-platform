<?php

namespace App\Modules\DynamicPricing\Services;

use App\Modules\DynamicPricing\Models\PricingRule;
use App\Modules\DynamicPricing\Models\PricingSetting;
use Closure;
use Illuminate\Database\Eloquent\Collection;

final class PricingSearchContext
{
    /** @var array<int, Collection<int, PricingRule>> */
    private array $rulesByLine = [];

    private bool $settingsLoaded = false;

    private ?PricingSetting $settings = null;

    /**
     * @param  Closure(): Collection<int, PricingRule>  $load
     * @return Collection<int, PricingRule>
     */
    public function rulesForLine(int $lineId, Closure $load): Collection
    {
        return $this->rulesByLine[$lineId] ??= $load();
    }

    public function settings(): ?PricingSetting
    {
        if (! $this->settingsLoaded) {
            $this->settings = PricingSetting::current();
            $this->settingsLoaded = true;
        }

        return $this->settings;
    }
}
