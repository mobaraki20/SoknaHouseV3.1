<?php
declare(strict_types=1);

$root = dirname(__DIR__, 2);
require_once $root . '/apps/public/src/Guest/GuestRuntimeService.php';
require_once $root . '/apps/public/src/Guest/GuestPageRenderer.php';

$rendererClass = 'Sokna\\PublicEdge\\Guest\\GuestPageRenderer';
$reflection = new ReflectionClass($rendererClass);
$renderer = $reflection->newInstanceWithoutConstructor();
$displayPrice = $reflection->getMethod('displayPrice');
$displayPrice->setAccessible(true);
$eligible = $reflection->getMethod('featuredScheduleEligible');
$eligible->setAccessible(true);
$familyAvailability = $reflection->getMethod('familyAvailability');
$familyAvailability->setAccessible(true);

$expect = static function (string $label, mixed $expected, mixed $actual): void {
    if ($expected !== $actual) {
        throw new RuntimeException($label . ': expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
};

$family = ['display_family' => true, 'family_members' => [['item_id' => 101], ['item_id' => 102]]];
$clientItems = [
    '101' => ['price' => 235000, 'available' => true, 'catalog_available' => true, 'order_available' => true, 'schedule_open' => true, 'schedule_visible' => true],
    '102' => ['price' => 290000, 'available' => true, 'catalog_available' => true, 'order_available' => true, 'schedule_open' => true, 'schedule_visible' => true],
];

$expect('different variant prices render one concise range', 'از ۲۳۵٬۰۰۰ تا ۲۹۰٬۰۰۰ تومان', $displayPrice->invoke($renderer, $family, [], $clientItems));
$expect('featured family with available variants is eligible', true, $eligible->invoke($renderer, $family, $clientItems));
$state = $familyAvailability->invoke($renderer, $family, [], $clientItems);
$expect('family availability aggregates members', ['available' => true, 'catalog_available' => true, 'order_available' => true], $state);

$equalPrices = $clientItems;
$equalPrices['102']['price'] = 235000;
$expect('equal variant prices render once', '۲۳۵٬۰۰۰ تومان', $displayPrice->invoke($renderer, $family, [], $equalPrices));

$oneAvailable = $clientItems;
$oneAvailable['101']['available'] = false;
$expect('range uses currently available sizes only', '۲۹۰٬۰۰۰ تومان', $displayPrice->invoke($renderer, $family, [], $oneAvailable));

$noneAvailable = $clientItems;
$noneAvailable['101']['available'] = false;
$noneAvailable['102']['available'] = false;
$expect('family with no selectable size has no card price', '', $displayPrice->invoke($renderer, $family, [], $noneAvailable));
$expect('family with no selectable size is not featured', false, $eligible->invoke($renderer, $family, $noneAvailable));

$single = ['display_family' => false, 'price' => 150000];
$expect('single-size item keeps one price', '۱۵۰٬۰۰۰ تومان', $displayPrice->invoke($renderer, $single, ['price' => 150000], []));

$rendererSource = file_get_contents($root . '/apps/public/src/Guest/GuestPageRenderer.php');
if (!is_string($rendererSource)
    || str_contains($rendererSource, 'array_slice($featuredItems')
    || !str_contains($rendererSource, 'sg-marketing-strip')
    || !str_contains($rendererSource, 'data-featured-category')
    || !str_contains($rendererSource, "'price_min'")
    || !str_contains($rendererSource, "'price_max'")) {
    throw new RuntimeException('Public guest renderer presentation contract is incomplete.');
}

echo "Public guest price-range and presentation checks passed.", PHP_EOL;
