<?php

namespace App\Services\Scrapers;

use Carbon\CarbonInterface;

/**
 * A scraper that reads prices from another site than the store. Such prices can be old or
 * wrong, so the listing shows their date, and a very low price needs a second check.
 */
interface ReportsSourceDate
{
    /**
     * When the site last recorded a change of the product.
     */
    public function getSourceDate(): ?CarbonInterface;
}
