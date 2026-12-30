/*
 * The stand-in for Stripe's JavaScript that the local server of stripe-fake serves. It takes test cards only, and no real money moves.
 *
 * An element has the names of its fields, its labels and its events from Stripe, so that one browser test fits both. It looks plain, like
 * the other pages of stripe-fake. What it does not know fails with a message instead of doing nothing.
 */
(() => {
    'use strict';

    const RELEASE = '__RELEASE__';
    const loadedFrom = document.currentScript && document.currentScript.src ? new URL(document.currentScript.src) : null;
    // A test can also answer the requests to js.stripe.com with this script, and then only the server knows where it is.
    const SERVER = loadedFrom && /^https?:$/.test(loadedFrom.protocol) && !/(^|\.)stripe\.com$/.test(loadedFrom.hostname) ? loadedFrom.origin : '__SERVER__';
    const COUNTRIES = '__COUNTRIES__'.split(' ');
    const STATES = {
        US: 'AL Alabama,AK Alaska,AZ Arizona,AR Arkansas,CA California,CO Colorado,CT Connecticut,DE Delaware,DC District of Columbia,FL Florida,GA Georgia,HI Hawaii,ID Idaho,IL Illinois,IN Indiana,IA Iowa,KS Kansas,KY Kentucky,LA Louisiana,ME Maine,MD Maryland,MA Massachusetts,MI Michigan,MN Minnesota,MS Mississippi,MO Missouri,MT Montana,NE Nebraska,NV Nevada,NH New Hampshire,NJ New Jersey,NM New Mexico,NY New York,NC North Carolina,ND North Dakota,OH Ohio,OK Oklahoma,OR Oregon,PA Pennsylvania,RI Rhode Island,SC South Carolina,SD South Dakota,TN Tennessee,TX Texas,UT Utah,VT Vermont,VA Virginia,WA Washington,WV West Virginia,WI Wisconsin,WY Wyoming',
        CA: 'AB Alberta,BC British Columbia,MB Manitoba,NB New Brunswick,NL Newfoundland and Labrador,NT Northwest Territories,NS Nova Scotia,NU Nunavut,ON Ontario,PE Prince Edward Island,QC Quebec,SK Saskatchewan,YT Yukon',
    };
    const WITH_REGION = 'AE AU BR CN ES HK ID IE IN IT JP KR MX MY TH'.split(' ');
    const WITHOUT_POSTCODE = 'AE AG AO AW BF BI BJ BO BS BW BZ CD CF CG CI CM DJ DM ER FJ GA GD GH GM GQ GY HK IE JM KE KI KM KN KP LC ML MO MR MS MU MW NR NU PA QA RW SB SC SL SO SR ST SY TF TG TK TO TT TV TZ UG VU YE ZW'.split(' ');
    const NAMES = {
        card: 'Card', us_bank_account: 'US bank account', bacs_debit: 'Bacs Direct Debit', sepa_debit: 'SEPA Direct Debit', amazon_pay: 'Amazon Pay', bancontact: 'Bancontact', eps: 'EPS',
        ideal: 'iDEAL', klarna: 'Klarna', p24: 'Przelewy24', pay_by_bank: 'Pay by Bank', paypal: 'PayPal', revolut_pay: 'Revolut Pay', twint: 'TWINT',
    };

    class IntegrationError extends Error {
        constructor(message) {
            super(message);
            this.name = 'IntegrationError';
        }
    }

    const refuse = (message) => {
        throw new IntegrationError(message);
    };
    const isMap = (value) => value !== null && typeof value === 'object' && !Array.isArray(value);
    const validation = (code, message) => ({type: 'validation_error', code, message});
    /** Without what is empty, however deep. */
    const filled = (value) => {
        if (!isMap(value)) {
            return value === '' || value === null ? undefined : value;
        }
        const kept = Object.entries(value).map(([name, one]) => [name, filled(one)]).filter(([, one]) => one !== undefined);

        return kept.length === 0 ? undefined : Object.fromEntries(kept);
    };
    const merged = (...all) => all.reduce((result, one) => {
        for (const [name, value] of Object.entries(one || {})) {
            result[name] = isMap(value) && isMap(result[name]) ? merged(result[name], value) : value;
        }

        return result;
    }, {});

    /* ---------------------------------------------------------------- What stands on the page */

    const h = (tag, attributes = {}, ...children) => {
        const node = document.createElement(tag);
        for (const [name, value] of Object.entries(attributes)) {
            if (name.startsWith('on')) {
                node.addEventListener(name.slice(2), value);
            } else if (value !== undefined && value !== null && value !== false) {
                node.setAttribute(name, value === true ? '' : value);
            }
        }
        node.append(...children.flat().filter((child) => child !== null && child !== undefined));

        return node;
    };

    const STYLE = `
        :root{color-scheme:light;--brand:#0a6259;--ink:#142422;--soft:#465a57;--card:#fff;--edge:#7d918e;--line:#d5e0de;--bad:#a3231a;--tint:#d9efeb;--radius:.5rem;--space:.25rem;--font:ui-sans-serif,system-ui,sans-serif;--size:16px}
        *{box-sizing:border-box}
        html,body{margin:0;background:transparent;overflow:hidden}
        .root{font:var(--size)/1.4 var(--font);color:var(--ink);padding:4px}
        .root.bare{padding:0}
        .Label{display:block;font-size:.875em;font-weight:550;margin:0 0 var(--space)}
        .field{margin:0 0 calc(var(--space)*3);min-width:0}
        .Input{font:inherit;color:inherit;width:100%;min-height:2.75em;padding:.5em .75em;border:1px solid var(--edge);border-radius:var(--radius);background:var(--card)}
        .Input[aria-invalid=true]{border-color:var(--bad)}
        .Input:focus,button:focus-visible,[role=button]:focus-visible,summary:focus-visible{outline:3px solid var(--brand);outline-offset:1px}
        .Error{color:var(--bad);font-size:.875em;margin:var(--space) 0 0}
        .Error:empty{display:none}
        .pair{display:grid;grid-template-columns:repeat(auto-fit,minmax(8em,1fr));gap:0 calc(var(--space)*3)}
        .soft{color:var(--soft);font-size:.875em;margin:0 0 calc(var(--space)*3)}
        .tabs{display:flex;flex-wrap:wrap;gap:calc(var(--space)*2);margin:0 0 calc(var(--space)*4)}
        button,.Tab{font:inherit;color:inherit;background:var(--card);border:1px solid var(--edge);border-radius:var(--radius);min-height:2.75em;padding:.5em .75em;cursor:pointer}
        .Tab[aria-selected=true],.Tab--selected{border-color:var(--brand);background:var(--tint)}
        .AccordionItem{border:1px solid var(--line);border-radius:var(--radius);background:var(--card);margin:0 0 calc(var(--space)*2);padding:0 calc(var(--space)*3)}
        .AccordionItem>[role=button]{display:flex;align-items:center;gap:.625em;min-height:2.75em;cursor:pointer;font-weight:550}
        .AccordionItem>[role=button]::before{content:"";width:1em;height:1em;border:1px solid var(--edge);border-radius:50%;flex-shrink:0}
        .AccordionItem>[role=button][aria-expanded=true]::before{border:.3em solid var(--brand)}
        [hidden]{display:none!important}
        .choice{display:flex;gap:.625em;align-items:flex-start;font-size:.9375em;margin:0 0 calc(var(--space)*3);cursor:pointer}
        .choice input{width:1.125em;height:1.125em;margin:.1em 0 0;accent-color:var(--brand);flex-shrink:0}
        details{font-size:.875em;color:var(--soft);margin:0}
        summary{cursor:pointer;color:var(--brand);padding:.25em 0}
        .cards{display:grid;gap:.375em;padding:.25em 0}
        .cards button{display:flex;justify-content:space-between;gap:1em;min-height:2.25em;text-align:left;font-variant-numeric:tabular-nums}
        .line{display:flex;align-items:center;gap:.5em;min-height:1.4em}
        .line input,.bare>input{font:inherit;line-height:1.2;color:inherit;border:0;padding:0;margin:0;background:transparent;outline:0;min-width:0;width:100%;height:1.4em}
        .line input[aria-invalid=true],.bare>input[aria-invalid=true]{color:var(--bad)}
        .line input[name=cardnumber]{flex:1 1 11em}
        .line input[name=exp-date]{flex:0 0 4.25em}
        .line input[name=cvc]{flex:0 0 2.5em}
        .line input[name=postal]{flex:0 0 3.5em}
        .dialog{position:fixed;inset:0;display:grid;place-items:center;background:rgb(11 19 18/.6)}
        .dialog iframe{width:min(26rem,calc(100vw - 2rem));height:16rem;border:0;border-radius:.75rem;background:#fff}
        .question{font:16px/1.5 var(--font);color:var(--ink);padding:1.5rem}
        .question h1{font-size:1.25rem;line-height:1.25;margin:0 0 .75rem}
        .question .actions{display:flex;gap:.5rem;margin:1rem 0 0}
        .question .main{background:var(--brand);border-color:var(--brand);color:#fff}`;

    const VARIABLES = {
        colorPrimary: '--brand', colorText: '--ink', colorTextSecondary: '--soft', colorBackground: '--card', colorDanger: '--bad', borderRadius: '--radius', spacingUnit: '--space', fontFamily: '--font', fontSizeBase: '--size',
    };
    const NIGHT = {'--ink': '#e4eeec', '--soft': '#a9bbb8', '--card': '#17211f', '--edge': '#647875', '--line': '#273634', '--brand': '#6fd6c6', '--bad': '#ff9d94', '--tint': '#143b37'};

    let frames = 0;

    /**
     * An iframe like the one that Stripe puts around its fields. This one is of the same origin, because what is inside belongs to a test.
     * Its styles are set by script, so that the Content-Security-Policy of the page does not stop them.
     */
    class Frame {
        constructor(title, content, look = () => {}) {
            this.content = content;
            this.look = look;
            this.node = h('iframe', {
                name: `__privateStripeFrame${++frames}`, title, role: 'presentation', allow: 'payment *', scrolling: 'no', srcdoc: '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"></head><body></body></html>',
            });
            Object.assign(this.node.style, {border: '0', margin: '0', padding: '0', width: '100%', display: 'block', height: '1.4em', colorScheme: 'light'});
            this.loaded = new Promise((resolve) => {
                this.node.addEventListener('load', () => {
                    this.fill();
                    resolve();
                });
            });
        }

        fill() {
            const page = this.node.contentDocument;
            const view = this.node.contentWindow;
            if (!page || !view || !page.body) {
                return;
            }
            const sheet = new view.CSSStyleSheet();
            sheet.replaceSync(STYLE);
            page.adoptedStyleSheets = [sheet];
            this.look(page, sheet);
            page.body.append(page.adoptNode(this.content));
            if (this.content.classList.contains('root')) {
                const fit = () => {
                    this.node.style.height = `${Math.ceil(this.content.getBoundingClientRect().height)}px`;
                };
                new view.ResizeObserver(fit).observe(this.content);
                fit();
            }
        }
    }

    const look = (appearance = {}) => (page, sheet) => {
        const root = page.documentElement.style;
        if (appearance.theme === 'night') {
            Object.entries(NIGHT).forEach(([name, value]) => root.setProperty(name, value));
        }
        for (const [name, value] of Object.entries(appearance.variables || {})) {
            if (VARIABLES[name]) {
                root.setProperty(VARIABLES[name], value);
            }
        }
        for (const [selector, rules] of Object.entries(appearance.rules || {})) {
            try {
                const rule = sheet.cssRules[sheet.insertRule(`${selector}{}`, sheet.cssRules.length)];
                Object.assign(rule.style, rules);
            } catch {
                console.warn(`stripe-fake: the appearance rule ${selector} is no selector that a browser takes.`);
            }
        }
    };

    /* ---------------------------------------------------------------- The fields */

    const digits = (text) => text.replace(/\D/g, '');
    const brandOf = (number) => [
        ['visa', /^4/], ['mastercard', /^(5[1-5]|2[2-7])/], ['amex', /^3[47]/], ['discover', /^6(011|4[4-9]|5)/], ['diners', /^3(0|6|8)/], ['jcb', /^35/], ['unionpay', /^62/],
    ].find(([, start]) => start.test(number))?.[0] ?? 'unknown';
    const lengthOf = (number) => (brandOf(number) === 'amex' ? 15 : /^36/.test(number) ? 14 : 16);
    const passesLuhn = (number) => [...number].reverse().reduce((sum, one, place) => sum + (place % 2 === 0 ? Number(one) : [0, 2, 4, 6, 8, 1, 3, 5, 7, 9][Number(one)]), 0) % 10 === 0;
    const EMAIL = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;

    const spaced = (text) => {
        const number = digits(text).slice(0, brandOf(digits(text)) === 'unionpay' ? 19 : lengthOf(digits(text)));

        return brandOf(number) === 'amex' ? number.replace(/^(\d{4})(\d{1,6})?(\d+)?$/, (_, a, b, c) => [a, b, c].filter(Boolean).join(' ')) : number.replace(/(\d{4})(?=\d)/g, '$1 ');
    };
    const dated = (text) => {
        let date = digits(/^\s*\d\s*\//.test(text) ? `0${text.trim()}` : text);
        if (/^[2-9]/.test(date)) {
            date = `0${date}`;
        }
        date = date.length === 6 && date.slice(2, 4) === '20' ? date.slice(0, 2) + date.slice(4) : date.slice(0, 4);

        return date.length > 2 ? `${date.slice(0, 2)} / ${date.slice(2)}` : date;
    };

    /** What is wrong with a text, or null. "now" says it while the customer types, and not only after they leave the field. */
    const checks = {
        number: (text) => {
            const number = digits(text);
            if (number.length < lengthOf(number)) {
                return {...validation('incomplete_number', 'Your card number is incomplete.')};
            }

            return passesLuhn(number) ? null : {...validation('invalid_number', 'Your card number is invalid.'), now: true};
        },
        expiry: (text) => {
            const date = digits(text);
            if (date.length < 4) {
                return Number(date.slice(0, 2)) > 12 ? {...validation('invalid_expiry_month', 'Your card’s expiration month is invalid.'), now: true} : validation('incomplete_expiry', 'Your expiration date is incomplete.');
            }
            const [month, year] = [Number(date.slice(0, 2)), 2000 + Number(date.slice(2))];
            const now = new Date();
            if (month < 1 || month > 12) {
                return {...validation('invalid_expiry_month', 'Your card’s expiration month is invalid.'), now: true};
            }
            if (year < now.getFullYear()) {
                return {...validation('invalid_expiry_year_past', 'Your card’s expiration year is in the past.'), now: true};
            }

            return year === now.getFullYear() && month < now.getMonth() + 1 ? {...validation('invalid_expiry_month_past', 'Your card’s expiration date is in the past.'), now: true} : null;
        },
        email: (text) => (text === '' ? validation('incomplete_email', 'Your email is incomplete.') : EMAIL.test(text) ? null : validation('invalid_email', 'Your email is invalid.')),
        name: (text) => (text.trim() === '' ? validation('incomplete_name', 'Please provide your full name.') : null),
        address: (text) => (text.trim() === '' ? validation('incomplete_address', 'This field is incomplete.') : null),
        iban: (text) => {
            const iban = text.replace(/\s/g, '').toUpperCase();
            if (iban.length < 15) {
                return validation('incomplete_iban', 'Your IBAN is incomplete.');
            }
            const number = (iban.slice(4) + iban.slice(0, 4)).replace(/[A-Z]/g, (letter) => letter.charCodeAt(0) - 55);
            let rest = 0;
            for (const digit of number) {
                rest = (rest * 10 + Number(digit)) % 97;
            }

            return /^[A-Z]{2}\d{2}[A-Z0-9]+$/.test(iban) && rest === 1 ? null : validation('invalid_iban', 'Your IBAN is invalid.');
        },
    };

    /** One input, with its label and what is wrong with it. */
    class Field {
        constructor({name, id, label, placeholder, spoken, check, format, value = '', options, isOptional = false, isBare = false, onchange, ...attributes}) {
            this.name = name;
            this.format = format ?? ((text) => text);
            this.check = check ?? (() => null);
            this.isOptional = isOptional;
            this.isLeft = false;
            this.isShown = true;
            this.label = label ? h('label', {class: 'Label', for: id}, label) : null;
            const given = {name, id, placeholder, 'aria-label': spoken, 'aria-invalid': 'false', 'aria-required': isOptional ? null : 'true', class: isBare ? null : 'Input', ...attributes};
            this.input = options
                ? h('select', given, options.map(([code, text]) => h('option', {value: code}, text)))
                : h('input', {type: 'text', autocomplete: 'off', autocapitalize: 'none', spellcheck: 'false', ...given});
            this.input.value = this.format(value);
            this.error = h('p', {class: 'Error', role: 'alert', id: id ? `${id}-error` : null});
            this.node = isBare ? this.input : h('div', {class: 'field'}, this.label, this.input, this.error);
            this.changed = () => {};
            const typed = () => {
                const before = this.input.value;
                const isAtEnd = options || this.input.selectionStart === before.length || this.input.selectionStart === null;
                const written = this.format(before);
                if (written !== before) {
                    const place = this.input.selectionStart;
                    this.input.value = written;
                    if (!isAtEnd) {
                        this.input.setSelectionRange(place, place);
                    }
                }
                onchange?.(this);
                this.changed(this);
            };
            this.input.addEventListener('input', typed);
            this.input.addEventListener('blur', () => {
                this.isLeft = this.isLeft || this.value !== '';
                this.changed();
            });
        }

        get value() {
            return this.input.value;
        }

        set value(text) {
            this.input.value = this.format(text ?? '');
        }

        show(isShown) {
            this.isShown = isShown;
            this.node.hidden = !isShown;
        }

        /** What stops the customer from paying. */
        get problem() {
            return !this.isShown || (this.isOptional && this.value.trim() === '') ? null : this.check(this.value);
        }

        /** The part of it that the customer should see by now. */
        get complaint() {
            const problem = this.problem;

            return problem && (problem.now || this.isLeft) ? validation(problem.code, problem.message) : null;
        }

        draw() {
            const complaint = this.complaint;
            this.input.setAttribute('aria-invalid', complaint ? 'true' : 'false');
            this.error.textContent = complaint ? complaint.message : '';
        }
    }

    const countryNames = () => {
        try {
            const names = new Intl.DisplayNames(['en'], {type: 'region'});

            return (code) => names.of(code);
        } catch {
            return (code) => code;
        }
    };
    const countries = (codes) => {
        const nameOf = countryNames();

        return codes.map((code) => [code, nameOf(code)]).sort(([, one], [, other]) => one.localeCompare(other));
    };
    const postcodeOf = (country) => (country === 'US' ? 'ZIP code' : 'Postal code');
    const checkPostcode = (country) => (text) => {
        if (country === 'US' && text !== '' && !/^\d{5}(-?\d{4})?$/.test(text)) {
            return validation(digits(text).length < 5 ? 'incomplete_zip' : 'invalid_zip', digits(text).length < 5 ? 'Your ZIP code is incomplete.' : 'Your ZIP code is invalid.');
        }

        return text.trim() === '' ? validation('incomplete_zip', country === 'US' ? 'Your ZIP code is incomplete.' : 'Your postal code is incomplete.') : null;
    };

    /** The three fields of a card. */
    const cardFields = (settings) => {
        const number = new Field({inputmode: 'numeric', check: checks.number, format: spaced, ...settings.number});
        const expiry = new Field({inputmode: 'numeric', check: checks.expiry, format: dated, ...settings.expiry});
        const cvc = new Field({inputmode: 'numeric', format: (text) => digits(text).slice(0, brandOf(digits(number.value)) === 'amex' ? 4 : 3), check: (text) => (text.length < 3 ? validation('incomplete_cvc', 'Your security code is incomplete.') : null), ...settings.cvc});

        return {number, expiry, cvc};
    };
    const cardOf = ({number, expiry, cvc}) => ({
        number: digits(number.value), exp_month: Number(digits(expiry.value).slice(0, 2)), exp_year: 2000 + Number(digits(expiry.value).slice(2)), cvc: cvc.value,
    });

    /* ---------------------------------------------------------------- The elements */

    class Element {
        constructor(group, type, options = {}) {
            this._group = group;
            this._type = type;
            this._options = options;
            this._handlers = [];
            this._root = h('div', {class: 'root'});
            this._fields = [];
            this._isReady = false;
            this._isDestroyed = false;
            this._container = null;
            this._frame = null;
            this._last = null;
        }

        /* What each kind of element has of its own. */
        _title() {
            return `Secure ${this._type} input frame`;
        }

        async _build() {}

        _state() {
            const complaint = this._fields.map((field) => field.complaint).find(Boolean);
            const typed = this._fields.filter((field) => field.isShown);

            return {
                ...(complaint ? {error: {code: complaint.code, type: complaint.type, message: complaint.message}} : {}),
                empty: typed.every((field) => field.value === ''), complete: typed.every((field) => field.problem === null),
            };
        }

        _add(field) {
            field.changed = () => this._changed();
            field.input.addEventListener('focus', () => {
                this._classes({focus: true});
                this._emit('focus');
            });
            field.input.addEventListener('blur', () => {
                this._classes({focus: false});
                this._emit('blur');
            });
            field.input.addEventListener('keydown', (event) => {
                if (event.key === 'Escape') {
                    this._emit('escape');
                }
            });
            this._fields.push(field);

            return field;
        }

        _emit(name, detail = {}) {
            for (const one of [...this._handlers]) {
                if (one.name === name) {
                    if (one.isOnce) {
                        this._handlers.splice(this._handlers.indexOf(one), 1);
                    }
                    one.handler({elementType: this._type, ...detail});
                }
            }
        }

        _draw() {
            this._fields.forEach((field) => field.draw());
        }

        _changed(isQuiet = false) {
            this._draw();
            const state = this._state();
            this._classes({empty: state.empty, complete: state.complete, invalid: Boolean(state.error)});
            const written = JSON.stringify(state);
            if (written !== this._last) {
                this._last = written;
                if (!isQuiet) {
                    this._emit('change', state);
                }
            }
        }

        _classes(states) {
            const names = {base: 'StripeElement', complete: 'StripeElement--complete', empty: 'StripeElement--empty', focus: 'StripeElement--focus', invalid: 'StripeElement--invalid', ...this._options.classes};
            this._states = {...this._states, ...states};
            if (this._container) {
                const list = (text) => text.split(/\s+/).filter(Boolean);
                this._container.classList.add(...list(names.base));
                for (const [state, isOn] of Object.entries(this._states)) {
                    list(names[state]).forEach((name) => this._container.classList.toggle(name, isOn));
                }
            }
        }

        /** Whatever keeps the customer from paying, shown in its place. */
        _validate() {
            this._fields.forEach((field) => {
                field.isLeft = true;
            });
            this._changed();
            const wrong = this._fields.find((field) => field.problem);

            return wrong ? validation(wrong.problem.code, wrong.problem.message) : null;
        }

        /* What applications call. */
        on(name, handler) {
            if (typeof handler !== 'function') {
                refuse(`The handler for the ${name} event has to be a function.`);
            }
            this._handlers.push({name, handler});

            return this;
        }

        once(name, handler) {
            this._handlers.push({name, handler, isOnce: true});

            return this;
        }

        off(name, handler) {
            this._handlers = this._handlers.filter((one) => one.name !== name || (handler && one.handler !== handler));

            return this;
        }

        mount(place) {
            const container = typeof place === 'string' ? document.querySelector(place) : place;
            if (this._isDestroyed) {
                refuse('This Element has already been destroyed. Please create a new one.');
            }
            if (!container) {
                refuse(typeof place === 'string'
                    ? `The selector you specified (${place}) applies to no DOM elements that are currently on the page.\nMake sure the element exists on the page before calling mount().`
                    : 'Missing argument. Make sure to call mount() with a valid DOM element or selector.');
            }
            if (this._container === container && this._frame) {
                return this;
            }
            this.unmount();
            this._container = container;
            const appearance = look(this._group._options.appearance);
            const frame = new Frame(this._title(), this._root, appearance);
            this._frame = frame;
            this._holder = h('div', {class: '__PrivateStripeElement'}, frame.node);
            container.append(this._holder);
            this._classes({});
            if (!this._built) {
                this._emit('loaderstart');
                this._built = Promise.resolve(this._build());
            }
            Promise.all([this._built, frame.loaded]).then(() => {
                if (this._frame !== frame || this._isFailed) {
                    return;
                }
                this._changed(this._isReady || this instanceof BareElement); // The older elements only tell of a change once there is one.
                if (!this._isReady) {
                    this._isReady = true;
                    this._emit('ready', this._aboutReady?.() ?? {});
                    if (this._wantsFocus) {
                        this.focus();
                    }
                }
            });

            return this;
        }

        unmount() {
            this._holder?.remove();
            if (this._container) {
                const names = {base: 'StripeElement', complete: 'StripeElement--complete', empty: 'StripeElement--empty', focus: 'StripeElement--focus', invalid: 'StripeElement--invalid', ...this._options.classes};
                Object.values(names).flatMap((text) => text.split(/\s+/)).filter(Boolean).forEach((name) => this._container.classList.remove(name));
            }
            this._holder = this._container = this._frame = null;

            return this;
        }

        destroy() {
            this.unmount();
            this._isDestroyed = true;
            this._group._forget(this);

            return this;
        }

        update(options = {}) {
            this._options = merged(this._options, options);
            this._applied?.(options);

            return this;
        }

        focus() {
            const first = this._fields.find((field) => field.isShown && !field.input.disabled && field.problem) ?? this._fields.find((field) => field.isShown);
            this._wantsFocus = !this._isReady;
            if (first && this._isReady) {
                this._frame?.node.contentWindow?.focus();
                first.input.focus();
            }

            return this;
        }

        blur() {
            this._fields.forEach((field) => field.input.blur());

            return this;
        }

        clear() {
            this._fields.forEach((field) => {
                field.value = '';
                field.isLeft = false;
            });
            this._changed();

            return this;
        }
    }

    const CARD_STYLES = ['color', 'fontFamily', 'fontSize', 'fontSmoothing', 'fontStyle', 'fontVariant', 'fontWeight', 'letterSpacing', 'lineHeight', 'textAlign', 'textDecoration', 'textShadow', 'textTransform', 'backgroundColor', 'padding'];

    /** The older elements for a card, which have no border and no labels, because the page around them has. */
    class BareElement extends Element {
        constructor(...given) {
            super(...given);
            this._root.classList.add('bare');
            this._root.title = 'stripe-fake: type a test card, such as 4242 4242 4242 4242';
        }

        _style() {
            const base = this._options.style?.base ?? {};
            const invalid = this._options.style?.invalid ?? {};
            for (const field of this._fields) {
                for (const name of CARD_STYLES) {
                    const value = (field.complaint ? invalid[name] : undefined) ?? base[name];
                    field.input.style[name] = typeof value === 'string' ? value : '';
                }
            }
        }

        _draw() {
            super._draw();
            this._style();
        }

        _applied(options) {
            this._fields.forEach((field) => {
                field.input.disabled = Boolean(this._options.disabled);
            });
            if (typeof options.value === 'object' && this._postcode) {
                this._postcode.value = options.value.postalCode ?? '';
            }
            this._changed();
        }
    }

    class CardElement extends BareElement {
        _title() {
            return 'Secure card payment input frame';
        }

        _build() {
            const next = (field, to) => () => {
                if (!field().problem && field().input.ownerDocument.activeElement === field().input) {
                    to().input.focus();
                }
            };
            const isOff = Boolean(this._options.disabled);
            this._card = cardFields({
                number: {name: 'cardnumber', placeholder: 'Card number', spoken: 'Credit or debit card number', autocomplete: 'cc-number', isBare: true, disabled: isOff, onchange: next(() => this._card.number, () => this._card.expiry)},
                expiry: {name: 'exp-date', placeholder: 'MM / YY', spoken: 'Credit or debit card expiration date', autocomplete: 'cc-exp', isBare: true, disabled: isOff, onchange: next(() => this._card.expiry, () => this._card.cvc)},
                cvc: {name: 'cvc', placeholder: 'CVC', spoken: 'Credit or debit card CVC/CVV', autocomplete: 'cc-csc', isBare: true, disabled: isOff},
            });
            this._postcode = new Field({name: 'postal', placeholder: 'ZIP', spoken: 'ZIP', autocomplete: 'billing postal-code', isBare: true, isOptional: true, disabled: isOff, value: this._options.value?.postalCode ?? ''});
            const all = [this._card.number, this._card.expiry, this._card.cvc, this._postcode].map((field) => this._add(field));
            this._postcode.show(false);
            this._root.append(h('div', {class: 'line'}, all.map((field) => field.node)));
        }

        _draw() {
            this._postcode?.show(!this._options.hidePostalCode && this._card.number.problem === null);
            super._draw();
        }

        _state() {
            const {empty, complete, error} = super._state();

            return {...(error ? {error} : {}), value: {postalCode: this._postcode.value}, empty: empty && this._card.number.value === '', complete, brand: brandOf(digits(this._card.number.value))};
        }

        _billing() {
            return filled({address: {postal_code: this._postcode?.value ?? ''}});
        }
    }

    /** One field of a card. The other two are elements of the same group. */
    class CardPart extends BareElement {
        _title() {
            return {cardNumber: 'Secure card number input frame', cardExpiry: 'Secure expiration date input frame', cardCvc: 'Secure CVC input frame'}[this._type];
        }

        _build() {
            const part = {cardNumber: 'number', cardExpiry: 'expiry', cardCvc: 'cvc'}[this._type];
            const settings = {
                number: {name: 'cardnumber', placeholder: '1234 1234 1234 1234', spoken: 'Credit or debit card number', autocomplete: 'cc-number'},
                expiry: {name: 'exp-date', placeholder: 'MM / YY', spoken: 'Credit or debit card expiration date', autocomplete: 'cc-exp'},
                cvc: {name: 'cvc', placeholder: 'CVC', spoken: 'Credit or debit card CVC/CVV', autocomplete: 'cc-csc'},
            };
            settings[part] = {...settings[part], isBare: true, disabled: Boolean(this._options.disabled), ...(this._options.placeholder === undefined ? {} : {placeholder: this._options.placeholder})};
            const field = cardFields(settings)[part];
            if (part === 'cvc') {
                field.format = (text) => digits(text).slice(0, 4);
            }
            this._part = this._add(field);
            this._root.append(field.node);
        }

        _state() {
            const {empty, complete, error} = super._state();

            return {...(error ? {error} : {}), empty, complete, ...(this._type === 'cardNumber' ? {brand: brandOf(digits(this._part.value))} : {})};
        }
    }

    class IbanElement extends BareElement {
        _title() {
            return 'Secure IBAN input frame';
        }

        _build() {
            const field = this._add(new Field({name: 'iban', placeholder: 'DE00 0000 0000 0000 0000 00', spoken: 'IBAN', isBare: true, check: checks.iban, disabled: Boolean(this._options.disabled), format: (text) => text.toUpperCase().replace(/[^A-Z0-9]/g, '').slice(0, 34).replace(/(.{4})(?=.)/g, '$1 ')}));
            this._root.append(field.node);
        }

        _state() {
            const {empty, complete, error} = super._state();

            return {...(error ? {error} : {}), empty, complete, country: this._fields[0].value.slice(0, 2)};
        }
    }

    /** Which details of the customer each way to pay needs. */
    const NEEDED = {
        card: ['country', 'postal_code'], us_bank_account: ['name', 'email'], sepa_debit: ['name', 'email'], bacs_debit: ['name', 'email', 'line1', 'city', 'postal_code'], klarna: ['email', 'country'], p24: ['name', 'email'], eps: ['name'], bancontact: ['name'],
    };
    const TEST_CARDS = [['4242 4242 4242 4242', 'Pays'], ['4000 0025 0000 3155', 'Asks to authenticate'], ['4000 0000 0000 0002', 'Is declined'], ['4000 0000 0000 9995', 'Has too little money']];
    const TEST_ACCOUNTS = {us_bank_account: ['000123456789', '110000000'], bacs_debit: ['00012345', '108800'], sepa_debit: ['DE89 3704 0044 0532 0130 00']};

    class PaymentElement extends Element {
        _title() {
            return 'Secure payment input frame';
        }

        async _build() {
            this._panels = {};
            const about = await this._group._open();
            if (about.error) {
                this._isFailed = true;
                this._root.append(h('p', {class: 'Error', role: 'alert'}, about.error.message));
                this._emit('loaderror', {error: about.error});
                console.error(`stripe-fake: the Payment Element could not load. ${about.error.message}`);

                return;
            }
            this._arrange(about);
        }

        _arrange(about) {
            this._about = about;
            const order = this._options.paymentMethodOrder ?? [];
            const place = (type) => (order.includes(type) ? order.indexOf(type) : order.length);
            this._ways = [...about.ways].sort((one, other) => place(one) - place(other));
            this._saved = about.saved ?? [];
            const layout = typeof this._options.layout === 'string' ? {type: this._options.layout} : this._options.layout ?? {};
            this._isTabs = layout.type === 'tabs' || layout.type === 'auto';
            this._root.replaceChildren();
            this._fields = [];
            if (this._ways.length === 0) {
                this._root.append(h('p', {class: 'Error', role: 'alert'}, 'stripe-fake can show none of the payment methods that this payment takes.'));
                this._active = null;

                return;
            }
            this._chosen = this._saved[0]?.id ?? null;
            this._active = this._ways.includes(this._active) ? this._active : this._ways[0];
            this._isCollapsed = layout.defaultCollapsed === true && this._ways.length > 1 && this._saved.length === 0;
            for (const type of this._ways) {
                this._panels[type] ??= this._panel(type);
            }
            this._root.append(...this._savedList(), this._new = h('div', {}, this._ways.length === 1 ? this._panels[this._ways[0]].node : this._isTabs ? this._tabs() : this._accordion()), ...[this._saveBox(about)].filter(Boolean), h('p', {class: 'soft'}, 'stripe-fake: use test cards only. No real money moves.'));
            this._choose(this._active, true);
        }

        _tabs() {
            this._heads = Object.fromEntries(this._ways.map((type) => [type, h('button', {type: 'button', role: 'tab', id: `${type}-tab`, value: type, class: 'Tab', 'data-testid': type, 'aria-controls': `${type}-panel`, onclick: () => this._choose(type)}, NAMES[type])]));
            for (const type of this._ways) {
                const node = this._panels[type].node;
                Object.entries({id: `${type}-panel`, role: 'tabpanel', 'aria-labelledby': `${type}-tab`}).forEach(([name, value]) => node.setAttribute(name, value));
            }

            return [h('div', {class: 'tabs', role: 'tablist', 'aria-label': 'Payment method'}, Object.values(this._heads)), ...this._ways.map((type) => this._panels[type].node)];
        }

        _accordion() {
            this._heads = {};

            return h('div', {'data-testid': 'payment-accordion-wrapper'}, this._ways.map((type) => {
                const press = (event) => {
                    if (event.type === 'click' || event.key === 'Enter' || event.key === ' ') {
                        event.preventDefault();
                        this._choose(type);
                    }
                };
                this._heads[type] = h('div', {role: 'button', tabindex: '0', 'data-value': type, 'data-testid': type, onclick: press, onkeydown: press}, NAMES[type]);

                return h('div', {class: 'AccordionItem'}, this._heads[type], this._panels[type].node);
            }));
        }

        _choose(type, isFirst = false) {
            this._active = type;
            this._isCollapsed = isFirst && this._isCollapsed;
            for (const one of this._ways) {
                const isOpen = one === type && !this._isCollapsed;
                this._panels[one].node.hidden = !isOpen;
                this._heads?.[one]?.setAttribute(this._isTabs ? 'aria-selected' : 'aria-expanded', String(isOpen));
            }
            this._fields = Object.entries(this._panels).filter(([one]) => one === type && !this._isCollapsed && this._chosen === null).flatMap(([, panel]) => panel.fields);
            if (this._new) {
                this._new.hidden = this._chosen !== null;
            }
            this._save && (this._save.node.hidden = this._chosen !== null || type !== 'card');
            if (!isFirst) {
                this._changed();
            }
        }

        /** The cards of the customer, and a way back to a new one. */
        _savedList() {
            if (this._saved.length === 0) {
                return [];
            }
            const option = (value, text) => h('label', {class: 'choice'}, h('input', {type: 'radio', name: 'saved', value, checked: value === (this._chosen ?? ''), onchange: () => {
                this._chosen = value === '' ? null : value;
                this._choose(this._active);
            }}), h('span', {}, text));

            return [h('div', {role: 'radiogroup', 'aria-label': 'Saved payment methods', 'data-testid': 'saved-payment-methods'}, this._saved.map((method) => option(method.id, `${method.card.brand} •••• ${method.card.last4}, ${String(method.card.exp_month).padStart(2, '0')} / ${String(method.card.exp_year).slice(-2)}`)), option('', 'New payment method'))];
        }

        _saveBox(about) {
            this._save = about.maySave ? {input: h('input', {type: 'checkbox', name: 'savePaymentMethod', id: 'payment-savePaymentMethodInput'})} : null;
            if (this._save) {
                this._save.node = h('label', {class: 'choice'}, this._save.input, h('span', {}, 'Save payment details for future purchases'));
            }

            return this._save?.node ?? null;
        }

        /** Whether the application collects a detail itself, or another element of the group does. */
        _isElsewhere(name) {
            const fields = this._options.fields?.billingDetails;
            const inAddress = ['country', 'postal_code', 'line1', 'line2', 'city', 'state'].includes(name);
            const key = {postal_code: 'postalCode'}[name] ?? name;
            const rule = typeof fields === 'string' ? fields : inAddress ? (typeof fields?.address === 'string' ? fields.address : fields?.address?.[key]) : fields?.[key];
            if (rule === 'never') {
                return 'never';
            }
            if (name === 'email' && this._group._find('linkAuthentication')) {
                return 'element';
            }

            return this._group._billingAddress() && (inAddress || name === 'name') ? 'element' : null;
        }

        _panel(type) {
            const fields = {};
            const nodes = [];
            const defaults = this._options.defaultValues?.billingDetails ?? {};
            const own = (field) => {
                field.changed = () => this._changed();
                this._add(field);
                this._fields.pop();

                return field;
            };
            if (type === 'card') {
                Object.assign(fields, cardFields({
                    number: {name: 'number', id: 'payment-numberInput', label: 'Card number', placeholder: '1234 1234 1234 1234', autocomplete: 'billing cc-number'},
                    expiry: {name: 'expiry', id: 'payment-expiryInput', label: 'Expiration date', placeholder: 'MM / YY', autocomplete: 'billing cc-exp'},
                    cvc: {name: 'cvc', id: 'payment-cvcInput', label: 'Security code', placeholder: 'CVC', autocomplete: 'billing cc-csc'},
                }));
                nodes.push(fields.number.node, h('div', {class: 'pair'}, fields.expiry.node, fields.cvc.node));
            }
            if (type === 'sepa_debit') {
                fields.iban = new Field({name: 'iban', id: 'payment-ibanInput', label: 'IBAN', placeholder: 'DE00 0000 0000 0000 0000 00', check: checks.iban, format: (text) => text.toUpperCase()});
                nodes.push(fields.iban.node);
            }
            if (type === 'us_bank_account' || type === 'bacs_debit') {
                const isBacs = type === 'bacs_debit';
                const complete = (length, what) => (text) => (digits(text).length < length ? validation('incomplete_account_number', `Your ${what} is incomplete.`) : null);
                fields.routing = new Field({name: isBacs ? 'sortCode' : 'routingNumber', id: `payment-${isBacs ? 'sortCode' : 'routingNumber'}Input`, label: isBacs ? 'Sort code' : 'Routing number', inputmode: 'numeric', check: complete(isBacs ? 6 : 9, isBacs ? 'sort code' : 'routing number')});
                fields.account = new Field({name: 'accountNumber', id: 'payment-accountNumberInput', label: 'Account number', inputmode: 'numeric', check: complete(isBacs ? 8 : 4, 'account number')});
                nodes.push(h('div', {class: 'pair'}, fields.routing.node, fields.account.node));
            }
            if (!['card', 'us_bank_account', 'bacs_debit', 'sepa_debit'].includes(type)) {
                nodes.push(h('p', {class: 'soft'}, `After submission, you will be redirected to approve the payment with ${NAMES[type]}.`));
            }
            const wanted = (NEEDED[type] ?? []).filter((name) => !this._isElsewhere(name));
            const pair = [];
            const settings = {
                name: {label: 'Full name', check: checks.name, autocomplete: 'billing name', value: defaults.name ?? ''},
                email: {label: 'Email', type: 'email', check: checks.email, autocomplete: 'billing email', value: defaults.email ?? ''},
                line1: {name: 'addressLine1', label: 'Address', check: checks.address, autocomplete: 'billing address-line1', value: defaults.address?.line1 ?? ''},
                city: {name: 'locality', label: 'City', check: checks.address, autocomplete: 'billing address-level2', value: defaults.address?.city ?? ''},
                country: {label: 'Country', options: countries(COUNTRIES), autocomplete: 'billing country', value: defaults.address?.country ?? 'US'},
                postal_code: {name: 'postalCode', label: 'ZIP code', placeholder: '12345', autocomplete: 'billing postal-code', value: defaults.address?.postal_code ?? ''},
            };
            for (const name of wanted) {
                const id = settings[name].name ?? name;
                const field = fields[name] = new Field({name: id, id: `payment-${id}Input`, ...settings[name]});
                (name === 'country' || name === 'postal_code' ? pair : nodes).push(field.node);
            }
            if (fields.postal_code) {
                const fit = () => {
                    const country = fields.country?.value ?? defaults.address?.country ?? (type === 'bacs_debit' ? 'GB' : 'US');
                    fields.postal_code.check = checkPostcode(country);
                    fields.postal_code.label.textContent = postcodeOf(country);
                    fields.postal_code.input.placeholder = country === 'US' ? '12345' : '';
                    fields.postal_code.show(type !== 'card' || ['US', 'CA', 'PR'].includes(country));
                };
                fields.country?.input.addEventListener('input', fit, true);
                fit();
            }
            nodes.push(pair.length > 0 ? h('div', {class: 'pair'}, pair) : null, this._help(type, fields));
            const all = Object.values(fields).map(own);
            if (this._options.readOnly) {
                all.forEach((field) => {
                    field.input.disabled = true;
                });
            }

            return {node: h('div', {}, nodes), map: fields, fields: all};
        }

        /** Fills in what a tester would have to look up. */
        _help(type, fields) {
            const fill = (values) => () => {
                for (const [name, value] of Object.entries(values)) {
                    if (fields[name]) {
                        fields[name].value = value;
                    }
                }
                this._changed();
            };
            const year = String(new Date().getFullYear() + 3).slice(2);
            if (type === 'card') {
                return h('details', {}, h('summary', {}, 'Fill in a test card'), h('div', {class: 'cards'}, TEST_CARDS.map(([number, what]) => h('button', {type: 'button', onclick: fill({number, expiry: `12${year}`, cvc: '123', ...(fields.postal_code?.isShown && !fields.postal_code.value ? {postal_code: '12345'} : {})})}, h('span', {}, what), h('span', {}, number)))));
            }
            if (!TEST_ACCOUNTS[type]) {
                return null;
            }
            const [account, routing] = TEST_ACCOUNTS[type];

            return h('details', {}, h('summary', {}, 'Fill in a test account'), h('div', {class: 'cards'}, h('button', {type: 'button', onclick: fill(type === 'sepa_debit' ? {iban: account} : {account, routing})}, h('span', {}, 'Its money comes later'), h('span', {}, account))));
        }

        _state() {
            const {empty, complete, error} = super._state();
            const map = this._panels?.[this._active]?.map ?? {};
            if (this._chosen) {
                const method = this._saved.find((one) => one.id === this._chosen);

                return {collapsed: false, empty: false, complete: true, value: {type: method.type, payment_method: {id: method.id, billing_details: method.billing_details, type: method.type, customer: method.customer}}};
            }
            const typed = Object.entries(map).filter(([name]) => name !== 'country').every(([, field]) => field.value === '');
            const details = {
                ...(map.name ? {name: map.name.value} : {}), ...(map.email ? {email: map.email.value} : {}),
                ...(map.country || map.postal_code ? {address: {...(map.country ? {country: map.country.value} : {}), ...(map.postal_code?.isShown ? {postalCode: map.postal_code.value} : {})}} : {}),
            };

            return {
                ...(error ? {error} : {}), collapsed: Boolean(this._isCollapsed), empty: typed || empty, complete: this._active !== null && !this._isCollapsed && complete,
                value: {type: this._active, ...(Object.keys(details).length > 0 ? {billingDetails: details} : {})},
            };
        }

        _validate() {
            if (!this._isReady) {
                return validation('incomplete_payment_details', 'The Payment Element has not loaded yet. Wait for its ready event.');
            }
            if (this._active === null || this._isCollapsed) {
                return validation('incomplete_payment_details', 'Please complete your payment details.');
            }

            return this._chosen ? null : super._validate();
        }

        /** What the customer pays with, as stripe.createPaymentMethod() takes it. */
        _data() {
            if (this._chosen) {
                return {payment_method: this._chosen};
            }
            const map = this._panels[this._active].map;
            const defaults = this._options.defaultValues?.billingDetails ?? {};
            const detail = (name) => (map[name]?.isShown ? map[name].value : undefined);
            const details = {
                card: () => cardOf(map),
                sepa_debit: () => ({iban: map.iban.value}),
                us_bank_account: () => ({routing_number: map.routing.value, account_number: map.account.value}),
                bacs_debit: () => ({sort_code: map.routing.value, account_number: map.account.value}),
            }[this._active]?.() ?? {};

            return {data: {
                type: this._active,
                [this._active]: details,
                billing_details: filled(merged(
                    {name: defaults.name, email: defaults.email, phone: defaults.phone, address: defaults.address},
                    filled({name: detail('name'), email: detail('email'), address: {country: detail('country'), postal_code: detail('postal_code'), line1: detail('line1'), city: detail('city')}}),
                )),
                ...(this._save?.input.checked && this._active === 'card' ? {allow_redisplay: 'always'} : {}),
            }, ...(this._save?.input.checked && this._about.saveUsage ? {setup_future_usage: this._about.saveUsage} : {})};
        }

        /** What the application promised to send itself, because it told the element never to ask for it. */
        _missing(given, method) {
            for (const name of NEEDED[this._active] ?? []) {
                const path = ['name', 'email'].includes(name) ? [name] : ['address', name];
                if (!this._chosen && this._isElsewhere(name) === 'never' && path.reduce((value, one) => value?.[one], given) === undefined) {
                    refuse(`You specified "never" for fields.billing_details.${path.join('.')} when creating the payment Element, but did not pass confirmParams.payment_method_data.billing_details.${path.join('.')} when calling ${method}. If you opt out of collecting data via the payment Element using the fields option, the data must be passed in when calling ${method}.`);
                }
            }
        }

        _applied(options) {
            if (this._about && ['fields', 'layout', 'paymentMethodOrder', 'readOnly', 'defaultValues'].some((name) => name in options)) {
                this._panels = {};
                this._arrange(this._about);
                this._changed(true);
            }
        }

        collapse() {
            this._isCollapsed = this._ways?.length > 1;
            this._choose(this._active, true);
            this._changed();

            return this;
        }
    }

    class LinkAuthenticationElement extends Element {
        _title() {
            return 'Secure email input frame';
        }

        _build() {
            const field = this._add(new Field({name: 'email', id: 'linkAuthentication-emailInput', label: 'Email', placeholder: 'you@example.com', type: 'email', autocomplete: 'email', check: checks.email, value: this._options.defaultValues?.email ?? ''}));
            this._root.append(field.node);
        }

        _state() {
            const {empty, complete} = super._state();

            return {value: {email: this._fields[0].value}, empty, complete};
        }
    }

    class AddressElement extends Element {
        constructor(group, type, options) {
            super(group, type, options);
            if (!['billing', 'shipping'].includes(this._options.mode)) {
                refuse('You must specify a mode of billing or shipping when creating the address Element.');
            }
        }

        _title() {
            return 'Secure address input frame';
        }

        _build() {
            const defaults = this._options.defaultValues ?? {};
            const address = defaults.address ?? {};
            const allowed = this._options.allowedCountries ?? COUNTRIES;
            const start = address.country && allowed.includes(address.country) ? address.country : allowed.includes('US') ? 'US' : allowed[0];
            const field = (name, settings) => this._add(new Field({name, id: `${this._options.mode}Address-${name}Input`, autocomplete: `${this._options.mode} ${settings.fill ?? 'off'}`, ...settings, fill: null}));
            const isSplit = this._options.display?.name === 'split';
            const map = this._map = {};
            if (isSplit) {
                map.first = field('firstName', {label: 'First name', fill: 'given-name', check: checks.name, value: defaults.firstName ?? ''});
                map.last = field('lastName', {label: 'Last name', fill: 'family-name', check: checks.name, value: defaults.lastName ?? ''});
            } else {
                map.name = field('name', {label: this._options.display?.name === 'organization' ? 'Organization name' : 'Full name', fill: 'name', check: checks.name, value: defaults.name ?? ''});
            }
            map.country = field('country', {label: 'Country or region', fill: 'country', options: countries(allowed), value: start});
            map.line1 = field('addressLine1', {label: 'Address', placeholder: 'Street address', fill: 'address-line1', check: checks.address, value: address.line1 ?? ''});
            map.line2 = field('addressLine2', {label: 'Address line 2', placeholder: 'Apt., suite, unit number, etc. (optional)', fill: 'address-line2', isOptional: true, value: address.line2 ?? ''});
            map.city = field('locality', {label: 'City', fill: 'address-level2', check: checks.address, value: address.city ?? ''});
            const region = h('div', {});
            const makeRegion = (country, value) => {
                const states = STATES[country]?.split(',').map((one) => [one.slice(0, 2), one.slice(3)]);
                const label = {US: 'State', CA: 'Province'}[country] ?? 'State or region';
                this._fields = this._fields.filter((one) => one !== map.state);
                map.state = field('administrativeArea', {label, fill: 'address-level1', value, ...(states ? {options: [['', 'Select'], ...states], check: checks.address} : {isOptional: true})});
                map.state.show(Boolean(states) || WITH_REGION.includes(country));
                region.replaceChildren(map.state.node);
            };
            map.postcode = field('postalCode', {label: 'ZIP code', fill: 'postal-code', value: address.postal_code ?? ''});
            const fit = (value = '') => {
                const country = map.country.value;
                makeRegion(country, value);
                map.postcode.check = checkPostcode(country);
                map.postcode.label.textContent = postcodeOf(country);
                map.postcode.show(!WITHOUT_POSTCODE.includes(country));
            };
            fit(address.state ?? '');
            map.country.input.addEventListener('input', () => fit(), true);
            if (this._options.fields?.phone === 'always') {
                map.phone = field('phone', {label: 'Phone number', type: 'tel', fill: 'tel', isOptional: this._options.validation?.phone?.required === 'never', check: (text) => (digits(text).length < 6 ? validation('incomplete_phone_number', 'Your phone number is incomplete.') : null), value: defaults.phone ?? ''});
            }
            this._root.append(...(isSplit ? [h('div', {class: 'pair'}, map.first.node, map.last.node)] : [map.name.node]), map.country.node, map.line1.node, map.line2.node, h('div', {class: 'pair'}, map.city.node, region, map.postcode.node), ...(map.phone ? [map.phone.node] : []));
        }

        _value() {
            const map = this._map;
            const text = (field) => (field?.isShown ? field.value : '');
            const names = map.first ? {name: `${map.first.value} ${map.last.value}`.trim(), firstName: map.first.value, lastName: map.last.value} : {name: map.name.value};

            return {
                ...names,
                address: {line1: map.line1.value, line2: map.line2.value === '' ? null : map.line2.value, city: map.city.value, country: map.country.value, postal_code: text(map.postcode), state: text(map.state)},
                ...(map.phone ? {phone: map.phone.value} : {}),
            };
        }

        _state() {
            const {complete} = super._state();

            return {elementMode: this._options.mode, value: this._value(), empty: this._fields.every((field) => field === this._map.country || field.value === ''), complete, isNewAddress: true};
        }

        async getValue() {
            await this._built;
            const {complete, value, isNewAddress} = this._state();

            return {complete, isNewAddress, value};
        }

        /** As the API takes it. */
        _details() {
            const {name, address, phone} = this._value();

            return filled({name, phone, address});
        }
    }

    /** The email address of a customer of Checkout. */
    class ContactDetailsElement extends LinkAuthenticationElement {
        _build() {
            super._build();
            this._fields[0].input.id = 'contactDetails-emailInput';
            this._fields[0].label.setAttribute('for', 'contactDetails-emailInput');
        }
    }

    /** Buttons for wallets that this browser does not have, as Stripe shows none then. */
    class WalletElement extends Element {
        _title() {
            return 'Secure express checkout frame';
        }

        _state() {
            return {empty: true, complete: false};
        }

        _aboutReady() {
            return this._type === 'expressCheckout' ? {availablePaymentMethods: undefined} : {};
        }

        _changed() {}
    }

    class MessagingElement extends Element {
        _title() {
            return 'Secure payment method messaging frame';
        }

        _build() {
            this._root.append(h('p', {class: 'soft'}, 'stripe-fake: here Stripe would explain how to pay in instalments.'));
        }

        _state() {
            return {empty: false, complete: true};
        }

        _changed() {}
    }

    const ELEMENTS = {
        address: AddressElement, card: CardElement, cardCvc: CardPart, cardExpiry: CardPart, cardNumber: CardPart, contactDetails: ContactDetailsElement, expressCheckout: WalletElement, iban: IbanElement, linkAuthentication: LinkAuthenticationElement,
        payment: PaymentElement, paymentMethodMessaging: MessagingElement, paymentRequestButton: WalletElement,
    };
    /** Those that Stripe has and this script has not. */
    const MISSING = ['auBankAccount', 'checkoutForm', 'currencySelector', 'epsBank', 'fpxBank', 'idealBank', 'issuingCardCopyButton', 'issuingCardCvcDisplay', 'issuingCardExpiryDisplay', 'issuingCardNumberDisplay', 'issuingCardPinDisplay', 'p24Bank', 'shippingAddress', 'taxId', 'terms'];
    const SECRET = /^(pi|seti)_.+_secret_.+/;

    class Elements {
        constructor(stripe, options = {}) {
            this._stripe = stripe;
            this._options = options;
            this._all = [];
            this._isSubmitted = false;
            if (options.clientSecret !== undefined && !SECRET.test(options.clientSecret)) {
                refuse(`Invalid value for elements(): clientSecret should be a client secret of the form \${id}_secret_\${secret}. You specified: ${options.clientSecret}.`);
            }
            if (options.clientSecret === undefined && options.mode !== undefined && !['payment', 'setup', 'subscription'].includes(options.mode)) {
                refuse(`Invalid value for elements(): mode should be one of the following strings: payment, setup, subscription. You specified: ${options.mode}.`);
            }
            if (['payment', 'subscription'].includes(options.mode) && (!Number.isInteger(options.amount) || typeof options.currency !== 'string')) {
                refuse(`Invalid value for elements(): with mode ${options.mode}, amount has to be a whole number and currency a code such as usd.`);
            }
        }

        _open() {
            const {clientSecret, mode, amount, currency, captureMethod = 'automatic', setupFutureUsage, customerSessionClientSecret} = this._options;

            return this._stripe._ask({
                do: 'open', ...(clientSecret ? {secret: clientSecret} : {mode, amount, currency, captureMethod, setupFutureUsage}),
                types: this._options.allowedPaymentMethodTypes ?? this._options.paymentMethodTypes, excluded: this._options.excludedPaymentMethodTypes, customerSession: customerSessionClientSecret,
            });
        }

        _find(type) {
            return this._all.find((element) => element._type === type) ?? null;
        }

        _address(mode) {
            return this._all.find((element) => element._type === 'address' && element._options.mode === mode) ?? null;
        }

        _billingAddress() {
            return this._address('billing');
        }

        _forget(element) {
            this._all = this._all.filter((one) => one !== element);
        }

        create(type, options = {}) {
            if (MISSING.includes(type)) {
                refuse(`stripe-fake has no ${type} Element yet. It has: ${Object.keys(ELEMENTS).join(', ')}.`);
            }
            if (!ELEMENTS[type]) {
                refuse(`A valid Element name must be provided. Valid Elements are: ${Object.keys(ELEMENTS).join(', ')}; you passed: ${type}.`);
            }
            if (this._all.some((element) => element._type === type && (type !== 'address' || element._options.mode === options?.mode))) {
                refuse(`Can only create one Element of type ${type}.`);
            }
            if (['payment', 'expressCheckout'].includes(type) && !this._options.clientSecret && !this._options.mode && !this._checkout) {
                refuse(`In order to create ${type === 'payment' ? 'a payment' : 'an expressCheckout'} element, you must pass a clientSecret or mode when creating the Elements group.`);
            }
            const element = new ELEMENTS[type](this, type, {...options});
            this._all.push(element);

            return element;
        }

        getElement(type) {
            return type === 'address' ? this._find(type) : this._find(typeof type === 'string' ? type : type?.__elementType);
        }

        update(options = {}) {
            const isOther = ['amount', 'currency', 'mode', 'setupFutureUsage', 'captureMethod', 'allowedPaymentMethodTypes', 'paymentMethodTypes', 'excludedPaymentMethodTypes'].some((name) => name in options && JSON.stringify(options[name]) !== JSON.stringify(this._options[name]));
            Object.assign(this._options, options);
            if (isOther) {
                this._reopen();
            }

            return {};
        }

        async _reopen() {
            const payment = this._find('payment');
            if (payment?._built) {
                await payment._built;
                const about = await this._open();
                if (!about.error && !payment._isDestroyed) {
                    const known = JSON.stringify([payment._about?.ways, payment._about?.saved]);
                    payment._about = about;
                    if (known !== JSON.stringify([about.ways, about.saved])) {
                        payment._arrange(about);
                        payment._changed();
                    }
                }

                return about;
            }

            return {};
        }

        async fetchUpdates() {
            if (!this._options.clientSecret) {
                refuse('elements.fetchUpdates() is only for an Elements group with a clientSecret. Use elements.update() instead.');
            }
            const {error} = await this._reopen();

            return error ? {error} : {};
        }

        async submit() {
            const payment = this._find('payment');
            const problem = this._validate();
            if (problem) {
                return {error: problem};
            }
            this._isSubmitted = true;

            return payment ? {selectedPaymentMethod: payment._chosen ? 'card' : payment._active} : {};
        }

        /** The first thing that is wrong. Every element shows its own. */
        _validate() {
            return this._all.filter((element) => ['payment', 'address', 'contactDetails', 'linkAuthentication'].includes(element._type) && element._built).map((element) => element._validate()).find(Boolean) ?? null;
        }

        on() {
            return this;
        }

        once() {
            return this;
        }

        off() {
            return this;
        }

        /** What the elements of the group know together: the way to pay, whose it is, and where the order goes. */
        _collect(given = {}, method = 'stripe.confirmPayment()') {
            const payment = this._find('payment') ?? refuse(`Invalid value for ${method}: elements should have a mounted Payment Element or Express Checkout Element.`);
            payment._missing(given.payment_method_data?.billing_details ?? {}, method);
            const collected = payment._data();
            if (collected.data) {
                const email = this._find('linkAuthentication')?._fields[0]?.value;
                collected.data.billing_details = filled(merged(collected.data.billing_details, email ? {email} : {}, this._billingAddress()?._details() ?? {}, given.payment_method_data?.billing_details ?? {})) ?? {};
                collected.data.allow_redisplay ??= given.payment_method_data?.allow_redisplay;
            }
            const shipping = given.shipping ?? this._address('shipping')?._details();

            return {...collected, ...(shipping ? {shipping} : {}), ...(given.return_url ? {return_url: given.return_url} : {}), ...(given.receipt_email ? {receipt_email: given.receipt_email} : {})};
        }
    }

    /* ---------------------------------------------------------------- stripe */

    /** The question that a bank asks on the page. Its frames and buttons have the names of those that Stripe shows for a test card. */
    const askBank = (what, by = 'card') => new Promise((resolve) => {
        const answer = (how) => () => {
            holder.remove();
            resolve(how);
        };
        const title = by === 'card' ? 'Authenticate your card' : `Pay with ${by}`;
        const question = h('div', {class: 'question'},
            h('h1', {}, title), h('p', {}, what), h('p', {class: 'soft'}, `stripe-fake: here the page of ${by === 'card' ? 'the bank' : by} would open. Choose what the customer does there.`),
            h('div', {class: 'actions'}, h('button', {type: 'button', class: 'main', id: 'test-source-authorize-3ds', onclick: answer('approve')}, 'Complete'), h('button', {type: 'button', id: 'test-source-fail-3ds', onclick: answer('refuse')}, 'Fail')));
        const inner = new Frame('Authentication by the bank', question);
        inner.node.id = 'challengeFrame';
        inner.node.name = 'stripe-challenge-frame';
        inner.node.removeAttribute('style');
        const outer = new Frame('Authentication', h('div', {class: 'dialog', role: 'dialog', 'aria-modal': 'true', 'aria-label': title}, inner.node));
        outer.node.removeAttribute('role');
        Object.assign(outer.node.style, {position: 'fixed', inset: '0', width: '100%', height: '100%', zIndex: '2147483647'});
        const holder = h('div', {}, outer.node);
        document.body.append(holder);
        inner.loaded.then(() => question.querySelector('button').focus());
    });

    const money = (amount, currency) => {
        try {
            const format = new Intl.NumberFormat('en', {style: 'currency', currency});

            return format.format(amount / 10 ** format.resolvedOptions().maximumFractionDigits);
        } catch {
            return `${amount} ${currency}`;
        }
    };

    const never = () => new Promise(() => {});
    const goTo = (address) => {
        window.location.assign(address);

        return never();
    };

    /* ---------------------------------------------------------------- Checkout on the page */

    let embedded = null;

    /** Checkout in a frame, which is a page of the server. */
    class EmbeddedCheckout {
        constructor(session, uiMode, onComplete) {
            if (!String(uiMode).startsWith('embedded')) {
                refuse(`This Checkout Session has ui_mode ${uiMode}, and embedded Checkout needs a session with ui_mode embedded_page, or embedded in older versions of the API.`);
            }
            this._frame = h('iframe', {name: 'embedded-checkout', title: 'Secure payment input frame', src: `${SERVER}/c/pay/${session.id}`, allow: 'payment *', scrolling: 'no'});
            Object.assign(this._frame.style, {border: '0', width: '100%', display: 'block', minHeight: '20rem'});
            this._listen = (event) => {
                if (event.source !== this._frame.contentWindow || !event.data?.stripeFake) {
                    return;
                }
                if (event.data.stripeFake === 'height') {
                    this._frame.style.height = `${event.data.height}px`;
                } else if (/^https?:/.test(event.data.go ?? '')) {
                    goTo(event.data.go);
                } else {
                    onComplete?.();
                }
            };
        }

        mount(place) {
            const container = typeof place === 'string' ? document.querySelector(place) : place;
            if (!container) {
                refuse(`Invalid value for mount(): ${place} applies to no DOM element that is currently on the page.`);
            }
            if (this._isDestroyed) {
                refuse('This embedded checkout object has already been destroyed.');
            }
            window.addEventListener('message', this._listen);
            container.replaceChildren(h('div', {id: 'embedded-checkout'}, this._frame));
        }

        unmount() {
            window.removeEventListener('message', this._listen);
            (this._frame.parentNode ?? this._frame).remove();
            this._frame.remove();
        }

        destroy() {
            this.unmount();
            this._isDestroyed = true;
            embedded = embedded === this ? null : embedded;
        }
    }

    const NEEDS = {payment: 'Payment', billingAddress: 'BillingAddress', shippingAddress: 'ShippingAddress', expressCheckout: 'ExpressCheckout', contactDetails: 'ContactDetails', linkSignup: 'LinkSignup', currencySelector: 'CurrencySelector', taxId: 'TaxId', terms: 'Terms'};

    /** A Checkout Session with elements, for a page that shows the order itself. */
    class CheckoutSdk {
        constructor(stripe, options) {
            this._stripe = stripe;
            this._typed = {};
            this._handlers = [];
            const defaults = options.defaultValues ?? {};
            Object.assign(this._typed, filled({email: defaults.email, phone: defaults.phoneNumber, billing: defaults.billingAddress, shipping: defaults.shippingAddress}) ?? {});
            this._group = new Elements(stripe, options.elementsOptions ?? {appearance: options.appearance});
            this._group._checkout = this;
            this._group._open = async () => {
                const known = await this._load();

                return known.error ? known : {ways: this._known._ways, mode: this._known._mode};
            };
            this._start = Promise.resolve(options.clientSecret ?? options.fetchClientSecret?.()).then((secret) => {
                this._secret = secret;

                return this._ask({do: 'session'});
            });
        }

        async _ask(what) {
            const answer = await this._stripe._ask({secret: this._secret, ...what});
            if (answer.session) {
                this._known = answer.session;
                this._tell();
            }

            return answer;
        }

        _load() {
            return this._start;
        }

        _tell() {
            const session = JSON.stringify(this._session());
            if (session !== this._last) {
                this._last = session;
                this._handlers.forEach((handler) => handler(this._session()));
            }
        }

        _address(mode) {
            const element = this._group._address(mode);
            if (!element?._map) {
                return this._typed[mode] ?? null;
            }
            const {name, address} = element._value();

            return {name, address};
        }

        _email() {
            return this._known?.email ?? this._typed.email ?? (this._group._find('contactDetails') ?? this._group._find('linkAuthentication'))?._fields[0]?.value ?? null;
        }

        _session() {
            const {_ways, _asksForCard, _mode, ...session} = this._known;
            const payment = this._group._find('payment');
            const isPaid = !_asksForCard || Boolean(payment?._isReady && payment._state().complete);
            const shipping = this._address('shipping');

            return {
                ...session, email: this._email() || null, phoneNumber: this._typed.phone ?? null, billingAddress: this._address('billing'), shippingAddress: shipping,
                canConfirm: session.status.type === 'open' && isPaid && Boolean(this._email()),
            };
        }

        /** What a page gets from an action: the session as it is then, or what went wrong. */
        async _did(what, code = null) {
            const answer = await this._ask(what);

            return answer.error ? {type: 'error', error: {message: answer.error.message, code}} : {type: 'success', session: this._session()};
        }

        async _type(name, value) {
            this._typed[name] = value ?? undefined;
            this._tell();

            return {type: 'success', session: this._session()};
        }

        _actions() {
            const unsupported = (name) => async () => refuse(`stripe-fake does not support ${name}() of a Checkout Session yet.`);

            return {
                getSession: () => this._session(),
                applyPromotionCode: (code) => this._did({do: 'session_code', code}, 'invalidCode'),
                removePromotionCode: () => this._did({do: 'session_no_code'}),
                updateShippingOption: (rate) => this._did({do: 'session_shipping', rate}),
                updateEmail: async (email) => (email !== null && !EMAIL.test(email)
                    ? {type: 'error', error: {message: email === '' ? 'Your email is incomplete.' : 'Your email is invalid.', code: email === '' ? 'incompleteEmail' : 'invalidEmail'}}
                    : this._type('email', email)),
                updatePhoneNumber: (phone) => this._type('phone', phone),
                updateBillingAddress: (address) => this._type('billing', address),
                updateShippingAddress: (address) => this._type('shipping', address),
                runServerUpdate: async (update) => {
                    try {
                        await update();
                    } catch (error) {
                        return {type: 'error', error: {message: error?.message ?? String(error), code: null}};
                    }

                    return this._did({do: 'session'});
                },
                validateElements: async () => {
                    const wrong = this._group._all.filter((element) => element._built).map((element) => ({element: element._type === 'address' ? `${element._options.mode}Address` : element._type, message: element._validate()?.message})).filter(({message}) => message);

                    return wrong.length === 0 ? {type: 'success', session: this._session()} : {type: 'error', error: {code: 'validation_error', message: wrong[0].message, validation_errors: wrong}};
                },
                confirm: (options) => this._confirm(options),
                ...Object.fromEntries(['updateIndividualName', 'updateBusinessName', 'updateLineItemQuantity', 'updateTaxIdInfo', 'addOptionalLineItem', 'removeOptionalLineItem'].map((name) => [name, unsupported(name)])),
            };
        }

        async _confirm({returnUrl, redirect = 'always', paymentMethod, email, phoneNumber, billingAddress, shippingAddress} = {}) {
            const failed = (error) => ({type: 'error', error: {code: error.code ?? null, message: error.message, ...(error.decline_code ? {paymentFailed: {declineCode: error.decline_code}} : {})}});
            if (paymentMethod) {
                refuse('stripe-fake cannot confirm a Checkout Session with a saved payment method yet. Use a Payment Element.');
            }
            const payment = this._group._find('payment');
            if (this._known._asksForCard && !payment) {
                refuse('confirm() needs a Payment Element on the page.');
            }
            const problem = this._group._validate();
            if (problem) {
                return failed(problem);
            }
            const paying = this._known._asksForCard ? payment._data().data : null;
            const billing = merged(paying?.billing_details, filled(this._address('billing') ?? {}), filled(billingAddress ?? {}));
            const shipping = filled(shippingAddress ?? this._address('shipping') ?? {});
            const details = filled({
                email: email ?? this._email() ?? billing.email, phone: phoneNumber ?? this._typed.phone ?? this._group._address('billing')?._map?.phone?.value ?? this._group._address('shipping')?._map?.phone?.value,
                name: billing.name, address: billing.address, shipping,
            });
            const send = (answer) => this._ask({do: 'session_confirm', details, ...(paying ? {data: paying} : {}), answer});
            let result = await send();
            const isElsewhere = result.approve && result.approve !== 'card';
            if (result.approve) {
                result = await send(await askBank(result.what, result.approve));
            }
            if (result.error) {
                return failed(result.error);
            }
            const back = returnUrl ?? result.returnUrl;
            if (redirect === 'if_required' && !isElsewhere) {
                return {type: 'success', session: this._session()};
            }
            if (!back) {
                refuse('confirm() needs a returnUrl, because the Checkout Session has no return_url.');
            }

            return goTo(new URL(back.replaceAll('{CHECKOUT_SESSION_ID}', this._known.id), window.location.href).href);
        }

        async loadActions() {
            const answer = await this._load();

            return answer.error ? {type: 'error', error: {message: answer.error.message, code: null}} : {type: 'success', actions: this._actions()};
        }

        on(name, handler) {
            if (name === 'change') {
                this._handlers.push(handler);
            }
        }

        changeAppearance(appearance) {
            this._group._options.appearance = appearance;
            this._group._all.forEach((element) => element._frame?.node.contentDocument && element._frame.look(element._frame.node.contentDocument, element._frame.node.contentDocument.adoptedStyleSheets[0]));
        }

        loadFonts() {}

        createForm() {
            return this._group.create('checkoutForm');
        }

        getForm() {
            return null;
        }
    }

    for (const [name, title] of Object.entries(NEEDS)) {
        const mode = {billingAddress: 'billing', shippingAddress: 'shipping'}[name];
        CheckoutSdk.prototype[`create${title}Element`] = function (options = {}) {
            const element = mode ? this._group.create('address', {...options, mode}) : this._group.create(name === 'linkSignup' ? 'linkAuthentication' : name, options);

            return element.on('change', () => this._known && this._tell());
        };
        CheckoutSdk.prototype[`get${title}Element`] = function () {
            return mode ? this._group._address(mode) : this._group._find(name === 'linkSignup' ? 'linkAuthentication' : name);
        };
    }

    /** The functions for one way to pay, such as confirmIdealPayment, and what Stripe calls it. */
    const BY_TYPE = {
        AmazonPay: 'amazon_pay', BacsDebit: 'bacs_debit', Bancontact: 'bancontact', Card: 'card', Eps: 'eps', Ideal: 'ideal', Klarna: 'klarna', P24: 'p24', PayByBank: 'pay_by_bank', PayPal: 'paypal', RevolutPay: 'revolut_pay', SepaDebit: 'sepa_debit',
        Twint: 'twint', UsBankAccount: 'us_bank_account',
    };
    /** What Stripe's script can do and this one cannot. */
    const UNSUPPORTED = [
        'collectBankAccountForPayment', 'collectBankAccountForSetup', 'collectBankAccountToken', 'collectFinancialConnectionsAccounts', 'confirmAcssDebitPayment', 'confirmAcssDebitSetup', 'confirmAffirmPayment', 'confirmAfterpayClearpayPayment',
        'confirmAlipayPayment', 'confirmAuBecsDebitPayment', 'confirmAuBecsDebitSetup', 'confirmBlikPayment', 'confirmBoletoPayment', 'confirmCashappPayment', 'confirmFpxPayment', 'confirmGiropayPayment', 'confirmGrabPayPayment', 'confirmOxxoPayment',
        'confirmPixPayment', 'confirmPromptPayPayment', 'confirmSofortPayment', 'confirmWechatPayPayment', 'createEphemeralKeyNonce', 'createSource', 'retrieveSource', 'verifyIdentity', 'verifyMicrodepositsForPayment', 'verifyMicrodepositsForSetup',
    ];

    class StripeFake {
        constructor(key, options = {}) {
            if (typeof key !== 'string' || key === '') {
                refuse('Missing value for Stripe(): apiKey should be a string.');
            }
            if (/^(sk|rk)_/.test(key)) {
                refuse('You should not use your secret key with Stripe.js.\n Please pass a publishable key instead.');
            }
            if (key.startsWith('pk_live_')) {
                refuse('stripe-fake refuses live keys. Use a test key.');
            }
            this._key = key;
            this._account = options.stripeAccount;
        }

        async _ask(what) {
            try {
                // Without a type of its own, a browser does not ask the server first.
                const answer = await fetch(`${SERVER}/_fake/elements`, {method: 'POST', body: JSON.stringify({key: this._key, account: this._account, ...what})});

                return await answer.json();
            } catch {
                return {error: {type: 'api_connection_error', message: `There is no answer from stripe-fake at ${SERVER}. Check that it runs, and that the Content-Security-Policy of the page allows it.`}};
            }
        }

        registerAppInfo() {}

        _registerWrapper() {}

        elements(options = {}) {
            return new Elements(this, {...options});
        }

        /* Payments and setups. */

        _checkSecret(secret, method, kind) {
            if (typeof secret !== 'string' || !SECRET.test(secret) || !secret.startsWith(kind)) {
                refuse(`Invalid value for ${method} intent secret: value should be a client secret of the form \${id}_secret_\${secret}. You specified: ${secret}.`);
            }
        }

        retrievePaymentIntent(secret) {
            this._checkSecret(secret, 'stripe.retrievePaymentIntent', 'pi_');

            return this._ask({do: 'retrieve', secret});
        }

        retrieveSetupIntent(secret) {
            this._checkSecret(secret, 'stripe.retrieveSetupIntent', 'seti_');

            return this._ask({do: 'retrieve', secret});
        }

        /** Does what the bank or the provider wants before the money moves. */
        async _act(result, secret, isHandled = true) {
            const intent = result.paymentIntent ?? result.setupIntent;
            const action = intent?.status === 'requires_action' ? intent.next_action : null;
            if (!isHandled || !action) {
                return result;
            }
            if (action.type === 'redirect_to_url') {
                return goTo(action.redirect_to_url.url);
            }
            if (action.type !== 'use_stripe_sdk') {
                return result;
            }

            return this._ask({do: await askBank(intent.amount === undefined ? 'To save it for later payments.' : `To pay: ${money(intent.amount, intent.currency)}`), secret});
        }

        async _confirm(options, kind) {
            const isPayment = kind === 'payment_intent';
            const method = isPayment ? 'stripe.confirmPayment()' : 'stripe.confirmSetup()';
            const {elements, confirmParams = {}, redirect = 'always'} = options;
            const secret = options.clientSecret ?? elements?._options.clientSecret;
            if (elements && !elements._options.clientSecret && !options.clientSecret) {
                refuse(`You must pass in a clientSecret when calling ${method}.`);
            }
            this._checkSecret(secret, method, isPayment ? 'pi_' : 'seti_');
            if (redirect !== 'if_required' && !confirmParams.return_url) {
                refuse(`${method}: the \`confirmParams.return_url\` argument is required unless passing \`redirect: 'if_required'\``);
            }
            let paying;
            if (elements) {
                if (!elements._options.clientSecret && !elements._isSubmitted) {
                    refuse(`elements.submit() must be called before ${method}. Call elements.submit() as soon as your customer presses pay, prior to any asynchronous work.`);
                }
                const problem = elements._validate();
                if (problem) {
                    return {error: problem};
                }
                paying = elements._collect(confirmParams, method);
            } else {
                const {payment_method: named, payment_method_data: data, confirmation_token: token, return_url, shipping, receipt_email} = confirmParams;
                paying = {payment_method: named, data, confirmation_token: token ?? options.confirmationToken, return_url, shipping, receipt_email};
            }
            const result = await this._act(await this._ask({do: 'confirm', secret, ...paying}), secret);
            const intent = result.paymentIntent ?? result.setupIntent;
            if (result.error || redirect === 'if_required') {
                return result;
            }
            const back = new URL(confirmParams.return_url, window.location.href);
            back.searchParams.set(kind, intent.id);
            back.searchParams.set(`${kind}_client_secret`, secret);
            back.searchParams.set('redirect_status', ['succeeded', 'requires_capture'].includes(intent.status) ? 'succeeded' : 'pending');

            return goTo(back.href);
        }

        confirmPayment(options = {}) {
            return this._confirm(options, 'payment_intent');
        }

        confirmSetup(options = {}) {
            return this._confirm(options, 'setup_intent');
        }

        /** What an application passes as payment_method: an ID, or details with an element inside. */
        _paying(type, given, method) {
            if (given === undefined || given === null) {
                return {};
            }
            if (typeof given === 'string') {
                return {payment_method: given};
            }
            const {[type]: source, billing_details: details, ...rest} = given;
            const read = this._read(type, source, method);

            return read.error ? read : {data: {...rest, type, [type]: read.details, billing_details: filled(merged(read.billing, details)) ?? {}}};
        }

        _read(type, source, method) {
            if (!(source instanceof Element)) {
                if (type === 'card' && !source?.token) {
                    refuse(`Invalid value for ${method}: ${type} should be an object or element. You specified: ${source}.`);
                }

                return {details: source ?? {}};
            }
            if (source._type === 'iban') {
                const problem = source._validate();

                return problem ? {error: problem} : {details: {iban: source._fields[0].value}};
            }
            const card = this._typedCard(source, method);

            return card.error ? card : {details: card.card, billing: card.billing};
        }

        /** The card in a Card Element, or in the three elements for its parts. */
        _typedCard(element, method) {
            if (!element._container) {
                refuse(`We could not retrieve data from the specified Element.\n              Please make sure the Element you are attempting to use is still mounted.`);
            }
            if (element._type === 'card') {
                const problem = element._validate();

                return problem ? {error: problem} : {card: cardOf(element._card), billing: element._billing()};
            }
            if (!(element instanceof CardPart)) {
                refuse(`Invalid value for ${method}: ${element._type} is no Element for a card.`);
            }
            const parts = ['cardNumber', 'cardExpiry', 'cardCvc'].map((type) => element._group._find(type));
            if (parts.some((part) => !part?._part)) {
                refuse(`${method} needs the cardNumber, cardExpiry and cardCvc Elements of the same group on the page.`);
            }
            const problem = parts.map((part) => part._validate()).find(Boolean);

            return problem ? {error: problem} : {card: cardOf({number: parts[0]._part, expiry: parts[1]._part, cvc: parts[2]._part})};
        }

        async _confirmBy(type, kind, name, secret, data = {}, {handleActions = true} = {}) {
            const method = `stripe.${name}`;
            this._checkSecret(secret, method, kind);
            const paying = this._paying(type, data.payment_method ?? (type === 'card' || data.payment_method === undefined && Object.keys(data).length === 0 ? undefined : {}), method);
            if (paying.error) {
                return {error: paying.error};
            }
            if (!paying.data && !paying.payment_method) {
                const known = await this._ask({do: 'retrieve', secret});
                if (known.error || (known.paymentIntent ?? known.setupIntent).status === 'requires_action') {
                    return known.error ? known : this._act(known, secret, handleActions);
                }
            }
            const {return_url, shipping, receipt_email, setup_future_usage} = data;

            return this._act(await this._ask({do: 'confirm', secret, ...paying, return_url, shipping, receipt_email, setup_future_usage}), secret, handleActions);
        }

        async handleNextAction({clientSecret: secret} = {}) {
            if (typeof secret !== 'string' || !SECRET.test(secret)) {
                refuse('stripe.handleNextAction() needs the clientSecret of a payment or a setup.');
            }
            const known = await this._ask({do: 'retrieve', secret});

            return known.error ? known : this._act(known, secret);
        }

        async handleCardAction(secret) {
            this._checkSecret(secret, 'stripe.handleCardAction', 'pi_');
            const known = await this._ask({do: 'retrieve', secret});
            if (!known.error && known.paymentIntent.status !== 'requires_action') {
                return {error: {type: 'invalid_request_error', code: 'payment_intent_unexpected_state', message: `handleCardAction: the PaymentIntent is not in the requires_action state. Its status is ${known.paymentIntent.status}.`}};
            }

            return known.error ? known : this._act(known, secret);
        }

        /* What the server of the application goes on with. */

        _submitted(elements, method) {
            if (!elements._isSubmitted) {
                refuse(`elements.submit() must be called before ${method}. Call elements.submit() as soon as your customer presses pay, prior to any asynchronous work.`);
            }
            const problem = elements._validate();

            return problem ? {error: problem} : null;
        }

        async createPaymentMethod(given = {}, older, details = {}) {
            const method = 'stripe.createPaymentMethod()';
            if (given.elements) {
                if (given.elements._options.paymentMethodCreation !== 'manual') {
                    refuse(`In order to call ${method}, you must pass \`paymentMethodCreation: 'manual'\` when creating the Elements group.`);
                }
                const problem = this._submitted(given.elements, method);

                return problem ?? this._ask({do: 'payment_method', data: this._ownData(given.elements._collect({payment_method_data: given.params}, method))});
            }
            // The older form is createPaymentMethod('card', element, {billing_details}).
            const {type, ...rest} = typeof given === 'string' ? {type: given, [given]: older, ...details} : given;
            if (typeof type !== 'string') {
                refuse(`Missing value for ${method}: type should be a string.`);
            }
            const paying = this._paying(type, rest, method);

            return paying.error ? {error: paying.error} : this._ask({do: 'payment_method', data: paying.data});
        }

        _ownData(collected) {
            return collected.data ?? refuse('stripe-fake cannot make a payment method from a saved one. Use its ID from the change event.');
        }

        async createConfirmationToken({elements, params = {}} = {}) {
            const method = 'stripe.createConfirmationToken()';
            if (!elements) {
                refuse(`${method} needs elements.`);
            }
            const problem = this._submitted(elements, method);

            return problem ?? this._ask({do: 'confirmation_token', ...elements._collect(params, method), setup_future_usage: elements._options.setupFutureUsage ?? (['setup', 'subscription'].includes(elements._options.mode) ? 'off_session' : undefined)});
        }

        async createToken(source, details = {}) {
            if (!(source instanceof Element) || source._type === 'iban') {
                refuse(`stripe-fake can make a token from a card element only. It got: ${source instanceof Element ? source._type : source}.`);
            }
            const card = this._typedCard(source, 'stripe.createToken()');

            return card.error ? card : this._ask({do: 'token', card: {address_zip: card.billing?.address?.postal_code, ...details, ...card.card}});
        }

        /** No wallet is here, as in most test browsers. */
        paymentRequest() {
            const request = {canMakePayment: async () => null, isShowing: () => false, show: () => refuse('show() can only be called when canMakePayment() finds a wallet, and stripe-fake has none.'), abort() {}, update() {}};

            return Object.assign(request, {on: () => request, once: () => request, off: () => request});
        }

        /* Checkout on the page. */

        async createEmbeddedCheckoutPage({clientSecret, fetchClientSecret, onComplete} = {}) {
            if (embedded) {
                refuse('You cannot have multiple Embedded Checkout objects.');
            }
            embedded = {};
            try {
                const secret = await (clientSecret ?? fetchClientSecret?.() ?? refuse('stripe.createEmbeddedCheckoutPage() needs a clientSecret or fetchClientSecret.'));
                const answer = await this._ask({do: 'session', secret});
                if (answer.error) {
                    refuse(answer.error.message);
                }
                embedded = new EmbeddedCheckout(answer.session, answer.uiMode, onComplete);

                return embedded;
            } catch (error) {
                embedded = null;

                throw error;
            }
        }

        initEmbeddedCheckout(options) {
            return this.createEmbeddedCheckoutPage(options);
        }

        initCheckoutElementsSdk(options = {}) {
            if (options.clientSecret === undefined && options.fetchClientSecret === undefined) {
                refuse('stripe.initCheckoutElementsSdk() needs the clientSecret of a Checkout Session.');
            }

            return new CheckoutSdk(this, options);
        }

        /** Before clover it was a promise of everything at once. */
        initCheckout(options = {}) {
            const sdk = this.initCheckoutElementsSdk(options);
            if (options.fetchClientSecret === undefined) {
                return sdk;
            }

            return sdk.loadActions().then(({error, actions}) => (error ? refuse(error.message) : Object.assign(sdk, actions, {session: actions.getSession})));
        }

        initCheckoutFormSdk() {
            return refuse('stripe-fake does not support stripe.initCheckoutFormSdk() yet. Use initCheckoutElementsSdk().');
        }

        /** The page that applications opened before a session had an address. */
        async redirectToCheckout({sessionId} = {}) {
            return sessionId ? goTo(`${SERVER}/c/pay/${sessionId}`) : refuse('stripe-fake can only redirect to a Checkout Session. Pass its sessionId.');
        }

        createRadarSession() {
            return Promise.resolve({radarSession: {id: 'rse_stripefake'}});
        }
    }

    for (const [name, type] of Object.entries(BY_TYPE)) {
        for (const [kind, start] of [['Payment', 'pi_'], ['Setup', 'seti_']]) {
            const method = `confirm${name}${kind}`;
            StripeFake.prototype[method] = function (secret, data, options) {
                return this._confirmBy(type, start, method, secret, data, options);
            };
        }
    }
    for (const name of UNSUPPORTED) {
        StripeFake.prototype[name] = () => refuse(`stripe-fake does not support stripe.${name}() yet.`);
    }

    const Stripe = function (key, options) {
        return new StripeFake(key, options);
    };
    Stripe.version = RELEASE;
    window.Stripe = Stripe;
})();
