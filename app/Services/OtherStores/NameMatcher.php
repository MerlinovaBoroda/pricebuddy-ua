<?php

namespace App\Services\OtherStores;

use App\Enums\ListingMatch;

/**
 * Decides if a name in another store means the tracked product. When in doubt it answers
 * Partial, so that the user decides.
 */
class NameMatcher
{
    /** A region or colour suffix that stores leave out, eg "R630NZWA" and "R630NZWASEK". */
    protected const int MAX_CODE_SUFFIX = 3;

    public static function match(string $tracked, string $found): ListingMatch
    {
        $tracked = new ProductName($tracked);
        $found = new ProductName($found);

        if ($tracked->isUsed !== $found->isUsed || $tracked->isAccessory !== $found->isAccessory) {
            return ListingMatch::Different;
        }

        $sharedLength = strlen((string) collect(array_intersect($tracked->codes, $found->codes))->sortByDesc(fn (string $code): int => strlen($code))->first());
        $hasFullCode = $sharedLength >= ProductName::FULL_CODE_LENGTH;
        // The full code says the colour. Stores give one colour several names, such as
        // "Black" and "Charcoal".
        $details = self::compareDetails($tracked, $found, withColours: ! $hasFullCode);

        if ($details === ListingMatch::Different) {
            return ListingMatch::Different;
        }

        $isExact = $details === ListingMatch::Exact && $tracked->isBundle === $found->isBundle;

        if ($hasFullCode) {
            // The code also says the memory, so a name can leave it out.
            return $tracked->isBundle === $found->isBundle ? ListingMatch::Exact : ListingMatch::Partial;
        }

        if ($sharedLength > 0) {
            return $isExact ? ListingMatch::Exact : ListingMatch::Partial;
        }

        if (self::hasOtherCodeOfTheSameKind($tracked, $found)) {
            return ListingMatch::Different;
        }

        $names = self::compareWords($tracked, $found);
        $sameWithSuffix = self::hasCodeWithSuffix($tracked, $found);

        if ($names === ListingMatch::Different) {
            return $sameWithSuffix ? ListingMatch::Partial : ListingMatch::Different;
        }

        // Both names have a code, but not the same one. It can be a part number on one
        // side and a model number on the other, so the user decides.
        $codesDiffer = $tracked->codes !== [] && $found->codes !== [] && ! $sameWithSuffix;

        return $names === ListingMatch::Exact && $isExact && ! $codesDiffer
            ? ListingMatch::Exact
            : ListingMatch::Partial;
    }

    /**
     * Whether both names have a code of the same maker and form, but not the same one, eg
     * "910-005823" and "910-005854". A difference only in Samsung's region does not count.
     */
    protected static function hasOtherCodeOfTheSameKind(ProductName $tracked, ProductName $found): bool
    {
        $form = fn (string $code): string => (string) preg_replace(['/[a-z]/', '/\d/'], ['a', '0'], $code);
        $withoutRegion = fn (string $code): string => (string) preg_replace('/^([a-z]\d{3}[a-z0-9]{4,5})[a-z]{3}$/', '$1', $code);

        foreach ($tracked->codes as $left) {
            foreach ($found->codes as $right) {
                if ($form($left) === $form($right)
                    && substr($left, 0, 3) === substr($right, 0, 3)
                    && $withoutRegion($left) !== $withoutRegion($right)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether one name has a code of the other with a few more letters at its end, such
     * as a region. Such a code alone does not prove that it is the same product.
     */
    protected static function hasCodeWithSuffix(ProductName $tracked, ProductName $found): bool
    {
        foreach ($tracked->codes as $left) {
            foreach ($found->codes as $right) {
                [$short, $long] = strlen($left) <= strlen($right) ? [$left, $right] : [$right, $left];

                if (strlen($short) >= 5 && str_starts_with($long, $short) && preg_match('/^[a-z]{1,'.self::MAX_CODE_SUFFIX.'}$/', substr($long, strlen($short)))) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Compare sizes and colours. A detail that only one name has is Partial.
     */
    protected static function compareDetails(ProductName $tracked, ProductName $found, bool $withColours = true): ListingMatch
    {
        $result = ListingMatch::Exact;

        foreach (array_unique([...array_keys($tracked->sizes), ...array_keys($found->sizes)]) as $dimension) {
            $left = $tracked->sizes[$dimension] ?? [];
            $right = $found->sizes[$dimension] ?? [];

            if ($left === $right) {
                continue;
            }

            // Only the largest value counts for storage: some stores leave out the memory.
            if ($left !== [] && $right !== []
                && ($dimension === 'storage' ? max($left) !== max($right) : array_intersect($left, $right) === [])) {
                return ListingMatch::Different;
            }

            // These describe a screen, so a store that leaves them out means the same product.
            if (! in_array($dimension, ['screen', 'frequency'], true)) {
                $result = ListingMatch::Partial;
            }
        }

        if (! $withColours || $tracked->colours === $found->colours) {
            return $result;
        }

        if ($tracked->colours !== [] && $found->colours !== [] && array_intersect($tracked->colours, $found->colours) === []) {
            return ListingMatch::Different;
        }

        return ListingMatch::Partial;
    }

    protected static function compareWords(ProductName $tracked, ProductName $found): ListingMatch
    {
        // Names without Latin words, such as food, are compared by their own words.
        [$left, $right] = $tracked->words === [] && $found->words === []
            ? [$tracked->localWords, $found->localWords]
            : [$tracked->words, $found->words];

        $missing = array_diff($left, $right);
        $extra = array_diff($right, $left);

        if ($left === [] || $right === [] || ($missing !== [] && $extra !== [])) {
            return ListingMatch::Different;
        }

        foreach ([...$missing, ...$extra] as $word) {
            // "Pro" or "15" in only one name means another model. A year does not.
            if (in_array($word, ProductName::MODEL_WORDS, true)
                || (preg_match('/\d/', $word) && ! preg_match('/^20[12]\d$/', $word))) {
                return ListingMatch::Different;
            }
        }

        if (min(count($left), count($right)) < 2) {
            return ListingMatch::Different;
        }

        $sameLocalWords = array_diff($tracked->localWords, $found->localWords) === []
            && array_diff($found->localWords, $tracked->localWords) === [];

        // Specifications in one name only prove nothing, and other ones mean another model.
        $sameSpecs = array_diff($tracked->specs, $found->specs) === [] && array_diff($found->specs, $tracked->specs) === [];

        if (! $sameSpecs && $tracked->specs !== [] && $found->specs !== []) {
            return ListingMatch::Different;
        }

        return $missing === [] && $extra === [] && $sameLocalWords && $sameSpecs ? ListingMatch::Exact : ListingMatch::Partial;
    }
}
