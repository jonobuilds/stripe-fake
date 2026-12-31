<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Pages;

use JonoBuilds\StripeFake\ChargeLimits;
use JonoBuilds\StripeFake\Server\Answer;
use JonoBuilds\StripeFake\Tree;

/**
 * Writes the pages of the local server. They look like the fake and not like Stripe, so that nobody takes one for the other.
 *
 * @internal
 */
final class Html
{
    private const STYLE = <<<'CSS'
        :root{color-scheme:light dark;--bg:light-dark(#f1f6f5,#0b1312);--card:light-dark(#fff,#17211f);--ink:light-dark(#142422,#e4eeec);--soft:light-dark(#465a57,#a9bbb8);--line:light-dark(#d5e0de,#273634);--edge:light-dark(#7d918e,#647875);--brand:light-dark(#0a6259,#6fd6c6);--on:light-dark(#fff,#0b1312);--bad:light-dark(#a3231a,#ff9d94);--tint:light-dark(#d9efeb,#143b37)}
        *{box-sizing:border-box}
        body{margin:0;background:var(--bg);color:var(--ink);font:16px/1.5 ui-sans-serif,system-ui,sans-serif}
        .strip{background:var(--tint);padding:.5rem 1rem;text-align:center;font-size:.875rem}
        main{max-width:60rem;margin:0 auto;padding:2rem 1rem 4rem}
        main.narrow{max-width:36rem}
        .two{display:grid;gap:2rem;align-items:start}
        @media(min-width:50rem){.two{grid-template-columns:minmax(0,5fr) minmax(0,6fr);gap:3.5rem}}
        h1{font-size:1.5rem;line-height:1.25;margin:0 0 1rem;overflow-wrap:anywhere}
        h2{font-size:1.125rem;margin:2rem 0 .75rem}
        .big{font-size:2.25rem;font-weight:650;line-height:1.2;margin:0 0 1.5rem;font-variant-numeric:tabular-nums;overflow-wrap:anywhere}
        p{margin:0 0 1rem}
        a{color:var(--brand);text-underline-offset:.2em}
        .soft{color:var(--soft);font-size:.9375rem}
        .box{background:var(--card);border:1px solid var(--line);border-radius:.75rem;padding:1.25rem}
        .box h2:first-child{margin-top:0}
        main>.box+.box,form>.box+.box,.filters+.box{margin-top:1rem}
        dl,.rows{margin:0;padding:0;list-style:none}
        .row{display:flex;justify-content:space-between;gap:1rem;padding:.625rem 0;border-bottom:1px solid var(--line)}
        .row:last-child{border-bottom:0}
        .row>:first-child{min-width:0;overflow-wrap:anywhere}
        .row>:last-child{margin:0;text-align:end;font-variant-numeric:tabular-nums;flex-shrink:0;max-width:60%}
        .total{font-weight:650}
        label,legend{display:block;font-weight:550;font-size:.9375rem;margin:0 0 .25rem;padding:0}
        .field{margin:0 0 1rem}
        fieldset{border:0;margin:0 0 1rem;padding:0;min-width:0}
        input,select,textarea,button,.button{font:inherit;color:inherit;border-radius:.5rem;border:1px solid var(--edge);min-height:2.75rem;padding:.5rem .75rem}
        input,select,textarea{width:100%;background:var(--card)}
        input[type=radio],input[type=checkbox]{width:1.125rem;height:1.125rem;min-height:0;margin:.2rem 0 0;flex-shrink:0;accent-color:var(--brand)}
        input[readonly]{background:var(--bg)}
        .pair{display:grid;grid-template-columns:repeat(auto-fit,minmax(8rem,1fr));gap:0 1rem;align-items:end}
        .choice{display:flex;gap:.625rem;align-items:flex-start;font-weight:400;padding:.5rem 0;margin:0}
        .choice span:last-child:not(:first-of-type){margin-inline-start:auto;font-variant-numeric:tabular-nums}
        .inline{display:flex;gap:.5rem;align-items:flex-end}
        .inline>.field{flex:1;min-width:0}
        .inline button{margin-bottom:1rem}
        button,.button{display:inline-flex;align-items:center;justify-content:center;background:transparent;cursor:pointer;text-decoration:none;font-weight:550}
        button:hover,.button:hover{background:var(--tint)}
        .main{background:var(--brand);border-color:var(--brand);color:var(--on)}
        .main:hover{background:var(--brand);filter:brightness(1.1)}
        .wide{width:100%}
        .actions{display:flex;flex-wrap:wrap;gap:.5rem;margin-top:.75rem}
        .actions form{margin:0}
        nav.actions{margin-bottom:1rem}
        :focus-visible{outline:3px solid var(--brand);outline-offset:2px}
        [hidden]{display:none}
        .filters{display:flex;flex-wrap:wrap;gap:0 .75rem;align-items:flex-end}
        .filters>button{margin-bottom:1rem}
        .filters>.field{flex:1 1 9rem}
        .chart{display:flex;gap:.5rem;font-size:.8125rem;color:var(--soft);font-variant-numeric:tabular-nums}
        .chart>div:first-child{display:flex;flex-direction:column;justify-content:space-between;text-align:right}
        .bars{flex:1;display:flex;gap:2px;min-width:0;border-bottom:1px solid var(--line)}
        .bars>div{flex:1;max-width:24px;min-width:0;display:flex;flex-direction:column}
        .bars>div:hover{background:var(--tint)}
        .bars i{display:block;background:var(--brand)}
        .bars .up{border-radius:4px 4px 0 0}
        .bars .down{border-radius:0 0 4px 4px}
        .problem{border:1px solid var(--bad);color:var(--bad);background:var(--card);border-radius:.5rem;padding:.75rem 1rem;margin:0 0 1rem;overflow-wrap:anywhere}
        .notice{background:var(--tint);border-radius:.5rem;padding:.75rem 1rem;margin:0 0 1rem}
        .first{position:absolute;width:1px;height:1px;min-height:0;padding:0;overflow:hidden;clip-path:inset(50%);border:0}
        .only{display:none}
        form:has([name=way][value=card]:checked) .for-card,form:not(:has([name=way][type=radio])) .for-card{display:block}
        form:has([name=way][value$=_debit]:checked,[name=way][value$=_account]:checked) .for-debit{display:block}
        form:has([name=type]:checked):not(:has([name=type][value=individual]:checked)) .for-business{display:block}
        details{margin:0 0 1rem;font-size:.9375rem}
        summary{cursor:pointer;color:var(--brand);padding:.375rem 0}
        .cards{display:flex;flex-direction:column;gap:.5rem;padding:.25rem 0}
        .cards button{justify-content:space-between;gap:1rem;font-weight:400;text-align:left;font-variant-numeric:tabular-nums}
        CSS;

    /** Puts a test card or test data into the form, sends a choice on at once, and gives countries their names. The pages work without it. */
    private const SCRIPT = <<<'JS'
        for(const b of document.querySelectorAll('[data-card]'))b.addEventListener('click',()=>{const f=b.closest('form');f.elements.number.value=b.dataset.card;f.elements.expiry.value='12/'+String(new Date().getFullYear()+3).slice(2);f.elements.cvc.value='123';});
        for(const b of document.querySelectorAll('[data-fill]'))b.addEventListener('click',()=>{for(const i of b.closest('form').querySelectorAll('input,select')){if(i.type==='checkbox')i.checked=true;else if(!i.value&&i.dataset.test)i.value=i.dataset.test;else if(!i.value&&i.matches('select[required]'))i.selectedIndex=1;}});
        for(const i of document.querySelectorAll('[data-send]'))i.addEventListener('change',()=>i.form.requestSubmit(i.form.querySelector('[value='+i.dataset.send+']')));
        try{const n=new Intl.DisplayNames([document.documentElement.lang],{type:'region'});for(const s of document.querySelectorAll('select[data-countries]')){const o=[...s.options].filter(o=>o.value);for(const c of o)c.textContent=n.of(c.value);o.sort((a,b)=>a.textContent.localeCompare(b.textContent)).forEach(c=>s.append(c));}}catch{}
        if(parent!==window){const tell=()=>parent.postMessage({stripeFake:'height',height:document.body.offsetHeight},'*');new ResizeObserver(tell).observe(document.body);tell();for(const t of document.querySelectorAll('[data-tell]'))parent.postMessage({stripeFake:'tell',...JSON.parse(t.dataset.tell)},'*');const d=document.querySelector('[data-done]');if(d)parent.postMessage({stripeFake:'complete',go:d.dataset.done||null},'*');
        addEventListener('message',e=>{if(e.source!==parent||!e.data||e.data.stripeFake!=='key')return;const f=document.querySelector('[data-key]');if(f&&f.dataset.key===e.data.card){f.elements.secret.value=e.data.secret;f.elements.nonce.value=e.data.nonce;f.hidden=false;}});}
        JS;

    public const COUNTRIES = 'AD AE AF AG AI AL AM AO AQ AR AT AU AW AX AZ BA BB BD BE BF BG BH BI BJ BL BM BN BO BQ BR BS BT BV BW BY BZ CA CD CF CG CH CI CK CL CM CN CO CR CV CW CY CZ DE DJ DK DM DO DZ EC EE EG EH ER ES ET FI FJ FK FO FR GA GB GD GE GF GG GH GI GL GM GN GP GQ GR GS GT GU GW GY HK HN HR HT HU ID IE IL IM IN IO IQ IS IT JE JM JO JP KE KG KH KI KM KN KR KW KY KZ LA LB LC LI LK LR LS LT LU LV LY MA MC MD ME MF MG MK ML MM MN MO MQ MR MS MT MU MV MW MX MY MZ NA NC NE NG NI NL NO NP NR NU NZ OM PA PE PF PG PH PK PL PM PN PR PS PT PY QA RE RO RS RU RW SA SB SC SE SG SH SI SJ SK SL SM SN SO SR SS ST SV SX SZ TA TC TD TF TG TH TJ TK TL TM TN TO TR TT TV TW TZ UA UG US UY UZ VA VC VE VG VN VU WF WS XK YE YT ZA ZM ZW';

    /**
     * @param  string  $body  Whose texts were escaped.
     * @param  string  $script  One that may ask the server.
     * @param  string|null  $top  What stands there instead of the strip about test cards.
     */
    public static function page(string $title, string $body, int $status = 200, bool $isNarrow = false, string $style = '', string $script = '', ?string $top = null): Answer
    {
        $nonce = bin2hex(random_bytes(12));
        $html = '<!DOCTYPE html><html lang="'.Words::language().'"'.(Words::isFromRight() ? ' dir="rtl"' : '').'><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>'.self::e(Words::in($title)).'</title><style>'.self::STYLE.$style.'</style></head>'
            .'<body>'.($top ?? '<div class="strip">'.self::in('stripe-fake test page. No real money moves. Use test cards and made-up details only.').'</div>').'<main'.($isNarrow ? ' class="narrow"' : '').'>'.$body.'</main>'
            ."<script nonce=\"{$nonce}\">".self::SCRIPT.$script.'</script></body></html>';

        return new Answer($status, $html, [
            'Content-Type' => 'text/html; charset=utf-8',
            'Cache-Control' => 'no-store',
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; script-src 'nonce-{$nonce}';".($script === '' ? '' : " connect-src 'self';")." base-uri 'none'; frame-ancestors 'none'",
            'Referrer-Policy' => 'no-referrer',
        ]);
    }

    /** A page that only says something. */
    public static function say(string $title, string $text, ?string $link = null, string $linkText = 'Continue', int $status = 200): Answer
    {
        return self::page($title, '<div class="box"><h1>'.self::e(Words::in($title)).'</h1><p>'.self::e(Words::in($text)).'</p>'.($link !== null && self::opens($link) ? '<a class="button main" href="'.self::e($link).'">'.self::e(Words::in($linkText)).'</a>' : '').'</div>', $status, true);
    }

    /** The same page, for a frame inside a page of the application. */
    public static function inFrame(Answer $page): Answer
    {
        return new Answer($page->status, $page->body, str_replace("frame-ancestors 'none'", 'frame-ancestors *', $page->headers));
    }

    /** The last page in a frame. stripe.js then tells the application, or leaves for the address. */
    public static function done(?string $address): Answer
    {
        return self::page('Thank you', '<div class="box" data-done="'.self::e($address ?? '').'"><h1>'.self::e(Words::in('Thank you')).'</h1><p>'.self::e(Words::in('Your order is complete.')).'</p></div>', isNarrow: true);
    }

    /** Another page, which the browser asks for with GET. */
    public static function go(string $address): Answer
    {
        return self::opens($address)
            ? new Answer(303, '', ['Location' => self::inHeader($address), 'Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer'])
            : self::say('This address cannot be opened', $address, status: 400);
    }

    /** A page of the server or an address of the application, which can also be one that opens an app. */
    public static function opens(string $address): bool
    {
        return str_starts_with($address, '/') || str_starts_with($address, '?') || (preg_match('#^[a-z][a-z0-9+.-]*:#i', $address) === 1 && preg_match('/^(javascript|data|vbscript|file|blob):/i', $address) !== 1);
    }

    public static function e(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * A text in the language of the page, for between two tags.
     *
     * @param  array<string, string|int>  $values
     */
    public static function in(string $text, array $values = []): string
    {
        return self::e(Words::in($text, $values));
    }

    public static function problem(?string $text): string
    {
        return $text === null ? '' : '<p class="problem" role="alert">'.self::e(Words::in($text)).'</p>';
    }

    public static function row(string $name, string $value, bool $isTotal = false): string
    {
        return '<div class="row'.($isTotal ? ' total' : '').'"><dt>'.self::e(Words::in($name)).'</dt><dd>'.self::e($value).'</dd></div>';
    }

    /**
     * @param  array<string, string|int>  $attributes
     */
    public static function field(string $label, string $name, string $value = '', array $attributes = [], bool $isRequired = true): string
    {
        $id = 'f-'.preg_replace('/[^a-z0-9]+/i', '-', $name);
        $written = '';
        foreach ($attributes as $attribute => $one) {
            $written .= " {$attribute}=\"".self::e((string) $one).'"';
        }

        return '<div class="field"><label for="'.self::e($id).'">'.self::e(Words::in($label)).($isRequired ? '' : ' <span class="soft">('.self::e(Words::in('optional')).')</span>').'</label><input id="'.self::e($id).'" name="'.self::e($name).'" value="'.self::e($value).'"'.$written.($isRequired && ! isset($attributes['data-late']) ? ' required' : '').'></div>';
    }

    /**
     * @param  array<array-key, string>  $options  The texts by value.
     */
    public static function select(string $label, string $name, array $options, string $chosen, bool $isRequired = true, bool $areCountries = false): string
    {
        $id = 'f-'.preg_replace('/[^a-z0-9]+/i', '-', $name);
        $written = '<option value="">'.self::e(Words::in('Choose')).'</option>';
        foreach ($options as $value => $text) {
            $written .= '<option value="'.self::e((string) $value).'"'.((string) $value === $chosen ? ' selected' : '').'>'.self::e($text).'</option>';
        }

        return '<div class="field"><label for="'.self::e($id).'">'.self::e(Words::in($label)).($isRequired ? '' : ' <span class="soft">('.self::e(Words::in('optional')).')</span>').'</label><select id="'.self::e($id).'" name="'.self::e($name).'"'.($isRequired ? ' required' : '').($areCountries ? ' data-countries' : '').">{$written}</select></div>";
    }

    /**
     * @param  array<array-key, mixed>  $values  What was filled in.
     * @param  list<string>  $countries  Those to choose from, or none for every one.
     */
    public static function address(string $name, array $values, array $countries = [], bool $isRequired = true): string
    {
        $countries = $countries === [] ? explode(' ', self::COUNTRIES) : $countries;
        $text = fn (string $line): string => self::text($values, $line);

        return self::select('Country', "{$name}[country]", array_combine($countries, $countries), $text('country') !== '' ? $text('country') : (count($countries) === 1 ? $countries[0] : ''), $isRequired, areCountries: true)
            .self::field('Address', "{$name}[line1]", $text('line1'), ['autocomplete' => 'address-line1'], $isRequired)
            .self::field('Flat, building or floor', "{$name}[line2]", $text('line2'), ['autocomplete' => 'address-line2'], false)
            .'<div class="pair">'.self::field('Town or city', "{$name}[city]", $text('city'), ['autocomplete' => 'address-level2'], $isRequired)
            .self::field('State or region', "{$name}[state]", $text('state'), ['autocomplete' => 'address-level1'], false).'</div>'
            .self::field('Postcode', "{$name}[postal_code]", $text('postal_code'), ['autocomplete' => 'postal-code'], $isRequired);
    }

    /** Country and postcode only, as pages ask for with a card. */
    public static function shortAddress(string $country, string $postcode): string
    {
        $countries = explode(' ', self::COUNTRIES);

        return '<div class="pair">'.self::select('Country', 'address[country]', array_combine($countries, $countries), $country, false, areCountries: true)
            .self::field('Postcode', 'address[postal_code]', $postcode, ['autocomplete' => 'postal-code'], false).'</div>';
    }

    /**
     * The fields of a card. They are not required for the browser, because the customer may have chosen another way to pay.
     *
     * @param  array<array-key, mixed>  $form
     */
    public static function card(array $form): string
    {
        $cards = '';
        foreach (['4242 4242 4242 4242' => 'Pays', '4000 0025 0000 3155' => 'Asks to authenticate', '4000 0000 0000 0002' => 'Is declined', '4000 0000 0000 9995' => 'Has too little money'] as $number => $what) {
            $cards .= "<button type=\"button\" data-card=\"{$number}\"><span>".self::in($what)."</span><span dir=\"ltr\">{$number}</span></button>";
        }

        return self::field('Card number', 'number', self::text($form, 'number'), ['inputmode' => 'numeric', 'autocomplete' => 'off', 'data-late' => 1])
            .'<div class="pair">'.self::field('Expiry date', 'expiry', self::text($form, 'expiry'), ['autocomplete' => 'off', 'placeholder' => '12/34', 'data-late' => 1])
            .self::field('Security code', 'cvc', self::text($form, 'cvc'), ['inputmode' => 'numeric', 'autocomplete' => 'off', 'maxlength' => 4, 'data-late' => 1]).'</div>'
            .'<details><summary>'.self::in('Fill in a test card')."</summary><div class=\"cards\">{$cards}</div></details>";
    }

    /** @param  array<array-key, mixed>  $values */
    public static function hidden(array $values, string $inside = ''): string
    {
        $written = '';
        foreach ($values as $name => $value) {
            $full = $inside === '' ? (string) $name : "{$inside}[{$name}]";
            $written .= is_array($value) ? self::hidden($value, $full) : (is_scalar($value) ? '<input type="hidden" name="'.self::e($full).'" value="'.self::e((string) $value).'">' : '');
        }

        return $written;
    }

    /** @param  array<array-key, mixed>  $hidden */
    public static function button(string $text, string $do, array $hidden = [], bool $isMain = false): string
    {
        return '<form method="post">'.self::hidden($hidden).'<button name="do" value="'.self::e($do).'"'.($isMain ? ' class="main"' : '').'>'.self::e(Words::in($text)).'</button></form>';
    }

    /** What stands at a path, or an empty text. */
    public static function text(mixed $values, string $path): string
    {
        $value = is_array($values) ? Tree::get($values, $path) : null;

        return is_scalar($value) ? trim((string) $value) : '';
    }

    public static function number(mixed $values, string $path): int
    {
        $value = is_array($values) ? Tree::get($values, $path) : null;

        return is_numeric($value) ? (int) $value : 0;
    }

    public static function money(int $amount, string $currency): string
    {
        return Words::amount(ChargeLimits::written($amount, $currency).(ChargeLimits::hasSign($currency) ? '' : ' '.strtoupper($currency)));
    }

    public static function date(int $time): string
    {
        return Words::date($time);
    }

    /** @param  mixed  $recurring  As a price has it, such as "per month" or "every 3 months". */
    public static function interval(mixed $recurring): string
    {
        $unit = self::text($recurring, 'interval');
        $count = self::number($recurring, 'interval_count');

        return $unit === '' ? '' : ($count > 1 ? Words::in("every {count} {$unit}s", ['count' => $count]) : Words::in("per {$unit}"));
    }

    private static function inHeader(string $address): string
    {
        return (string) preg_replace_callback('/[\x00-\x20\x7f-\xff]/', fn (array $byte): string => rawurlencode($byte[0]), $address);
    }
}
