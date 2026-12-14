<?php

namespace App\Services\OtherStores;

use App\Models\Store;
use App\Services\Scrapers\PublicUrlGuard;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use RuntimeException;
use Throwable;

/**
 * Downloads the product lists that stores publish and finds links in them. A list can
 * have millions of links, so it is a compressed file that is read line by line, not a
 * database table.
 */
class ProductLists
{
    /** Words in a link that mean another kind of item. The page name is checked later. */
    protected const string SKIPPED_LINKS = '~(?:^|[-_/])(?:chehol|chohol|choxol|chokhol|chekhol|chehl|chohl|nakladka|bamper|plivk|plenk|stekl|sklo|case|cover|strap|reminets|remeshok|b-u|demo|discount|refurbished|utsin|ucen|vitrin)~';

    protected const string USER_AGENT = 'Mozilla/5.0 (compatible; PriceBuddy product lists)';

    public static function new(): self
    {
        return resolve(static::class);
    }

    /**
     * The configured list domain of a store, or null when the store has no list.
     */
    public function domainFor(Store $store): ?string
    {
        foreach (array_keys((array) config('product_lists.stores')) as $domain) {
            if ($store->hasDomain($domain)) {
                return $domain;
            }
        }

        return null;
    }

    public function isFresh(string $domain): bool
    {
        $path = $this->path($domain);

        return File::exists($path)
            && File::lastModified($path) > now()->subDays((int) config('product_lists.max_age_days'))->getTimestamp();
    }

    public function exists(string $domain): bool
    {
        return File::exists($this->path($domain));
    }

    /**
     * Download the list of a store. The old list stays in use when the download fails.
     *
     * @return int The number of links.
     */
    public function refresh(string $domain): int
    {
        $config = (array) config('product_lists.stores')[$domain];
        $files = array_values(array_filter($this->links($this->download($config['index'])), fn (string $url): bool => (bool) preg_match($config['files'], $url)));

        if ($files === []) {
            throw new RuntimeException("The product list of $domain has no files.");
        }

        File::ensureDirectoryExists(dirname($this->path($domain)));
        $temporary = $this->path($domain).'.tmp';
        $handle = gzopen($temporary, 'wb6');

        if ($handle === false) {
            throw new RuntimeException("Cannot write $temporary.");
        }

        $count = 0;

        try {
            foreach ($files as $file) {
                Sleep::for((int) config('product_lists.pause_seconds'))->seconds();

                foreach ($this->links($this->download($file)) as $url) {
                    if (preg_match($config['links'], $url)) {
                        gzwrite($handle, $url."\n");
                        $count++;
                    }
                }
            }
        } catch (Throwable $e) {
            gzclose($handle);
            File::delete($temporary);

            throw $e;
        }

        gzclose($handle);

        if ($count === 0) {
            File::delete($temporary);

            throw new RuntimeException("The product list of $domain has no product links.");
        }

        File::move($temporary, $this->path($domain));

        return $count;
    }

    /**
     * Links whose text can mean the product, the closest first.
     *
     * @return array<int, string>
     */
    public function find(string $domain, ProductName $name, int $limit = 3): array
    {
        $searches = $this->searches($name);
        $handle = $searches === [] || ! $this->exists($domain) ? false : gzopen($this->path($domain), 'rb');

        if ($handle === false) {
            return [];
        }

        $details = array_map($this->squash(...), [...$name->colours, ...array_map(fn (float $size): string => (string) $size, $name->sizes['storage'] ?? [])]);
        // "iPhone 17 Pro" is another model when "iPhone 17" is tracked.
        $ownWords = preg_split('/[^a-z0-9]+/', strtolower($name->name)) ?: [];
        $found = [];

        while (($line = gzgets($handle)) !== false) {
            $link = strtolower(basename((string) parse_url($url = trim($line), PHP_URL_PATH)));
            $text = $this->squash($link);

            foreach ($searches as $rank => $needles) {
                foreach ($needles as $needle) {
                    if (! str_contains($text, $needle)) {
                        continue 2;
                    }
                }

                if (! $name->isAccessory && ! $name->isUsed && preg_match(self::SKIPPED_LINKS, $link)) {
                    break;
                }

                if (array_diff(array_intersect(preg_split('/[^a-z0-9]+/', $link) ?: [], ProductName::MODEL_WORDS), $ownWords) !== []
                    || $this->hasOtherDetails($link, $text, $name)) {
                    break;
                }

                // A code beats a name. Then the link with the most known details and the
                // least other text comes first.
                $known = count(array_filter($details, fn (string $detail): bool => str_contains($text, $detail)));
                $found[$url] = $rank * 100000 - $known * 1000 + strlen($link);

                break;
            }
        }

        gzclose($handle);
        asort($found);

        $replace = config('product_lists.stores')[$domain]['replace'] ?? null;

        return array_map(
            fn (string $url): string => $replace ? str_replace($replace[0], $replace[1], $url) : $url,
            array_slice(array_keys($found), 0, $limit),
        );
    }

    /**
     * Whether a link names only other colours or another memory size than the product. A
     * full model code decides this better than the words, so its link is never skipped.
     */
    protected function hasOtherDetails(string $link, string $text, ProductName $name): bool
    {
        foreach ($name->codes as $code) {
            if (strlen($code) >= ProductName::FULL_CODE_LENGTH && str_contains($text, $code)) {
                return false;
            }
        }

        $storage = ($name->sizes['storage'] ?? []) === [] ? null : (int) max($name->sizes['storage']);

        // Links glue the memory and the storage together, as in "8256gb".
        if ($storage !== null && preg_match('/(?:(64|128|256|512)\s*gb|([1248])tb)(?![a-z0-9])/', $link, $match)
            && $storage !== (isset($match[2]) ? (int) $match[2] * 1024 : (int) $match[1])) {
            return true;
        }

        $colours = (new ProductName(str_replace(['-', '_'], ' ', $link)))->colours;

        return $name->colours !== [] && $colours !== [] && array_intersect($name->colours, $colours) === [];
    }

    /**
     * Groups of texts that a link must contain: each model code, then all name words.
     *
     * @return array<int, array<int, string>>
     */
    protected function searches(ProductName $name): array
    {
        $searches = [];

        foreach ($name->codes as $code) {
            $searches[] = [$code];
        }

        // One word, or words without a number, match far too many links.
        if (count($name->words) >= 2 && preg_match('/\d/', implode('', $name->words))) {
            $searches[] = $name->words;
        }

        return $searches;
    }

    protected function squash(string $text): string
    {
        return (string) preg_replace('/[^a-z0-9]+/', '', strtolower($text));
    }

    protected function path(string $domain): string
    {
        return storage_path('app/product-lists/'.$domain.'.txt.gz');
    }

    protected function download(string $url): string
    {
        $guard = app(PublicUrlGuard::class);

        $body = Http::withUserAgent(self::USER_AGENT)
            ->withOptions($guard->pinnedRequestOptions($url, $guard->assertPublic($url)))
            ->timeout(120)
            ->retry(2, 5000)
            ->get($url)
            ->throw()
            ->body();

        if (str_starts_with($body, "\x1f\x8b")) {
            $body = (string) gzdecode($body);
        }

        return $body;
    }

    /**
     * @return array<int, string>
     */
    protected function links(string $xml): array
    {
        preg_match_all('~<loc>\s*(?:<!\[CDATA\[)?\s*([^<\]\s]+)~', $xml, $matches);

        return array_map(fn (string $url): string => html_entity_decode($url, ENT_QUOTES | ENT_XML1), $matches[1]);
    }
}
