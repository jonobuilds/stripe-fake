<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Pages;

use JonoBuilds\StripeFake\ApiVersion;
use JonoBuilds\StripeFake\Customer;
use JonoBuilds\StripeFake\Record;
use JonoBuilds\StripeFake\Server\Answer;
use JonoBuilds\StripeFake\Tree;

/**
 * The file that a business sends to its customer.
 *
 * @internal
 *
 * @link https://docs.stripe.com/quotes
 */
final readonly class QuoteFile
{
    public function __construct(private Record $quote, private ?Customer $customer) {}

    public function answer(): Answer
    {
        Words::speak($this->customer->locales[0] ?? 'en');
        $shown = $this->quote->toArray(ApiVersion::newest());
        $currency = Html::text($shown, 'currency');
        $number = Html::text($shown, 'number');
        $status = Html::text($shown, 'status');
        $pdf = (new Pdf)->row(trim(Words::in('Quote {number}', ['number' => $number])), size: 20, isBold: true)->row(Words::in('Made by stripe-fake for a test. This is no real quote.'), size: 9)->space()
            ->row(Words::in('Status').': '.Words::in($status === 'canceled' ? 'Cancelled' : ucfirst($status)))->row(Words::in('Valid until').': '.Html::date(Html::number($shown, 'expires_at')))->space();
        foreach (['header', 'description'] as $name) {
            if (Html::text($shown, $name) !== '') {
                $pdf->row(Html::text($shown, $name))->space();
            }
        }
        foreach (Tree::map($shown, 'line_items.data') as $line) {
            $pdf->row(Html::number($line, 'quantity').' x '.Html::text($line, 'description'), Html::money(Html::number($line, 'amount_total'), $currency));
        }
        $pdf->space()->row(Words::in('Total'), Html::money(Html::number($shown, 'amount_total'), $currency), isBold: true);
        if (Html::text($shown, 'footer') !== '') {
            $pdf->space()->row(Html::text($shown, 'footer'));
        }

        return $pdf->answer($number === '' ? 'Quote' : "Quote-{$number}");
    }
}
