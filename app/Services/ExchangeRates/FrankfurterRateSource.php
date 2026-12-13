<?php

namespace App\Services\ExchangeRates;

use App\Exceptions\ExchangeRateException;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * European Central Bank reference rates via the free Frankfurter API.
 *
 * Version 1 of the API has only the currencies that the ECB publishes. For the others,
 * such as UAH, version 2 is used, which combines the rates of several central banks.
 *
 * @see https://frankfurter.dev
 */
class FrankfurterRateSource implements RateSource
{
    public const string BASE_URL = 'https://api.frankfurter.dev/v1';

    public const string FALLBACK_BASE_URL = 'https://api.frankfurter.dev/v2';

    public function fetch(string $base, string $quote, CarbonInterface $start, CarbonInterface $end): array
    {
        $url = self::BASE_URL.'/'.$start->toDateString().'..'.$end->toDateString();
        $response = $this->request($url, ['base' => $base, 'symbols' => $quote]);

        // Version 1 answers 404 for a currency it does not publish.
        if ($response->status() === 404) {
            return $this->fetchFallback($base, $quote, $start, $end);
        }

        $this->assertSuccessful($response);

        return $this->positiveRates(collect((array) $response->json('rates', []))
            ->map(fn (mixed $values): mixed => data_get($values, $quote)));
    }

    /**
     * @return array<string, float>
     */
    protected function fetchFallback(string $base, string $quote, CarbonInterface $start, CarbonInterface $end): array
    {
        $response = $this->request(self::FALLBACK_BASE_URL.'/rates', [
            'base' => $base,
            'quotes' => $quote,
            'from' => $start->toDateString(),
            'to' => $end->toDateString(),
        ]);

        // Version 2 answers 422 for a currency it does not know.
        if (in_array($response->status(), [404, 422], true)) {
            throw new ExchangeRateException("Frankfurter does not publish rates for {$base}/{$quote}");
        }

        $this->assertSuccessful($response);

        return $this->positiveRates(collect((array) $response->json())->pluck('rate', 'date'));
    }

    /**
     * @param  array<string, string>  $query
     */
    protected function request(string $url, array $query): Response
    {
        try {
            return Http::timeout(20)->acceptJson()->get($url, $query);
        } catch (Throwable $e) {
            throw new ExchangeRateException("Frankfurter request failed: {$e->getMessage()}", previous: $e);
        }
    }

    protected function assertSuccessful(Response $response): void
    {
        if ($response->failed()) {
            throw new ExchangeRateException("Frankfurter returned HTTP {$response->status()}");
        }
    }

    /**
     * @param  Collection<array-key, mixed>  $rates  rates keyed by date
     * @return array<string, float>
     */
    protected function positiveRates(Collection $rates): array
    {
        return $rates
            ->filter(fn (mixed $rate): bool => is_numeric($rate) && $rate > 0)
            ->map(fn (mixed $rate): float => (float) $rate)
            ->sortKeys()
            ->all();
    }
}
