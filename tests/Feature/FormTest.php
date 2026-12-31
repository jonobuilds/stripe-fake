<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Form;
use JonoBuilds\StripeFake\StripeFake;

it('reads a form as PHP does', function (string $form) {
    parse_str($form, $expected);

    expect(Form::parse($form))->toBe($expected);
})->with([
    '', 'a=1&b=2', 'a', 'a=', '=1', '&&a=1&', 'a=1=2', 'a=1&a=2', 'a[]=1&a[]=2', 'a[b]=1&a[c][d]=2', 'a[0]=1&a[1]=2', 'a[5]=1&a[]=2', 'a[x][]=1&a[x][]=2',
    'a=1&a[b]=2', 'a[b]=1&a=2', 'a%5Bb%5D=c%20d+e', 'a[b.c]=1', 'a[b c]=1', 'a[01]=1&a[-3]=2&a[9999999999999999999]=3', 'items[0][price]=p&items[0][quantity]=2&items[1][price]=q',
]);

it('records a request with more than 1,000 values', function () {
    $fake = StripeFake::install();
    $lines = array_map(fn (int $number): array => ['price' => 'price_x', 'quantity' => $number], range(1, 700));
    thrownBy(fn () => stripe()->checkout->sessions->create(['mode' => 'payment', 'line_items' => $lines]));

    expect($fake->requests()[0]->params['line_items'])->toHaveCount(700);
    StripeFake::finish();
});
