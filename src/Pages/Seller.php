<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Pages;

use JonoBuilds\StripeFake\ApiVersion;
use JonoBuilds\StripeFake\ChargeLimits;
use JonoBuilds\StripeFake\Inside;
use JonoBuilds\StripeFake\Library;
use JonoBuilds\StripeFake\Record;
use JonoBuilds\StripeFake\Tree;

/**
 * The owner of a connected account in front of its pages: what they may do, and what they ask of Stripe.
 *
 * @internal
 */
final readonly class Seller
{
    /**
     * @param  array<array-key, bool>  $can  The features of the account session.
     * @param  array<array-key, mixed>  $query
     */
    public function __construct(public Record $account, public array $can, public array $query, private Inside $inside, private ApiVersion $version) {}

    public function may(string $feature): bool
    {
        return $this->can[$feature] ?? false;
    }

    public function ensure(string $feature): void
    {
        if (! $this->may($feature)) {
            throw new Refused("The platform does not allow this here. It takes features[{$feature}] of the account session.");
        }
    }

    /** What the page of the platform told the component. */
    public function told(string $setting): string
    {
        return Html::text($this->query, $setting);
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    public function ask(string $endpoint, array $params = [], string $id = '', string $second = ''): array
    {
        return $this->request($this->account->id, $endpoint, $params, $id, $second);
    }

    /**
     * The same as the platform, which looks after its accounts and transfers.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    public function askAsPlatform(string $endpoint, array $params = [], string $id = '', string $second = ''): array
    {
        return $this->request(null, $endpoint, $params, $id, $second);
    }

    /**
     * @param  array<string, mixed>  $params
     * @return list<array<array-key, mixed>> The newest hundred.
     */
    public function all(string $endpoint, string $id = '', array $params = []): array
    {
        return array_values(array_filter(Tree::map($this->ask($endpoint, ['limit' => 100] + $params, $id), 'data'), is_array(...)));
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function request(?string $account, string $endpoint, array $params, string $id, string $second): array
    {
        return Library::named((array) json_decode((string) json_encode($this->inside->call($endpoint, $params, $account, $this->version, $id, $second)), true));
    }

    /** The address of the same page about something else. */
    public function link(string $text, string $name, string $value): string
    {
        return '<a href="?'.Html::e(http_build_query([$name => $value] + $this->query)).'">'.Html::in($text).'</a>';
    }

    /**
     * What connect.js hears from the page.
     *
     * @param  array<string, mixed>  $what
     */
    public static function tell(array $what): string
    {
        return '<div data-tell="'.Html::e(json_encode($what, JSON_THROW_ON_ERROR)).'"></div>';
    }

    /**
     * What a listener of the component gets, by the name of its setter.
     *
     * @param  array<string, mixed>|null  $value
     */
    public static function call(string $listener, ?array $value = null): string
    {
        return self::tell(['event' => $listener, 'value' => $value]);
    }

    /** @param  array<array-key, mixed>  $of */
    public static function line(array $of, string $name, int $amount, string $currency, string $status, string $more = ''): string
    {
        return '<li><div class="row"><span>'.Html::e($name).'<br><span class="soft">'.Html::e(Html::date(Html::number($of, 'created')).', '.Words::in($status)).'</span></span><span>'.Html::e(Html::money($amount, $currency))."</span></div>{$more}</li>";
    }

    public static function list(string $title, string $lines, string $nothing): string
    {
        return '<div class="box"><h2>'.Html::in($title).'</h2>'.($lines === '' ? '<p>'.Html::in($nothing).'</p>' : "<ul class=\"rows\">{$lines}</ul>").'</div>';
    }

    /**
     * In the smallest unit. An empty field means all of it.
     *
     * @param  array<array-key, mixed>  $form
     */
    public static function sum(array $form, string $currency, ?int $all = null, string $field = 'amount'): int
    {
        $typed = Words::typed(Html::text($form, $field));
        if ($typed === '' && $all !== null) {
            return $all;
        }

        return preg_match('/^\d{1,9}(\.\d{1,3})?$/D', $typed) === 1 ? (int) round((float) $typed * 10 ** ChargeLimits::places($currency)) : throw new Refused(Words::in('Type how much, such as {amount}.', ['amount' => Words::amount('25.50')]));
    }

    /** What Stripe calls something, in words. */
    public static function words(string $name): string
    {
        $plain = str_replace('_', ' ', $name);
        $found = Words::in(ucfirst($plain));
        if ($found !== ucfirst($plain)) {
            return $found;
        }
        $found = Words::in($plain);

        return mb_strtoupper(mb_substr($found, 0, 1)).mb_substr($found, 1);
    }
}
