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
        :root{--bg:light-dark(#fff,#111917);--card:light-dark(#fff,#111917);--side:light-dark(#f3f5f1,#18221f);--ink:light-dark(#14211f,#e8efeb);--soft:light-dark(#52605c,#a3b2ac);--line:light-dark(#dce2dc,#2b3834);--edge:light-dark(#7d8a85,#70817a);--brand:light-dark(#0a6a5c,#62d3b6);--tint:light-dark(#dff1ea,#1d3d35);--bad:light-dark(#b3261e,#ff9d92);--on:light-dark(#fff,#0d1614);--deep:light-dark(#0f2f2a,#0a211d);--mint:#9ff0d6;--pale:#cfe2dc}
        body{font-size:.9375rem;line-height:1.45;display:flex;flex-direction:column;min-height:100vh}
        main{width:100%;max-width:none;padding:0;flex:1;display:flex;flex-direction:column}
        h2{margin:0;font-size:1.375rem;line-height:1.3;letter-spacing:-.01em;overflow-wrap:anywhere}
        h3{margin:0;font-size:1rem}
        p{margin:0;max-width:70ch}
        .soft{font-size:.9375rem}
        button,.button,input,select{min-height:2.75rem;padding:.375rem .875rem}
        button,.button{background:var(--bg);white-space:nowrap;transition:background-color .15s}
        button[aria-busy]{opacity:.6;cursor:progress}
        .main{background:var(--brand);font-weight:600}
        .main:hover{background:var(--brand)}
        .quiet{border-color:transparent;background:transparent;color:var(--soft);text-decoration:underline;text-underline-offset:.2em;padding-inline:0}
        .top{background:var(--deep);color:#fff;padding:1rem 1.75rem 1.25rem}
        .top :focus-visible,.dark :focus-visible{outline-color:#fff}
        .bar{display:flex;flex-wrap:wrap;gap:.375rem .875rem;align-items:center;margin-bottom:.875rem;color:var(--pale)}
        .bar h1{margin:0;font-size:1.125rem;color:#fff}
        .bar a,.top .soft{color:var(--pale)}
        .keys{margin-inline-start:auto;display:flex;flex-wrap:wrap;gap:0 1rem;align-items:center;overflow-wrap:anywhere}
        .demo{padding:.375rem .875rem;border-radius:.5rem;background:#ffe08a;color:#2b2200}
        .demo strong{font-weight:600;margin-inline-end:.375rem}
        .bar .demo a{color:inherit}
        .flow{display:grid;grid-template-columns:auto repeat(3,minmax(9rem,1fr)) minmax(0,auto);gap:.75rem}
        .flow>*{min-height:4rem;padding:.5rem 1rem;border-radius:.625rem;display:flex;min-width:0}
        .flow strong{display:block;font-weight:600;font-size:1.0625rem}
        .flow span span,.end span{font-size:.875rem;overflow-wrap:anywhere}
        .end{border:1px solid #54766d;flex-direction:column;justify-content:center;max-width:17.5rem}
        .end span{color:var(--pale)}
        .flow a{justify-content:space-between;align-items:center;gap:.75rem;background:rgb(255 255 255/.1);color:#fff;text-decoration:none;transition:background-color .15s}
        .flow a:hover{background:rgb(255 255 255/.18)}
        .flow [aria-current]{background:var(--mint)!important;color:#0d2a25}
        .flow svg{flex-shrink:0;fill:none;stroke:currentColor;stroke-width:2;stroke-linecap:round;stroke-linejoin:round}
        .desk{flex:1;display:grid;grid-template-columns:minmax(0,1fr) minmax(0,27.5rem)}
        header:not(.top){padding:1.375rem 1.75rem 1rem;display:flex;flex-direction:column;gap:.875rem}
        header h2+p{color:var(--soft);margin-top:-.75rem}
        header details{margin:0}
        .line{display:flex;flex-wrap:wrap;gap:.5rem .75rem;align-items:center}
        .line form{margin:0}
        header .line>form:last-child:not(.find,:first-child){margin-inline-start:auto}
        .line select{width:auto;max-width:100%;min-width:12rem;font-weight:600}
        .filters{display:flex;flex-wrap:wrap;gap:.5rem}
        .filters a{display:inline-flex;align-items:center;min-height:2.75rem;padding:0 1rem;border:1px solid var(--edge);border-radius:1.375rem;color:var(--ink);font-weight:600;text-decoration:none}
        .filters a:hover{background:var(--tint)}
        .filters [aria-current]{background:var(--ink)!important;border-color:var(--ink);color:var(--bg)}
        .find{display:flex;gap:.5rem;flex:0 1 19rem;min-width:0}
        .find input{min-width:0}
        .rows{list-style:none;margin:0;padding:0}
        .rows li{display:flex;gap:.375rem 1rem;align-items:center;padding:.5rem 1.75rem;border-top:1px solid var(--line)}
        .rows li:last-child{border-bottom:1px solid var(--line)}
        .rows a{flex:1 1 16rem;min-width:0;min-height:3.25rem;display:flex;flex-direction:column;justify-content:center;color:inherit;text-decoration:none;overflow-wrap:anywhere}
        .rows a:hover strong{text-decoration:underline;text-underline-offset:.2em}
        .rows strong{font-weight:600}
        .rows a span{color:var(--soft);font-size:.875rem}
        .rows .mark{flex:0 0 8rem}
        .rows form{margin:0}
        .rows li:has(form) .mark{flex-basis:7rem}
        .list>[data-live]>.rows li:not(:has(form)) .mark{padding-inline-end:0}
        .chosen{background:var(--tint)}
        .mark{font-weight:600}
        .good{color:var(--brand)}
        .bad{color:var(--bad)}
        .mark.soft{color:var(--soft);font-weight:400}
        .timeline{list-style:none;margin:0;padding:.25rem 1.75rem 2rem}
        .timeline>li{position:relative;padding:0 0 1.5rem 1.875rem}
        .timeline>li::before{content:"";box-sizing:border-box;position:absolute;left:0;top:.25rem;width:.875rem;height:.875rem;border-radius:50%;background:var(--brand)}
        .timeline>li:not(:last-child)::after{content:"";position:absolute;left:.375rem;top:1.375rem;bottom:0;border-left:2px solid var(--line)}
        .timeline>.wrong::before{background:var(--bad)}
        .timeline>.next::before{background:var(--bg);border:2px dashed var(--edge)}
        .timeline>.next::after{border-left:2px dashed var(--edge)!important}
        .when{display:block;color:var(--soft);font-size:.875rem;font-variant-numeric:tabular-nums}
        .timeline>li>strong{display:block;font-size:1.0625rem;font-weight:600;overflow-wrap:anywhere}
        .timeline .rows{margin-top:.625rem;border:1px solid var(--line);border-radius:.625rem;overflow:hidden}
        .timeline .rows li{padding:.125rem .875rem;border:0}
        .timeline .rows li+li{border-top:1px solid var(--line)}
        .timeline .rows strong{font-weight:400}
        .timeline .rows .mark{flex:none}
        .timeline details{margin:.25rem 0 0;font-size:.875rem}
        .timeline details .rows{margin-top:.25rem}
        .actions{align-items:center;margin-top:.625rem}
        aside{background:var(--side);border-inline-start:1px solid var(--line)}
        .side{position:sticky;top:0;max-height:100vh;overflow-y:auto;padding:1.375rem 1.75rem 2rem}
        .side>div,.detail{display:flex;flex-direction:column;gap:1rem}
        .side form{margin:0}
        .side h2+p{margin-top:-.75rem}
        .side .actions{margin:0}
        .side form>.soft{font-size:.875rem;margin-top:.25rem}
        .side .line{flex-wrap:nowrap}
        .side .line select{flex:1;min-width:0;font-weight:400}
        .side .line input{flex:1;min-width:0}
        .close{align-self:flex-start;display:inline-flex;align-items:center;min-height:2.75rem;margin:-.625rem 0;font-weight:600;text-decoration:none}
        .detail h2{font-size:1.25rem;outline:none}
        .detail h3+*{margin-top:-.375rem}
        .choices{list-style:none;margin:0;padding:0;border:1px solid var(--line);border-radius:.625rem;overflow:hidden;background:var(--bg)}
        .choices li+li{border-top:1px solid var(--line)}
        .choices button{width:100%;min-height:3.625rem;padding:.5rem 1rem;border:0;border-radius:0;flex-direction:column;align-items:flex-start;justify-content:center;text-align:start;white-space:normal;font-weight:400;outline-offset:-3px}
        .choices strong{font-weight:600}
        .choices span{color:var(--soft);font-size:.875rem}
        .answer{border:1px solid var(--line);border-radius:.5rem;background:var(--bg);overflow:hidden}
        .answer p{padding:.625rem .875rem;display:flex;justify-content:space-between;gap:.75rem;max-width:none;overflow-wrap:anywhere}
        .answer p+p{padding-top:0}
        .answer pre{border:0;border-top:1px solid var(--line);border-radius:0;margin:0}
        .hint{background:var(--tint);border-radius:.5rem;padding:.75rem .875rem}
        .to{display:flex;flex-wrap:wrap;gap:.75rem;align-items:flex-end;margin:0}
        .to>div:first-child{flex:3 1 15rem}
        .to>div{flex:1 1 8rem}
        .plain{list-style:none;margin:0 0 .75rem;padding:0;overflow-wrap:anywhere}
        .note{padding:1rem 1.75rem;color:var(--soft)}
        .nothing{padding:1rem 1.75rem 2rem}
        .side .nothing{padding:0}
        .nothing h2{font-size:1.0625rem}
        .nothing p{color:var(--soft)}
        pre{margin:0;padding:.75rem .875rem;background:var(--bg);border:1px solid var(--line);border-radius:.5rem;font:.8125rem/1.5 ui-monospace,monospace;white-space:pre-wrap;overflow-wrap:anywhere}
        .detail>.short+.whole{display:flex;flex-direction:column-reverse;margin-top:-.75rem}
        .whole summary{font-weight:600;list-style:none;padding:.625rem 0}
        .whole summary::-webkit-details-marker{display:none}
        .short:has(+[open]){display:none}
        .short+.whole[open]{margin-top:-.375rem!important}
        .problem{margin:1rem 1.75rem 0}
        .problem summary{color:inherit;font-weight:600;padding:0}
        .problem ul{margin:.5rem 0 0;padding-inline-start:1.25rem}
        #said{position:sticky;z-index:3;bottom:0;background:var(--ink);color:var(--bg);font-weight:500;overflow-wrap:anywhere}
        #said p{margin:0;max-width:none;border:0;border-radius:0;background:none;color:inherit;padding:.875rem 1.75rem}
        #said .problem{background:var(--bad);color:light-dark(#fff,#0d1614)}
        .keyed{width:100%;max-width:44rem;margin:0 auto;padding:3rem 1.75rem}
        .keyed .rows{margin-top:1.5rem}
        body:has(.dark){background:var(--deep)}
        .dark{flex:1;display:flex;color:#fff;font-size:1.0625rem;line-height:1.5}
        .start{width:100%;max-width:70rem;margin:auto;padding:3rem 1.75rem;display:flex;flex-direction:column;gap:2.5rem}
        .start h1{margin:0;max-width:18ch;font-size:clamp(2rem,6vw,2.75rem);line-height:1.1;letter-spacing:-.03em;text-wrap:balance}
        .start h1+p{margin:1rem 0 1.375rem;color:var(--pale)}
        .start h2{margin-bottom:.875rem}
        .start p,.start label,.start span,.start summary{color:var(--pale)}
        .start label,.start p{font-size:1rem;font-weight:400}
        .start ol{list-style:none;margin:0;padding:0;display:grid;grid-template-columns:repeat(auto-fit,minmax(min(17.5rem,100%),1fr));gap:1rem}
        .start li{display:flex;flex-direction:column;gap:.375rem;padding:1.25rem 1.375rem;border-radius:.75rem;background:#1d443d}
        .start li strong{font-size:1.1875rem;line-height:1.3}
        .start li span,.start .line span{font-size:1rem}
        .start input,.start pre,.start code{background:#1d443d;border-color:#7fa399;color:#fff}
        .start code{padding:.125rem .375rem;border-radius:.25rem}
        .start input{flex:1 1 15rem;min-width:0;font-family:ui-monospace,monospace}
        .start pre{margin:.5rem 0;font-size:1rem;border:0;padding:.75rem 1rem}
        .start button{border-color:var(--mint);background:transparent;color:#fff;min-height:3rem;padding:0 1.25rem;font-weight:600}
        .start button:hover{background:#1d443d}
        .start .main,.start .main:hover{background:var(--mint);color:#0d2a25}
        .start details{margin:.5rem 0 0}
        .start .two{gap:1.5rem 2rem}
        @media(min-width:50rem){.start .two{grid-template-columns:1fr 1fr}}
        @media(prefers-reduced-motion:reduce){button,.flow a{transition:none}}
        @media(max-width:60rem){.desk{grid-template-columns:minmax(0,1fr)}aside{border-inline-start:0;border-top:1px solid var(--line)}.side{position:static;max-height:none}.desk:has(.detail) .list{display:none}}
        @media(max-width:40rem){.top,header:not(.top),.rows li,.timeline,.side,.nothing,.note,#said p,.keyed,.start{padding-inline:1rem}.problem{margin-inline:1rem}.end,.flow svg{display:none}.flow{grid-template-columns:repeat(3,minmax(0,1fr));gap:.5rem}.flow>*{padding:.5rem .75rem}.flow strong{font-size:1rem}.keys{margin:0}.rows li{flex-wrap:wrap}.rows a{flex-basis:100%}.rows form{margin-inline-start:auto}.timeline .rows a{flex-basis:10rem}.find{flex:1 1 100%}}
        CSS;

    /**
     * Looks every two seconds, and changes only what is different and not in use. A button or a link changes the page in place, so that a
     * list does not jump. All of it works without this script too.
     */
    private const SCRIPT = <<<'JS'
        const parts=()=>[...document.querySelectorAll('[data-live]')],known=new Map(parts().map(e=>[e.id,e.innerHTML])),stopped=document.getElementById('stopped'),said=document.getElementById('said'),base=location.pathname.split('/').slice(0,4).join('/');let turn=0,hide=0,next=0;
        const quiet=()=>{clearTimeout(hide);if(said.querySelector('[role=status]'))hide=setTimeout(()=>said.replaceChildren(),8000);};
        const mark=b=>b&&[b.localName,b.id||b.getAttribute('href')||b.value||'',b.form?new URLSearchParams(new FormData(b.form)).toString():''].join(' ');
        const use=(d,force)=>{for(const e of parts()){const n=d.getElementById(e.id),a=document.activeElement,s=getSelection();if(!n){location.reload();return;}if(known.get(e.id)===n.innerHTML||(!force&&(e.contains(a)&&a.matches('input,select')||!s.isCollapsed&&e.contains(s.anchorNode))))continue;
        const open=new Set([...e.querySelectorAll('details[open]')].map(o=>o.parentElement.querySelector('strong')?.textContent+o.querySelector('summary').textContent)),focus=e.contains(a)?mark(a):null,typed=[...e.querySelectorAll('input[id]')].filter(i=>i.value!==i.defaultValue).map(i=>[i.id,i.value]);
        known.set(e.id,n.innerHTML);e.innerHTML=n.innerHTML;for(const o of e.querySelectorAll('details'))if(open.has(o.parentElement.querySelector('strong')?.textContent+o.querySelector('summary').textContent))o.open=true;
        if(!force)for(const [id,value] of typed){const i=document.getElementById(id);if(i)i.value=value;}
        if(focus){const f=[...e.querySelectorAll('a,button,select,input')].find(b=>mark(b)===focus);if(f)f.focus({preventScroll:true});}}};
        const read=async r=>new DOMParser().parseFromString(await r.text(),'text/html'),soon=ms=>{clearTimeout(next);next=setTimeout(look,ms);};
        const look=async()=>{const mine=turn;if(!document.hidden){try{const r=await fetch(location.href,{headers:{'x-stripe-fake-looks':'1'}});if(mine===turn){if(r.redirected){location.href=r.url;return;}if(!r.ok&&r.status!==404)throw 0;const d=await read(r);stopped.hidden=true;if(mine===turn)use(d,false);}}catch{if(mine===turn)stopped.hidden=false;}}if(mine===turn)soon(2000);};
        const go=async(url,isBack)=>{const mine=++turn,was=location.href;try{const r=await fetch(url);const d=await read(r);if(mine!==turn)return;if(!d.querySelector('.desk')){location.href=url;return;}if(!isBack)history.pushState(null,'',url);document.title=d.title;use(d,true);
        const h=document.querySelector('.detail h2'),tab=u=>new URL(u,was).pathname.split('/')[4];if(h&&!isBack){h.focus({preventScroll:true});if(matchMedia('(max-width:60rem)').matches)h.scrollIntoView({block:'center'});else document.querySelector('.side').scrollTop=0;}else if(!isBack&&tab(was)!==tab(url))scrollTo(0,0);}catch{location.href=url;return;}soon(2000);};
        document.addEventListener('submit',async e=>{const f=e.target,b=e.submitter;if('whole' in f.dataset)return;if(f.method!=='post'){e.preventDefault();const u=new URL(f.getAttribute('action')||location.pathname,location.href);u.search=new URLSearchParams(new FormData(f));go(u.href);return;}e.preventDefault();if(f.dataset.busy)return;f.dataset.busy=1;const mine=++turn;b?.setAttribute('aria-busy','true');
        try{const r=await fetch(location.href,{method:'POST',body:new URLSearchParams(new FormData(f,b))});if(!r.ok&&r.status!==404){location.reload();return;}const d=await read(r);if(!d.querySelector('.desk')){location.href=r.url;return;}said.innerHTML=d.getElementById('said').innerHTML;quiet();if(mine===turn)use(d,true);stopped.hidden=true;}catch{stopped.hidden=false;}finally{delete f.dataset.busy;b?.removeAttribute('aria-busy');if(mine===turn)soon(400);}});
        document.addEventListener('change',e=>{if('now' in e.target.dataset)e.target.form.requestSubmit();});
        document.addEventListener('click',e=>{const a=e.target.closest('a[href]');if(!a||e.button||e.metaKey||e.ctrlKey||e.shiftKey||e.altKey||!document.querySelector('.desk')||!a.pathname.startsWith(base+'/')||a.origin!==location.origin)return;e.preventDefault();go(a.href);});
        addEventListener('popstate',()=>go(location.href,true));
        quiet();soon(2000);
        JS;

    /** @param  string  $top  What stands above it. */
    public function __construct(private string $title, private string $body, private int $status = 200, private string $top = '', private string $class = '') {}

    /** @param  array{string, bool}|null  $note  What the last button did, and whether that went wrong. */
    public function answer(?array $note): Answer
    {
        $said = $note === null ? '' : '<p class="'.($note[1] ? 'problem" role="alert' : 'notice" role="status').'">'.Html::e($note[0]).'</p>';

        return Html::page("{$this->title} · stripe-fake", '<p id="stopped" class="problem" role="status" hidden>The server does not answer. This is what it showed last.</p>'.($this->class === '' ? $this->body : "<div class=\"{$this->class}\">{$this->body}</div>").'<div id="said">'.$said.'</div>', $this->status, style: self::STYLE, script: self::SCRIPT,
            top: $this->top === '' ? '' : "<header class=\"top\">{$this->top}</header>");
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
