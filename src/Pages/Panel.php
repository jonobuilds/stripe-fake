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
        body{font-size:.9375rem}
        main{max-width:84rem;padding:1rem 1.25rem 5rem}
        h1{margin:0;font-size:1.5rem}
        h2{font-size:1rem;margin:2rem 0 .5rem}
        h3{font-size:1rem;margin:0}
        p{max-width:70ch}
        button,.button,input,select{min-height:2.375rem;padding:.375rem .75rem}
        button,.button{background:var(--card);white-space:nowrap;transition:background-color .15s}
        button[aria-busy]{opacity:.6;cursor:progress}
        .quiet{border-color:transparent;background:transparent;color:var(--soft)}
        .actions{margin-top:.625rem;align-items:center}
        .top{position:sticky;top:0;z-index:2;background:var(--card);border-bottom:1px solid var(--line)}
        .bar{max-width:84rem;margin:0 auto;padding:.75rem 1.25rem;display:flex;flex-wrap:wrap;gap:.75rem 2.5rem;align-items:flex-start;justify-content:space-between}
        .name{min-width:0}
        .name>strong{display:block;font-size:1.0625rem;overflow-wrap:anywhere}
        .name p,.tools p,.tools [data-live]#clock{margin:.25rem 0 0;font-size:.8125rem;color:var(--soft);font-variant-numeric:tabular-nums}
        .name p{display:flex;flex-wrap:wrap;gap:0 1rem;align-items:baseline}
        .tools{display:flex;flex-wrap:wrap;gap:.75rem 2.5rem}
        .tools h2{margin:0 0 .25rem;font-size:.8125rem}
        .tools h2 label{font:inherit;margin:0}
        .skips{display:flex}
        .skips form{margin:0}
        .skips form>button,.more>summary{border-radius:0;margin-inline-start:-1px}
        .skips>form:first-child>button{border-radius:.5rem 0 0 .5rem;margin:0}
        .more{position:relative;margin:0}
        .more>summary{list-style:none;border:1px solid var(--edge);border-radius:0 .5rem .5rem 0;min-height:2.375rem;padding:.375rem .75rem;color:inherit;font-weight:550;line-height:1.5}
        .more>summary::-webkit-details-marker{display:none}
        .more[open]>summary,.more>summary:hover{background:var(--tint)}
        .more>form{position:absolute;inset-inline-end:0;top:calc(100% + .5rem);width:19rem;max-width:calc(100vw - 2.5rem);background:var(--card);border:1px solid var(--edge);border-radius:.75rem;padding:1rem;box-shadow:0 .5rem 1.5rem rgb(0 0 0/.15)}
        #outcome{width:17rem;max-width:100%}
        #outcome.set{border-color:var(--brand);background:var(--tint);font-weight:550}
        .restart{margin:0;font-size:inherit}
        .restart summary{padding:0}
        .restart form{margin:.5rem 0 0}
        .desk{display:grid;grid-template-columns:minmax(0,1fr);gap:2rem}
        @media(min-width:58rem){.desk{grid-template-columns:minmax(0,1fr) 19rem;gap:2.5rem}aside{border-inline-start:1px solid var(--line);padding-inline-start:1.5rem}}
        .tabs{border-bottom:1px solid var(--line);margin-bottom:1rem}
        .tabs>div{display:flex;gap:0 1.5rem}
        .tabs a{padding:.625rem 0;color:var(--soft);text-decoration:none;font-weight:550;border-bottom:3px solid transparent;margin-bottom:-1px}
        .tabs a:hover{color:var(--ink)}
        .tabs [aria-current]{color:var(--ink);border-color:var(--brand)}
        .count{color:var(--bad);font-size:.8125rem;margin-inline-start:.25rem;white-space:nowrap}
        .back{margin:0 0 .75rem}
        .who{margin-bottom:1.25rem}
        .who p{margin:.25rem 0 0;overflow-wrap:anywhere}
        .box{padding:1rem 1.25rem;margin-bottom:1rem}
        .box h2{margin:0}
        .box>p:last-child,.box dl{margin-bottom:0}
        .box>details{margin:.5rem 0 0}
        .head{display:flex;flex-wrap:wrap;gap:.25rem 1rem;justify-content:space-between;align-items:baseline;margin-bottom:.25rem;overflow-wrap:anywhere}
        .head+p{margin-bottom:.25rem}
        .card{display:flex;flex-wrap:wrap;gap:.75rem 1.5rem;align-items:center;justify-content:space-between}
        .card p{margin:.125rem 0 0}
        .switch{display:flex}
        .switch form{margin:0}
        .switch form:first-child button{border-radius:.5rem 0 0 .5rem}
        .switch form:last-child button{border-radius:0 .5rem .5rem 0;margin-inline-start:-1px}
        .switch [aria-pressed=true]{background:var(--brand);border-color:var(--brand);color:var(--on)}
        .switch form:last-child [aria-pressed=true]{background:var(--bad);border-color:var(--bad);color:light-dark(#fff,#0b1312)}
        .line{display:flex;flex-wrap:wrap;gap:.5rem;align-items:flex-end;margin-top:.5rem}
        .line>input,.line>select{flex:1 1 5rem;width:auto;min-width:0}
        .line>.field{flex:1 1 12rem;margin:0}
        .plain,.lines,.feed,.feed ul{list-style:none;margin:0;padding:0}
        .to .plain{overflow-wrap:anywhere}
        .lines li{display:flex;gap:1rem;padding:.25rem 0;font-variant-numeric:tabular-nums}
        .scroll{overflow-x:auto;padding:.25rem 1.25rem}
        table{width:100%;border-collapse:collapse;font-variant-numeric:tabular-nums}
        th{text-align:start;color:var(--soft);font-weight:550;font-size:.8125rem}
        th,td{padding:.625rem 1.25rem .625rem 0;border-bottom:1px solid var(--line);vertical-align:top}
        tbody tr{position:relative}
        tbody tr:last-child td{border-bottom:0}
        td:last-child,th:last-child{padding-inline-end:0}
        td.soft{white-space:nowrap}
        td .soft{font-size:.875rem}
        td form{position:relative;z-index:1}
        td button,td .button{min-height:2rem;padding:.25rem .625rem;font-size:.875rem}
        td .actions{margin-top:.375rem}
        .whole{font-weight:550;text-decoration:none;overflow-wrap:break-word}
        .whole::after{content:"";position:absolute;inset:0}
        tr:hover .whole{text-decoration:underline}
        .id{color:var(--soft);font:.8125rem/1.5 ui-monospace,monospace;overflow-wrap:anywhere}
        .mark::before{content:"";display:inline-block;width:.5rem;height:.5rem;border-radius:50%;background:currentColor;margin-inline-end:.4375rem;vertical-align:.0625rem}
        .mark.wait::before{background:transparent;box-shadow:inset 0 0 0 2px currentColor}
        .good{color:var(--brand)}
        .bad{color:var(--bad)}
        .wait{color:var(--ink)}
        .mark{font-weight:550;font-size:.9375rem}
        .filter{display:flex;flex-wrap:wrap;gap:.5rem 1rem;align-items:center;margin:1.25rem 0 .75rem}
        .filter nav{display:flex;gap:1rem}
        .filter nav a{color:var(--soft);text-decoration:none;font-weight:550}
        .filter [aria-current]{color:var(--ink);text-decoration:underline;text-decoration-thickness:2px;text-underline-offset:.375rem}
        .filter form:not([method]){display:flex;gap:.5rem;flex:1 1 16rem}
        aside h2{margin:.625rem 0 .75rem}
        .feed>li{padding:.75rem 0;border-top:1px solid var(--line);font-size:.875rem}
        .feed .by{display:flex;justify-content:space-between;gap:.5rem;margin:0 0 .125rem}
        .feed .by span{color:var(--soft);white-space:nowrap;font-size:.8125rem;font-variant-numeric:tabular-nums}
        .feed p{margin:.125rem 0 0}
        .feed details{margin:0;font-size:.8125rem}
        .feed summary{padding:.125rem 0;color:var(--soft)}
        .types{overflow-wrap:anywhere}
        .fresh{animation:fresh 2s ease-out}
        @keyframes fresh{from{background:var(--tint)}}
        @media(prefers-reduced-motion:reduce){.fresh{animation:none}button{transition:none}}
        .nothing{border:1px dashed var(--edge);border-radius:.75rem;padding:2rem 1.25rem;text-align:center}
        .nothing h2{margin:0 0 .25rem}
        .nothing p{margin:0 auto;color:var(--soft)}
        pre{overflow:auto;max-height:32rem;margin:.5rem 0 0;padding:.75rem;background:var(--bg);border:1px solid var(--line);border-radius:.5rem;font:.8125rem/1.5 ui-monospace,monospace;white-space:pre-wrap;overflow-wrap:anywhere}
        .problem summary{color:inherit;font-weight:550;padding:0}
        .problem ul{margin:.5rem 0 0;padding-inline-start:1.25rem}
        #said{position:fixed;z-index:3;inset-block-end:1.25rem;inset-inline:1.25rem;pointer-events:none;text-align:center}
        #said p{display:inline-block;max-width:40rem;margin:0;padding:.75rem 1.25rem;border-radius:.5rem;background:var(--ink);color:var(--bg);border:0;box-shadow:0 .5rem 1.5rem rgb(0 0 0/.2);text-align:start;pointer-events:auto;overflow-wrap:anywhere}
        #said .problem{background:var(--bad);color:light-dark(#fff,#0b1312)}
        .start{max-width:44rem;margin:3rem auto}
        .start li{margin-bottom:1rem}
        .start ol{padding-inline-start:1.25rem}
        @media(max-width:40rem){.top{position:static}.tools,.tools section{width:100%}.skips form,.more{flex:auto}.skips button{width:100%;padding-inline:.25rem}.more>summary{text-align:center}#outcome{width:100%}.scroll thead{position:absolute;clip-path:inset(50%)}.scroll table,.scroll tbody{display:block}.scroll tr{display:flex;flex-wrap:wrap;gap:.125rem 1rem;padding:.75rem 0;border-bottom:1px solid var(--line)}.scroll tbody tr:last-child{border:0}.scroll td{padding:0;border:0;min-width:0;max-width:100%}.scroll td:first-child{flex:1 0 100%}.scroll td.soft{margin-inline-start:auto;font-size:.875rem}}
        CSS;

    /**
     * Looks every two seconds, and changes only what is different and not in use. A button changes the page in place, so that it does not
     * jump. All of it works without this script too.
     */
    private const SCRIPT = <<<'JS'
        const parts=()=>[...document.querySelectorAll('[data-live]')],known=new Map(parts().map(e=>[e.id,e.innerHTML])),stopped=document.getElementById('stopped'),said=document.getElementById('said');let turn=0,hide=0;
        const quiet=()=>{clearTimeout(hide);if(said.querySelector('[role=status]'))hide=setTimeout(()=>said.replaceChildren(),6000);};
        const use=(d,force)=>{for(const e of parts()){const n=d.getElementById(e.id),a=document.activeElement,s=getSelection();if(!n){location.reload();return;}if(known.get(e.id)===n.innerHTML||(!force&&(e.contains(a)&&a.matches('input,select,button')||!s.isCollapsed&&e.contains(s.anchorNode))))continue;
        const isFeed=e.id==='feed',before=isFeed?new Set([...e.querySelectorAll('.feed>li')].map(l=>l.querySelector('.types').innerHTML)):null,open=[...e.querySelectorAll('details')].map(o=>[o.querySelector('summary').textContent,o.open]),focus=e.contains(a)?[a.name,a.value,a.form?new URLSearchParams(new FormData(a.form)).toString():'',a.id]:null;
        known.set(e.id,n.innerHTML);e.innerHTML=n.innerHTML;if(!isFeed)e.querySelectorAll('details').forEach((o,i)=>{if(open[i]&&open[i][0]===o.querySelector('summary').textContent)o.open=open[i][1];});
        if(before)for(const l of e.querySelectorAll('.feed>li'))if(!before.has(l.querySelector('.types').innerHTML))l.classList.add('fresh');
        if(focus){const f=[...e.querySelectorAll('button,select,input')].find(b=>focus[3]?b.id===focus[3]:b.name===focus[0]&&b.value===focus[1]&&new URLSearchParams(new FormData(b.form)).toString()===focus[2]);if(f)f.focus({preventScroll:true});}}};
        const read=async r=>new DOMParser().parseFromString(await r.text(),'text/html');
        const look=async()=>{const mine=turn;if(!document.hidden){try{const r=await fetch(location.href,{headers:{'x-stripe-fake-looks':'1'}});if(r.redirected){location.href=r.url;return;}if(!r.ok&&r.status!==404)throw 0;const d=await read(r);stopped.hidden=true;if(mine===turn)use(d,false);}catch{stopped.hidden=false;}}setTimeout(look,2000);};
        document.addEventListener('submit',async e=>{const f=e.target,b=e.submitter;if(f.method!=='post'||'whole' in f.dataset)return;e.preventDefault();if(f.dataset.busy)return;f.dataset.busy=1;turn++;b?.setAttribute('aria-busy','true');
        try{const r=await fetch(location.href,{method:'POST',body:new URLSearchParams(new FormData(f,b))});if(!r.ok&&r.status!==404){location.reload();return;}const d=await read(r);said.innerHTML=d.getElementById('said').innerHTML;quiet();use(d,true);f.closest('.more')?.removeAttribute('open');stopped.hidden=true;}catch{stopped.hidden=false;}finally{turn++;delete f.dataset.busy;b?.removeAttribute('aria-busy');}});
        document.addEventListener('change',e=>{if('now' in e.target.dataset)e.target.form.requestSubmit();});
        document.addEventListener('click',e=>{for(const m of document.querySelectorAll('.more[open]'))if(!m.contains(e.target))m.open=false;});
        document.addEventListener('keydown',e=>{const m=e.key==='Escape'&&document.querySelector('.more[open]');if(m){m.open=false;m.querySelector('summary').focus();}});
        quiet();setTimeout(look,2000);
        JS;

    /** @param  string  $top  What stays in sight. */
    public function __construct(private string $title, private string $body, private int $status = 200, private string $top = '') {}

    /** @param  array{string, bool}|null  $note  What the last button did, and whether that went wrong. */
    public function answer(?array $note): Answer
    {
        $said = $note === null ? '' : '<p class="'.($note[1] ? 'problem" role="alert' : 'notice" role="status').'">'.Html::e($note[0]).'</p>';

        return Html::page("{$this->title} · stripe-fake", '<p id="stopped" class="problem" role="status" hidden>The server does not answer. This is what it showed last.</p>'.$this->body.'<div id="said">'.$said.'</div>', $this->status, style: self::STYLE, script: self::SCRIPT,
            top: '<header class="top"><div class="bar">'.($this->top === '' ? '<div class="name"><strong>stripe-fake</strong><p>A Stripe on your computer. No real money moves.</p></div>' : $this->top).'</div></header>');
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
