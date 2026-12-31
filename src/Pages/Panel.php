<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Pages;

use JonoBuilds\StripeFake\Server\Answer;
use SensitiveParameter;

/**
 * A page of the control panel of the local server.
 *
 * @internal
 */
final readonly class Panel
{
    public const PATH = '/_fake/panel';

    /** A page that looks again must not take away what the last button said. */
    public const LOOKS = 'x-stripe-fake-looks';

    private const STYLE = <<<'CSS'
        main{max-width:72rem}
        .top{display:flex;flex-wrap:wrap;gap:.5rem 1.5rem;align-items:baseline;justify-content:space-between}
        .top h1{margin:0}
        .top details{margin:0}
        .controls{display:grid;grid-template-columns:minmax(0,1fr);gap:1rem;margin:1rem 0}
        @media(min-width:50rem){.controls{grid-template-columns:repeat(2,minmax(0,1fr))}}
        .controls h2{margin-bottom:.25rem}
        .controls p{margin-bottom:.5rem}
        .line{display:flex;flex-wrap:wrap;gap:.5rem;align-items:flex-end;margin:.75rem 0}
        .line>input,.line>select{flex:1 1 7rem;width:auto;min-width:0}
        .line>.field{flex:1 1 14rem;margin:0}
        ol,ul{margin:0 0 .75rem;padding-inline-start:1.25rem;overflow-wrap:anywhere}
        .tabs{display:flex;flex-wrap:wrap;gap:0 1.5rem;border-bottom:1px solid var(--line);margin:1.5rem 0 1rem}
        .tabs a{padding:.625rem 0;color:var(--soft);text-decoration:none;font-weight:550;border-bottom:3px solid transparent}
        .tabs a:hover{color:var(--ink)}
        .tabs [aria-current]{color:var(--ink);border-color:var(--brand)}
        .scroll{overflow-x:auto;padding:.25rem 1.25rem}
        table{width:100%;min-width:44rem;border-collapse:collapse;font-size:.9375rem;font-variant-numeric:tabular-nums}
        th{text-align:start;color:var(--soft);font-weight:550;font-size:.875rem}
        th,td{padding:.625rem 1rem .625rem 0;border-bottom:1px solid var(--line);vertical-align:top}
        tr:last-child td{border-bottom:0}
        td:last-child,th:last-child{padding-inline-end:0}
        td .actions{margin:0}
        td button,td .button{min-height:2.25rem;padding:.25rem .75rem;white-space:nowrap}
        .id,.soft td{color:var(--soft);font:.8125rem/1.5 ui-monospace,monospace}
        .good{color:var(--brand);font-weight:550}
        .bad{color:var(--bad);font-weight:550}
        pre{overflow:auto;max-height:36rem;margin:0 0 1rem;font:.8125rem/1.5 ui-monospace,monospace;white-space:pre-wrap;overflow-wrap:anywhere}
        .problem ul{margin:.25rem 0 0}
        CSS;

    /** Looks every two seconds, and changes only what is different and not in use. The page works without it. */
    private const SCRIPT = <<<'JS'
        const known=new Map([...document.querySelectorAll('[data-live]')].map(e=>[e.id,e.innerHTML]));const stopped=document.getElementById('stopped');
        const look=async()=>{if(!document.hidden){try{const r=await fetch(location.href,{headers:{'x-stripe-fake-looks':'1'}});if(r.redirected){location.href=r.url;return;}if(!r.ok&&r.status!==404)throw 0;const d=new DOMParser().parseFromString(await r.text(),'text/html');stopped.hidden=true;
        for(const e of document.querySelectorAll('[data-live]')){const n=d.getElementById(e.id);if(!n){location.reload();return;}if(known.get(e.id)===n.innerHTML||(e.contains(document.activeElement)&&document.activeElement.matches('input,select,button'))||e.contains(getSelection().anchorNode)&&!getSelection().isCollapsed)continue;known.set(e.id,n.innerHTML);const open=[...e.querySelectorAll('details')].map(o=>o.open);e.innerHTML=n.innerHTML;e.querySelectorAll('details').forEach((o,i)=>o.open=open[i]??false);}}catch{stopped.hidden=false;}}setTimeout(look,2000);};setTimeout(look,2000);
        JS;

    public function __construct(private string $title, private string $body, private int $status = 200) {}

    /** @param  array{string, bool}|null  $note  What the last button did, and whether that went wrong. */
    public function answer(?array $note): Answer
    {
        $said = $note === null ? '' : '<p class="'.($note[1] ? 'problem" role="alert' : 'notice" role="status').'">'.Html::e($note[0]).'</p>';

        return Html::page("{$this->title} · stripe-fake", '<p id="stopped" class="problem" role="status" hidden>The server does not answer. This is what it showed last.</p>'.$said.$this->body, $this->status, style: self::STYLE, script: self::SCRIPT);
    }

    /** A part that the page keeps up to date. */
    public static function live(string $id, string $html): string
    {
        return "<div id=\"{$id}\" data-live>{$html}</div>";
    }

    /** The name of a key in an address, because a key itself should not get into the history of a browser. */
    public static function idOf(#[SensitiveParameter] string $key): string
    {
        return substr(hash('sha256', $key), 0, 12);
    }

    /** The key of a real account is long, and somebody may see the screen. */
    public static function nameOf(#[SensitiveParameter] string $key): string
    {
        return strlen($key) > 40 ? substr($key, 0, 12).'…'.substr($key, -4) : $key;
    }
}
