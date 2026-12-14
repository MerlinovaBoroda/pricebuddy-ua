<?php

namespace Tests\Unit;

use App\Enums\ListingMatch;
use App\Services\OtherStores\NameMatcher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class NameMatcherTest extends TestCase
{
    #[DataProvider('names')]
    public function test_names_are_compared(ListingMatch $expected, string $tracked, string $found): void
    {
        $this->assertSame($expected, NameMatcher::match($tracked, $found));
        // The order of the names does not matter.
        $this->assertSame($expected, NameMatcher::match($found, $tracked));
    }

    public static function names(): array
    {
        $exact = ListingMatch::Exact;
        $partial = ListingMatch::Partial;
        $different = ListingMatch::Different;

        return [
            'same name' => [$exact, 'Смартфон Apple iPhone 17 Pro 256GB Silver', 'Apple iPhone 17 Pro 256 ГБ Silver'],
            'same code, other words' => [$exact, 'Ноутбук ASUS TUF Gaming A15 FA506NCG-HN342 Graphite Black', 'Ноутбук Asus TUF Gaming A15 FA506NCG-HN342 (90NR0JF7-M00FT0) Graphite Black'],
            'colour in two languages' => [$exact, 'Смартфон Samsung Galaxy A37 8/256GB Black (SM-A376BZAGEUC)', 'Смартфон Samsung Galaxy A37 5G 8/256Gb чорний (SM-A376BZAGEUC)'],
            'code without the region suffix' => [$exact, 'Навушники Samsung Galaxy Buds4 White (SM-R630NZWASEK)', 'Samsung Galaxy Buds 4 White SM-R630NZWA'],
            'code split by a space or hyphen' => [$exact, 'Миша Logitech G102 Black (910-005823)', 'Logitech G102 Black 910-005823'],

            'full code, colour only in one name' => [$exact, 'Ноутбук ASUS TUF Gaming A15 FA506NCG-HN342', 'ASUS TUF Gaming A15 FA506NCG-HN342 16/512GB Graphite Black'],
            'full code, another colour name' => [$exact, 'Samsung Galaxy A37 8/256GB Black (SM-A376BZAGEUC)', 'Samsung Galaxy A37 5G 8/256GB Awesome Charcoal SM-A376BZAGEUC'],
            'full code, other storage' => [$different, 'Samsung Galaxy A37 8/256GB (SM-A376BZAGEUC)', 'Samsung Galaxy A37 8/128GB SM-A376BZAGEUC'],
            'short Apple part number' => [$exact, 'Смартфон Apple iPhone 17 Pro 256GB Silver', 'Apple iPhone 17 Pro 256GB Silver (MG8G4)'],
            'Apple part number with a region' => [$exact, 'Apple iPhone 17 Pro 256GB Silver (MG8G4)', 'Смартфон Apple iPhone 17 Pro 256GB silver (MG8G4AF/A)'],
            'words of another kind' => [$exact, 'Молоко Яготинське 2,6% 900 г', 'Молоко Яготинське 2,6% 900г'],

            'colour missing' => [$partial, 'Apple iPhone 17 Pro 256GB Silver', 'Apple iPhone 17 Pro 256GB'],
            'storage missing' => [$partial, 'Samsung Galaxy A37 8/256GB Black', 'Samsung Galaxy A37 Black'],
            'longer name' => [$partial, 'Sony WH-1000XM6 Black', 'Sony WH-1000XM6 Wireless Headphones Midnight Black Limited Edition Blue'],
            'two other codes' => [$partial, 'Samsung Galaxy Watch 8 Graphite SM-L320NZKA', 'Samsung Galaxy Watch 8 Graphite 4895180123'],
            'specifications in one name' => [$partial, 'Logitech G102 Lightsync Black / 8000 DPI / 1000 Гц', 'Миша Logitech G102 Lightsync Black'],
            'region of the code' => [$partial, 'Samsung Galaxy Buds4 White SM-R630NZWASEK', 'Samsung Galaxy Buds4 White SM-R630NZWAEUC'],
            'case in the box' => [$partial, 'Oral-B iO Series 3 Black', 'Braun Oral-B iO Series 3 iOG3.1B6.2K Black + Travel case'],
            'bundle' => [$partial, 'Sony PlayStation 5 Slim CFI-2016A', 'Sony PlayStation 5 Slim CFI-2016A + EA FC 26'],

            'short code without a colour' => [$partial, 'Sony WH-1000XM6 Black', 'Sony WH-1000XM6'],

            'same processor and video card' => [$different, 'Acer Nitro V 15 i5-13420H 16/512GB RTX4060', 'Lenovo LOQ 15 i5-13420H 16/512GB RTX4060'],
            'other part number' => [$different, 'Миша Logitech G102 Lightsync (910-005823)', 'Миша ігрова Logitech G102 Lightsync (Lilac) 910-005854'],
            'other colour in the code' => [$different, 'Samsung Galaxy A37 8/256GB SM-A376BZAGEUC', 'Samsung Galaxy A37 8/256GB SM-A376BZWGEUC'],
            'other specifications' => [$different, 'Artline Gaming X43 / Ryzen 5 / RTX4060', 'Artline Gaming X43 / Ryzen 5 / RTX4070'],
            'other video card' => [$different, 'ASUS Dual GeForce RTX4060 8GB', 'ASUS Dual GeForce RTX4070 8GB'],
            'same code, other colour' => [$different, 'Sony WH-1000XM6 Black', 'Sony WH-1000XM6 Blue'],
            'charger for the product' => [$different, 'Dyson V15 Detect 2023', 'Зарядний пристрій для Dyson V15 Detect 2023'],
            'other storage' => [$different, 'Apple iPhone 17 Pro 256GB Silver', 'Apple iPhone 17 Pro 512GB Silver'],
            'other colour' => [$different, 'Apple iPhone 17 Pro 256GB Silver', 'Apple iPhone 17 Pro 256GB Blue'],
            'other model word' => [$different, 'Apple iPhone 17 256GB Black', 'Apple iPhone 17 Pro 256GB Black'],
            'other generation' => [$different, 'Apple iPhone 16 256GB Black', 'Apple iPhone 17 256GB Black'],
            'other brand' => [$different, 'Samsung Galaxy A37 8/256GB Black', 'OPPO A37 8/256GB Black'],
            'used' => [$different, 'Apple iPhone 13 128GB Midnight', 'Б/У Apple iPhone 13 128GB Midnight'],
            'used, with the same code' => [$different, 'Apple iPhone 13 128GB Midnight MLPF3HU/A', 'Apple iPhone 13 128GB Midnight MLPF3HU/A (вживаний)'],
            'case' => [$different, 'Samsung Galaxy A37 8/256GB Black', 'Чохол для Samsung Galaxy A37 Black'],
            'other volume' => [$different, 'Nivea Men Deep 250 мл', 'Nivea Men Deep 400 мл'],
            'no common words' => [$different, 'Молоко Яготинське 2,6% 900 г', 'Кефір Галичина 900 г'],
        ];
    }
}
