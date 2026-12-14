<?php

namespace App\Services\OtherStores;

/**
 * The parts of a product name that decide if two names mean the same product. Stores
 * write names in Ukrainian or Russian around Latin brand and model names, so the Latin
 * words, the model codes, and sizes and colours in a common form are compared.
 */
class ProductName
{
    /** Shortest model code that can identify a product alone, without separators. */
    public const int MIN_CODE_LENGTH = 6;

    /** Codes this long name one configuration, with its colour and memory. */
    public const int FULL_CODE_LENGTH = 10;

    /**
     * Parts inside a product, such as a processor or a video card. Many products share
     * them, so they are compared as words and never identify a product alone.
     */
    protected const string COMPONENT_CODE = '/^(?:(?:core|ultra)?i?[3579]?\d{4,5}(?:h|hx|hs|u|p|f|k|kf|ks|g\d|x|xt|x3d)|(?:core)?i[3579]\d{3,5}[a-z]{0,2}|(?:geforce)?(?:rtx|gtx|rx|arc)[a-z]?\d{3,4}[a-z]{0,5}|ryzen\w*|l?p?ddr\d\w*|usb\w*|hdmi\w*|wifi\w*|ip\d{2}\w?|\d+x\d+(?:x\d+)?)$/';

    /** Words that say nothing about which product it is. */
    protected const array IGNORED = ['5g', '4g', 'lte', 'nfc', 'wifi', 'wi', 'fi', 'bluetooth', 'bt', 'esim', 'sim', 'dual', 'ds', 'duos', 'ua', 'ucrf', 'eu', 'global', 'new', 'the', 'and', 'with', 'of', 'gb', 'tb', 'ml', 'kg', 'mm', 'cm'];

    /** Words that make a different model when only one name has them. */
    public const array MODEL_WORDS = ['pro', 'max', 'plus', 'ultra', 'mini', 'lite', 'air', 'se', 'fe', 'neo', 'note', 'fold', 'flip', 'slim', 'promax', 'edge', 'super', 'ti', 'xt', 'duo'];

    /** Colour words in the stores' languages, with one name for each colour. */
    protected const array COLOURS = [
        'black' => 'black|чорн\p{L}*|черн\p{L}*|чёрн\p{L}*|obsidian|midnight',
        'white' => 'white|біл(?:ий|а|е|і)|бел(?:ый|ая|ое|ые)',
        'grey' => 'gr[ae]y|graphite|сір(?:ий|а|е|і)|сер(?:ый|ая|ое|ые)|графіт\p{L}*|графит\p{L}*',
        'silver' => 'silver|сріб\p{L}*|серебр\p{L}*',
        'blue' => 'blue|navy|син(?:ій|я|є|і|ий|яя|ее|ие)|блакитн\p{L}*|голуб\p{L}*',
        'red' => 'red|червон\p{L}*|красн\p{L}*',
        'green' => 'green|gr[ae]ygreen|mint|м.?ятн\p{L}*|мятн\p{L}*|зелен\p{L}*|зелён\p{L}*',
        'yellow' => 'yellow|жовт\p{L}*|желт\p{L}*|жёлт\p{L}*',
        'pink' => 'pink|rose|рожев\p{L}*|розов\p{L}*',
        'purple' => 'purple|violet|lavender|lilac|бузк\p{L}*|сирен\p{L}*|фіолет\p{L}*|фиолет\p{L}*|лаванд\p{L}*',
        'orange' => 'orange|помаранч\p{L}*|оранж\p{L}*',
        'gold' => 'gold|золот\p{L}*',
        'beige' => 'beige|cream|sand|sandstone|пісочн\p{L}*|песочн\p{L}*|беж\p{L}*|кремов\p{L}*',
        'brown' => 'brown|коричн\p{L}*',
        'charcoal' => 'charcoal',
        'titanium' => 'titanium|титан\p{L}*',
        'turquoise' => 'turquoise|бірюз\p{L}*|бирюз\p{L}*',
    ];

    protected const string CONDITION = '/(?<!\p{L})(?:б\s*[\/\\\\.]\s*[ву]|бв|бу|вживан\p{L}*|уцін\p{L}*|уцен\p{L}*|демо|demo|вітрин\p{L}*|витрин\p{L}*|refurbished|refb|renewed|used|відновлен\p{L}*|восстановлен\p{L}*|open\s*box|outlet|discount|пошкоджен\p{L}*|поврежд\p{L}*)(?!\p{L})/iu';

