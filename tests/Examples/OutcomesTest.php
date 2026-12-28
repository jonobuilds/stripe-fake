<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\StripeFake;
use Stripe\Event;
use Stripe\Exception\ApiErrorException;

/* The documentation site shows outcomes.json, so every claim in it is checked here. */

it('does what the documentation says', function (array $outcome) {
    $stripe = StripeFake::install();
    eval($outcome['plan']);

    $thrown = $http = null;
    try {
        $http = stripe()->paymentIntents->create(confirmed())->getLastResponse()->code;
    } catch (ApiErrorException $e) {
        $thrown = (new ReflectionClass($e))->getShortName();
        $http = $e->getHttpStatus();
    }

    // The payment as Stripe has it, even when the application never heard of it.
    $events = $stripe->events();
    $payment = $events === [] ? null : Event::constructFrom(json_decode(end($events)->payload, true))->data->object;

    expect(['throws' => $thrown, 'http' => $http, 'status' => $payment?->status, 'captured' => $stripe->captured('gbp')])
        ->toBe(array_intersect_key($outcome, array_flip(['throws', 'http', 'status', 'captured'])));
})->with(fn () => array_map(fn (array $outcome) => [$outcome], array_column(json_decode((string) file_get_contents(__DIR__.'/outcomes.json'), true, flags: JSON_THROW_ON_ERROR), null, 'label')));
