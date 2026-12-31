<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Pages;

use JonoBuilds\StripeFake\Server\Server;

/**
 * What the control panel shows before it is about one key.
 *
 * @internal
 */
final class PanelStart
{
    /** What this is for, how it works, and how an application gets here. */
    public static function page(string $address, string $webhooks, string $token): Panel
    {
        $steps = '';
        foreach ([
            'Your app talks to stripe-fake' => 'It runs on your computer and answers as Stripe does.',
            'It sends webhooks back' => 'After each payment, renewal or change, signed as Stripe signs them.',
            'You follow and repeat them here' => 'See each customer’s timeline and your app’s errors. Fix your code, then press Send again.',
        ] as $title => $text) {
            $steps .= "<li><strong>{$title}</strong><span>{$text}</span></li>";
        }
        $hidden = Html::hidden(['token' => $token]);

        return new Panel('Control panel', '<div class="start"><div><h1>Test your webhooks without waiting for Stripe</h1><p>See every webhook your app gets and how it answered. Fix your code, send it again, and make renewals and declined cards happen when you want them. No real money moves.</p>'
            .'<form class="line" method="post" data-whole>'.$hidden.'<button class="main" name="do" value="example">Try an example</button><span>With made-up customers, before you connect your own app</span></form></div>'
            .'<section><h2>How it works</h2><ol>'.$steps.'</ol></section>'
            .'<section><h2>Connect your app</h2><div class="two"><form method="post" data-whole>'.$hidden.'<label for="url">Where does your app take webhooks?</label><div class="line"><input id="url" name="url" type="url" value="'.Html::e($webhooks).'" placeholder="http://localhost:3000/stripe/webhook" required><button name="do" value="forward">Save</button></div>'
            .'<details><summary>Signed with '.Server::SECRET.'</summary><label for="secret">Another signing secret</label><input id="secret" name="secret" autocomplete="off"></details></form>'
            .'<div><p>Use this as the address of Stripe, with any key like <code>sk_test_shop</code>. It doesn’t have to be a real one.</p><pre>'.Html::e($address).'</pre>'.Panel::live('keys', '<p>Waiting for your app. This page opens by itself with its first request.</p>').'</div></div></section></div>', class: 'dark');
    }

    /** @param  array<string, int>  $keys  How many events each has. */
    public static function keys(array $keys): Panel
    {
        $rows = '';
        foreach (array_slice(array_reverse($keys, true), 0, 200, true) as $key => $events) {
            $rows .= '<li><a href="'.Panel::PATH.'/'.Panel::idOf((string) $key).'"><strong>'.Html::e(Panel::nameOf((string) $key)).'</strong><span>'.$events.' events</span></a></li>';
        }

        return new Panel('Control panel', '<div class="keyed"><h1>Which key?</h1><p>Each has a Stripe of its own. The newest is at the top.</p>'.Panel::live('keys', "<ul class=\"rows\">{$rows}</ul>").'</div>');
    }
}
