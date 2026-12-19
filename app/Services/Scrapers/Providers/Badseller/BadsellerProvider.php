<?php

namespace App\Services\Scrapers\Providers\Badseller;

use App\Services\Scrapers\Providers\ProductApiProvider;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Jez500\WebScraperForLaravel\WebScraperInterface;

/**
 * Rozetka refuses automated requests. BADSELLER (https://badseller.net) is a public price
 * history site that has Rozetka products under the same product number. This provider
 * reads the site's own API, with the owner's permission, and never sends a request to
 * Rozetka. It also reads the site's alcohol cards, which compare the prices of shops.
 */
class BadsellerProvider extends ProductApiProvider
{
    public const string KEY = 'badseller';

    public const string BASE_URL = 'https://badseller.net';

    public const string DOMAIN = 'rozetka.com.ua';

    public const string CARD_DOMAIN = 'badseller.net';

    public const string PRODUCT_ENDPOINT = '/api/products/';

    public const string CARD_ENDPOINT = '/api/alcohol-product/';

    /** The owner of BADSELLER asked for a name that shows whose requests these are. */
    public const string USER_AGENT = 'PriceBuddy-ua (self-hosted price tracker; Rozetka prices via BADSELLER)';

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'BADSELLER';
    }

    public function description(): string
    {
        return __('Reads the price and stock of Rozetka products from the price history site :url, because Rozetka blocks automated requests. Also reads its alcohol cards with the prices of several shops. Free, without a key.', ['url' => self::BASE_URL]);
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

    /**
     * The card number in a link to an alcohol card, eg 3 in ".../alcohol/3-viski-...".
     * The API gives prices for Kyiv, so a link for another city is not accepted.
     */
    public static function cardNumber(string $url): ?string
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        if ($host !== self::CARD_DOMAIN && $host !== 'www.'.self::CARD_DOMAIN) {
            return null;
        }

        return preg_match('~^/(?:kyiv/)?alcohol/(\d+)(?:-|/|$)~', (string) parse_url($url, PHP_URL_PATH), $match) === 1 ? $match[1] : null;
    }

    public function requestFor(string $url): ?array
    {
        $number = self::productNumber($url);
        $card = self::cardNumber($url);

        return match (true) {
            $number !== null => ['method' => 'GET', 'endpoint' => self::PRODUCT_ENDPOINT.$number],
            $card !== null => ['method' => 'GET', 'endpoint' => self::CARD_ENDPOINT.$card],
            default => null,
        };
    }

    public function request(): PendingRequest
    {
        return Http::baseUrl(self::BASE_URL)->withUserAgent(self::USER_AGENT);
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
        return __('This is not a link to a Rozetka product or a BADSELLER alcohol card. A Rozetka link must contain the product number, as in /p620419886/, and a card link looks like badseller.net/alcohol/3-name.');
    }

    public function errorMessage(Response $response, ?string $detail): string
    {
        return $response->status() === 404
            ? __('BADSELLER does not have this Rozetka product, so its price cannot be tracked. For alcohol, add the link of its card on badseller.net/alcohol instead.')
            : __(':provider API error (:status)', ['provider' => $this->label(), 'status' => $response->status()]);
    }

    public function makeScraper(): WebScraperInterface
    {
        return new BadsellerScraper($this);
    }
}