    protected const string ACCESSORY = '/(?<!\p{L})(?:чохол\p{L}*|чохл\p{L}*|чехол\p{L}*|чехл\p{L}*|накладк\p{L}*|бампер\p{L}*|плівк\p{L}*|пленк\p{L}*|плёнк\p{L}*|скло|стекло|ремін\p{L}*|ремеш\p{L}*|амбушюр\p{L}*|кріплення|крепление|тримач\p{L}*|держатель|пульт\p{L}*|case|cover|strap|protector|tempered|ear\s*pads?)(?!\p{L})|(?<!\p{L})для\s+[a-z]/iu';

    /** A set holds more than the product alone. */
    protected const string BUNDLE = '/(?<!\p{L})(?:комплект\p{L}*|набір|набор|bundle|у подарунок|в подарок)(?!\p{L})|\s\+\s/iu';

    protected const array UNITS = [
        // Dimension => [unit regex => factor to the base unit].
        'storage' => ['(?:tb|тб)' => 1024, '(?:gb|гб)' => 1],
        'volume' => ['(?:ml|мл)' => 1, '(?:l|л)' => 1000],
        'weight' => ['(?:kg|кг)' => 1000, '(?:g|г|гр)' => 1],
        'pieces' => ['(?:шт|pcs|таб|капс\p{L}*)' => 1],
        'length' => ['(?:mm|мм)' => 1, '(?:cm|см)' => 10, '(?:m|м)' => 1000],
        'screen' => ['(?:"|″|\'\'|дюйм\p{L}*|inch)' => 1],
        'frequency' => ['(?:hz|гц)' => 1],
    ];

    public readonly string $name;

    /** @var array<int, string> Model codes without separators, eg "fa506ncghn342", without Samsung's "sm". */
    public readonly array $codes;

    /** @var array<int, string> Latin words and numbers that are no code, size or colour. */
    public readonly array $words;

    /** @var array<int, string> The same for the specifications after " / ", eg "/ 8000 DPI / RTX4060". */
    public readonly array $specs;

    /** @var array<int, string> Cyrillic words that are no size or colour, without the kind of product before a Latin name. */
    public readonly array $localWords;

    /** @var array<int, string> */
    public readonly array $colours;

    /** @var array<string, array<int, float>> Sizes in base units, by dimension. */
    public readonly array $sizes;

    public readonly bool $isUsed;

    public readonly bool $isAccessory;

    public readonly bool $isBundle;

    public function __construct(string $name)
    {
        $this->name = $name;
        $text = mb_strtolower(html_entity_decode($name, ENT_QUOTES | ENT_HTML5));

        $this->isUsed = (bool) preg_match(self::CONDITION, $text);
        // A case after a plus comes with the product.
        $this->isAccessory = (bool) preg_match(self::ACCESSORY, explode(' + ', $text)[0]);
        $this->isBundle = (bool) preg_match(self::BUNDLE, $text);

        // "5G" is a network here, not a weight.
        $text = (string) preg_replace('/(?<![a-z0-9])[2-5]g(?![a-z0-9])/', ' ', $text);

        // "Смартфон Apple iPhone": one store writes the kind of product, another does not.
        $nameOnly = (string) preg_replace('/^[^a-z]*(?=[a-z])/u', '', $text);

        [$text, $this->sizes] = self::takeSizes($text);
        [$text, $this->colours] = self::takeColours($text);
        [$text, $this->codes] = self::takeCodes($text);

        [$head, $tail] = [...explode(' / ', $text, 2), ''];
        $this->words = self::latinWords($head);
        $this->specs = self::latinWords($tail);

        $localText = $this->words === [] ? $text : self::takeColours(self::takeSizes($nameOnly)[0])[0];
        preg_match_all('/[\p{Cyrillic}’\']{3,}/u', $localText, $local);
        $this->localWords = array_values(array_unique($local[0]));
    }

    /**
     * @return array<int, string>
     */
    protected static function latinWords(string $text): array
    {
        preg_match_all('/[a-z0-9]+/', $text, $latin);

        return array_values(array_unique(array_filter(
            self::joinSeries($latin[0]),
            fn (string $word): bool => ! in_array($word, self::IGNORED, true) && (strlen($word) > 1 || ctype_digit($word)),
        )));
    }

