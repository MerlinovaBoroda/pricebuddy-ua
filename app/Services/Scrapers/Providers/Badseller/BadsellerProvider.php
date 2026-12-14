<?php

namespace App\Services\Scrapers\Providers\Badseller;

use App\Services\Scrapers\Providers\ProductApiProvider;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Jez500\WebScraperForLaravel\WebScraperInterface;

/**
 * Rozetka refuses automated requests. BADSELLER (https://badseller.net) is a public price
 * history site with a page for each Rozetka product, under the same product number. This
 * provider reads that page and never sends a request to Rozetka.
 */
class BadsellerProvider extends ProductApiProvider
{
    public const string KEY = 'badseller';

    public const string BASE_URL = 'https://badseller.net';

    public const string DOMAIN = 'rozetka.com.ua';

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'Rozetka (BADSELLER)';
    }

    public function description(): string
    {
        return __('Reads the price and stock of Rozetka products from the price history site :url, because Rozetka blocks automated requests. Free, without a key.', ['url' => self::BASE_URL]);
    }

    public function settingsFields(): array
    {
        return [];
    }

    public function secretFields(): array
    {
        return [];
    }

    public function isConfigured(): bool
    {
        return true;
    }

    public function isBilled(): bool
    {
        return false;
    }

    /**
     * The product number in a Rozetka link, eg 620419886 in ".../p620419886/".
     */
    public static function productNumber(string $url): ?string
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        if ($host !== self::DOMAIN && ! str_ends_with($host, '.'.self::DOMAIN)) {
            return null;
        }

        return preg_match('~/p(\d+)(?:/|$)~', (string) parse_url($url, PHP_URL_PATH), $match) === 1 ? $match[1] : null;
    }

    public function requestFor(string $url): ?array
    {
        $number = self::productNumber($url);

        return $number === null ? null : ['method' => 'GET', 'endpoint' => '/products/'.$number];
    }

    public function request(): PendingRequest
    {
        return Http::baseUrl(self::BASE_URL)->withUserAgent('Mozilla/5.0 (compatible; PriceBuddy)');
    }

    public function fieldMap(): array
    {
        return [
            'title' => 'title',
            'price' => 'price',
            'currency' => 'currency',
            'availability' => 'out_of_stock',
            'image' => 'image',
        ];
    }

    public function unsupportedUrlMessage(): string
    {
        return __('This is not a link to a Rozetka product. The link must contain the product number, as in /p620419886/.');
    }

    public function errorMessage(Response $response, ?string $detail): string
    {
        return $response->status() === 404
            ? __('BADSELLER has no page for this Rozetka product, so its price cannot be tracked.')
            : __(':provider API error (:status)', ['provider' => $this->label(), 'status' => $response->status()]);
    }

    public function makeScraper(): WebScraperInterface
    {
        return new BadsellerScraper($this);
    }
}
