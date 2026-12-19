<?php

namespace App\Services\ArchivePrices;

/**
 * What one import of old prices did.
 */
class ArchiveImportResult
{
    /** The archive answered "too many requests". */
    public const string STOP_RATE_LIMITED = 'rate_limited';

    /** Several copies in a row could not be read. */
    public const string STOP_UNREACHABLE = 'unreachable';

    /** BADSELLER did not give the history of a Rozetka product. */
    public const string STOP_BADSELLER = 'badseller';

    public int $saved = 0;

    /** Readings outside the price range or far from the usual price. */
    public int $rejected = 0;

    public int $copiesWithoutPrice = 0;

    /** Listings without a check of their own, so with nothing to compare with. */
    public int $skippedListings = 0;

    public ?string $stopReason = null;

    public function add(self $other): self
    {
        $this->saved += $other->saved;
        $this->rejected += $other->rejected;
        $this->copiesWithoutPrice += $other->copiesWithoutPrice;
        $this->skippedListings += $other->skippedListings;
        $this->stopReason ??= $other->stopReason;

        return $this;
    }

    /**
     * @return array{saved: int, rejected: int, copies_without_price: int, skipped_listings: int, stop_reason: ?string}
     */
    public function toArray(): array
    {
        return [
            'saved' => $this->saved,
            'rejected' => $this->rejected,
            'copies_without_price' => $this->copiesWithoutPrice,
            'skipped_listings' => $this->skippedListings,
            'stop_reason' => $this->stopReason,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $result = new self;
        $result->saved = (int) ($data['saved'] ?? 0);
        $result->rejected = (int) ($data['rejected'] ?? 0);
        $result->copiesWithoutPrice = (int) ($data['copies_without_price'] ?? 0);
        $result->skippedListings = (int) ($data['skipped_listings'] ?? 0);
        $result->stopReason = $data['stop_reason'] ?? null;

        return $result;
    }
}