    /**
     * Join a short name and its number, as stores write both "Buds 4" and "Buds4".
     *
     * @param  array<int, string>  $words
     * @return array<int, string>
     */
    protected static function joinSeries(array $words): array
    {
        $joined = [];

        foreach ($words as $word) {
            $last = array_key_last($joined);

            if ($last !== null && preg_match('/^\d{1,2}$/', $word) && preg_match('/^[a-z]+$/', $joined[$last])) {
                $joined[$last] .= $word;
            } else {
                $joined[] = $word;
            }
        }

        return $joined;
    }

    /**
     * @return array{0: string, 1: array<string, array<int, float>>} The text without its sizes, and the sizes.
     */
    protected static function takeSizes(string $text): array
    {
        $sizes = [];

        // "8/256GB" and "8+256 ГБ": memory and storage with one unit.
        $text = (string) preg_replace_callback('~(?<![\d.,a-z])(\d{1,2})\s*[/+]\s*(\d{2,4})\s*(gb|гб|tb|тб)?(?![\p{L}\d])~iu', function (array $match) use (&$sizes): string {
            $unit = mb_strtolower($match[3] ?? '');

            if ($unit === '' && ! in_array((int) $match[2], [32, 64, 128, 256, 512, 1024], true)) {
                return $match[0];
            }

            $sizes['storage'][] = (float) $match[1];
            $sizes['storage'][] = (float) $match[2] * (in_array($unit, ['tb', 'тб'], true) ? 1024 : 1);

            return ' ';
        }, $text);

        foreach (self::UNITS as $dimension => $units) {
            foreach ($units as $unit => $factor) {
                $text = (string) preg_replace_callback('~(?<![\d.,\p{L}-])(\d+(?:[.,]\d+)?)\s*'.$unit.'(?![\p{L}\d])~iu', function (array $match) use (&$sizes, $dimension, $factor): string {
                    $sizes[$dimension][] = round((float) str_replace(',', '.', $match[1]) * $factor, 2);

                    return ' ';
                }, $text);
            }
        }

        $sizes = array_map(function (array $values): array {
            $values = array_values(array_unique($values));
            sort($values);

            return $values;
        }, $sizes);

        return [$text, $sizes];
    }

    /**
     * @return array{0: string, 1: array<int, string>}
     */
    protected static function takeColours(string $text): array
    {
        $colours = [];

        foreach (self::COLOURS as $colour => $pattern) {
            $text = (string) preg_replace('/(?<![\p{L}\d])(?:'.$pattern.')(?![\p{L}\d])/iu', ' ', $text, -1, $count);

            if ($count > 0) {
                $colours[] = $colour;
            }
        }

        return [$text, $colours];
    }

    /**
     * @return array{0: string, 1: array<int, string>}
     */
    protected static function takeCodes(string $text): array
    {
        $codes = [];

        $text = (string) preg_replace_callback('~(?<![a-z0-9])[a-z0-9]+(?:[-./][a-z0-9]+)*(?![a-z0-9])~', function (array $match) use (&$codes): string {
            $code = (string) preg_replace('/[^a-z0-9]/', '', $match[0]);

            if (! self::isCode($match[0], $code)) {
                return $match[0];
            }

            // Samsung's "SM-" is optional in most stores.
            $codes[] = (string) preg_replace('/^sm(?=[a-z]\d{3})/', '', $code);

            return ' ';
        }, $text);

        return [$text, array_values(array_unique($codes))];
    }

    /**
     * A code mixes letters and digits ("sm-a376bzageuc"), or is a long part number
     * ("910-002238"). Apple's part numbers are shorter ("MG8G4").
     */
    protected static function isCode(string $raw, string $code): bool
    {
        $length = strlen($code);

        if ($length === 5 && preg_match('/^m[a-z0-9]{3}\d$/', $code) && preg_match('/^[a-z]+\d[a-z]\d$/', $code)) {
            return true;
        }

        if ($length < self::MIN_CODE_LENGTH || preg_match(self::COMPONENT_CODE, $code)) {
            return false;
        }

        if (ctype_digit($code)) {
            return $length >= 8 || ($length >= 7 && str_contains($raw, '-'));
        }

        // At least two digits, and no long word with a short number ("playstation5").
        return preg_match_all('/\d/', $code) >= 2 && ! preg_match('/^[a-z]{5,}\d{1,2}$/', $code);
    }
}
