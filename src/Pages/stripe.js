/*
 * The stand-in for Stripe's JavaScript that the local server of stripe-fake serves. It takes test cards only, and no real money moves.
 *
 * An element has the names of its fields, its labels and its events from Stripe, so that one browser test fits both. It looks plain, like
 * the other pages of stripe-fake. What it does not know fails with a message instead of doing nothing.
 */
(() => {
    'use strict';

    const RELEASE = '__RELEASE__';
    const CURRENCIES = '__CURRENCIES__';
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
    const NAMES = {apple_pay: 'Apple Pay', google_pay: 'Google Pay', ...'__NAMES__', ideal: 'iDEAL | Wero'};
    const TAX_IDS = '__TAX_IDS__';

    class IntegrationError extends Error {
        constructor(message) {
            super(message);
            this.name = 'IntegrationError';
        }
    }

    const refuse = (message) => {
        throw new IntegrationError(message);
    };

    /* ---------------------------------------------------------------- Its languages */

    const WORDS = '__WORDS__';
    const SHARED = '__SHARED__';
    let language = 'en';
    /** Errors of the server that a customer reads. */
    const LOCAL = [
        'Your card has been declined.', 'Your card was declined.', 'Your card was declined. You can call your bank for details.', 'Your card has insufficient funds. Try a different card.', 'Your card has expired.', 'A processing error occurred.',
        "Your card's security code is incorrect.", 'We are unable to authenticate your payment method. Please choose a different payment method and try again.', 'This field is incomplete.',
    ];
    /** Takes a locale of Stripe's. With "auto" or without one, the browser says which language it is. */
    const speak = (locale) => {
        const name = (locale === undefined || locale === 'auto' ? navigator.language : locale).toLowerCase();
        const known = [name, name.split('-')[0]].flatMap((one) => Object.keys(WORDS).filter((other) => other.toLowerCase() === (SHARED[one] ?? one).toLowerCase()));
        language = known[0] ?? 'en';
    };
    /** A text in the language of the page, or as it is where there is none. */
    const t = (text, values = {}) => {
        const found = language === 'en' ? text : WORDS[language][text] ?? (/^Your .+ is incomplete\.$/.test(text) ? WORDS[language]['This field is incomplete.'] : text);

        return Object.entries(values).reduce((written, [name, value]) => written.replace(`{${name}}`, () => value), found);
    };

    const isMap = (value) => value !== null && typeof value === 'object' && !Array.isArray(value);
    const validation = (code, message) => ({type: 'validation_error', code, message: t(message)});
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
        .dialog iframe{width:min(26rem,calc(100vw - 2rem));height:16rem;max-height:calc(100vh - 2rem);border:0;border-radius:.75rem;background:#fff}
        .question{font:16px/1.5 var(--font);color:var(--ink);padding:1.5rem;max-height:100vh;overflow:auto}
        .question h1{font-size:1.25rem;line-height:1.25;margin:0 0 .75rem}
        .question .actions{display:flex;gap:.5rem;margin:1rem 0 0}
        .express{display:grid;gap:calc(var(--space)*2)}
        .express button{background:#000;border-color:#000;color:#fff;font-weight:550;width:100%}
        .express .white{background:#fff;color:#000}
        .main{background:var(--brand);border-color:var(--brand);color:#fff}`;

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
            Object.assign(page.documentElement, {lang: language, dir: ['ar', 'he'].includes(language) ? 'rtl' : 'ltr'});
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
        phone: (text) => (digits(text).length < 6 ? validation('incomplete_phone_number', 'Your phone number is incomplete.') : null),
        name: (text) => (text.trim() === '' ? validation('incomplete_name', 'Please provide your full name.') : null),
        nameOfIdeal: (text) => (text.trim().length < 3 ? validation('invalid_name_ideal', 'Name must be at least 3 characters long') : null),
        address: (text) => (text.trim() === '' ? validation('incomplete_address', 'This field is incomplete.') : null),
        iban: (text) => {
            const iban = text.replace(/\s/g, '').toUpperCase();
            if (iban.length < 15) {
                return validation('incomplete_iban', 'The IBAN you entered is incomplete.');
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
        constructor({name, id, label: named, placeholder: hint, spoken: said, check, format, value = '', options, isOptional = false, isBare = false, onchange, ...attributes}) {
            const [label, placeholder, spoken] = [named, hint, said].map((text) => (typeof text === 'string' ? t(text) : text));
            this.name = name;
            this.format = format ?? ((text) => text);
            this.check = check ?? (() => null);
            this.isOptional = isOptional;
            this.isLeft = false;
            this.isShown = true;
            this.label = label ? h('label', {class: 'Label', for: id}, label) : null;
            const given = {name, id, placeholder, 'aria-label': spoken, 'aria-invalid': 'false', 'aria-required': isOptional ? null : 'true', class: isBare ? null : 'Input', ...attributes};
            this.input = options
                ? h('select', given, options.map(([code, text]) => h('option', {value: code}, code === '' ? t(text) : text)))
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
            const names = new Intl.DisplayNames([language], {type: 'region'});

            return (code) => names.of(code);
        } catch {
            return (code) => code;
        }
    };
    const countries = (codes) => {
        const nameOf = countryNames();

        return codes.map((code) => [code, nameOf(code)]).sort(([, one], [, other]) => one.localeCompare(other, language));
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

        hasRegisteredListener(name) {
            return this._handlers.some((one) => one.name === name);
        }

        removeAllListeners(name) {
            this._handlers = this._handlers.filter((one) => name !== undefined && one.name !== name);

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
                const isNew = !this._isReady;
                const tellsReady = () => {
                    this._isReady = true;
                    this._emit('ready', this._aboutReady?.() ?? {});
                    if (this._wantsFocus) {
                        this.focus();
                    }
                };
                // The Payment Element is ready before it tells of its first state, and the others after it. The older ones only tell of a change.
                if (isNew && this instanceof PaymentElement) {
                    tellsReady();
                }
                this._changed(!isNew || this instanceof BareElement);
                if (!this._isReady) {
                    tellsReady();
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

    /* The other names that Stripe's script has for the same. */
    Object.assign(Element.prototype, {addEventListener: Element.prototype.on, addListener: Element.prototype.on, removeEventListener: Element.prototype.off, removeListener: Element.prototype.off});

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

            return {error, value: undefined, empty, complete, country: this._fields[0].value.slice(0, 2), bankName: /^DE\d\d37040044/.test(this._fields[0].value.replace(/\s/g, '')) ? 'COMMERZBANK' : ''};
        }
    }

    /** Which details of the customer each way to pay needs. */
    const NEEDED = {
        card: ['country', 'postal_code'], us_bank_account: ['name', 'email'], sepa_debit: ['name', 'email'], bacs_debit: ['name', 'email', 'line1', 'city', 'postal_code'], klarna: ['email', 'country'], p24: ['name', 'email'], eps: ['name'], bancontact: ['name'], ideal: ['name'],
        acss_debit: ['name', 'email'], au_becs_debit: ['name', 'email'], nz_bank_account: ['name', 'email'], afterpay_clearpay: ['name', 'email'], bizum: ['phone'], boleto: ['name', 'email', 'line1', 'city', 'state', 'postal_code', 'country'], kakao_pay: ['email'],
        konbini: ['name', 'email'], mb_way: ['phone'], multibanco: ['email'], oxxo: ['name', 'email'], payto: ['name'], pix: ['name', 'email'], upi: ['name', 'line1', 'city', 'state', 'postal_code', 'country'],
    };
    /** Where the customers of some of them live. */
    const HOMES = {bacs_debit: 'GB', boleto: 'BR', upi: 'IN'};
    const BANKS = {
        eps: 'arzte_und_apotheker_bank austrian_anadi_bank_ag bank_austria bankhaus_carl_spangler bankhaus_schelhammer_und_schattera_ag bawag_psk_ag bks_bank_ag brull_kallmus_bank_ag btv_vier_lander_bank capital_bank_grawe_gruppe_ag deutsche_bank_ag dolomitenbank easybank_ag erste_bank_und_sparkassen hypo_alpeadriabank_international_ag hypo_bank_burgenland_aktiengesellschaft hypo_noe_lb_fur_niederosterreich_u_wien hypo_oberosterreich_salzburg_steiermark hypo_tirol_bank_ag hypo_vorarlberg_bank_ag marchfelder_bank oberbank_ag raiffeisen_bankengruppe_osterreich schoellerbank_ag sparda_bank_wien volksbank_gruppe volkskreditbank_ag vr_bank_braunau',
        fpx: 'affin_bank agrobank alliance_bank ambank bank_islam bank_muamalat bank_of_china bank_rakyat bsn cimb hong_leong_bank hsbc kfh maybank2e maybank2u ocbc pb_enterprise public_bank rhb standard_chartered uob',
        ideal: 'abn_amro asn_bank bunq handelsbanken ing knab moneyou n26 rabobank regiobank revolut sns_bank triodos_bank van_lanschot yoursafe',
        p24: 'alior_bank bank_millennium bank_nowy_bfg_sa bank_pekao_sa banki_spbdzielcze blik bnp_paribas boz citi_handlowy credit_agricole envelobank etransfer_pocztowy24 getin_bank ideabank ing inteligo mbank_mtransfer nest_przelew noble_pay pbac_z_ipko plus_bank santander_przelew24 tmobile_usbugi_bankowe toyota_bank volkswagen_bank',
    };
    const banksOf = (type) => [['', 'Select bank'], ...BANKS[type].split(' ').map((bank) => [bank, bank.replaceAll('_', ' ').replace(/^./, (letter) => letter.toUpperCase())])];
    const chosenBank = (text) => (text === '' ? validation('incomplete_bank', 'Please select a bank.') : null);
    /** The numbers that stand for a bank account in each country: the name, the label, and how long it is. */
    const ACCOUNT_FIELDS = {
        us_bank_account: [['routing', 'routingNumber', 'Routing number', 9], ['account', 'accountNumber', 'Account number', 4]],
        bacs_debit: [['routing', 'sortCode', 'Sort code', 6], ['account', 'accountNumber', 'Account number', 8]],
        acss_debit: [['transit', 'transitNumber', 'Transit number', 5], ['institution', 'institutionNumber', 'Institution number', 3], ['account', 'accountNumber', 'Account number', 5]],
        au_becs_debit: [['bsb', 'auBsb', 'BSB', 6], ['account', 'auBankAccountNumber', 'Account number', 5]],
        nz_bank_account: [['bank', 'bankCode', 'Bank', 2], ['branch', 'branchCode', 'Branch', 4], ['account', 'accountNumber', 'Account number', 7], ['suffix', 'suffix', 'Suffix', 2]],
    };
    const accountCheck = (length, what) => (text) => (digits(text).length < length ? validation('incomplete_account_number', `Your ${what} is incomplete.`) : null);
    const TEST_CARDS = [['4242 4242 4242 4242', 'Pays'], ['4000 0025 0000 3155', 'Asks to authenticate'], ['4000 0000 0000 0002', 'Is declined'], ['4000 0000 0000 9995', 'Has too little money']];
    const TEST_ACCOUNTS = {
        us_bank_account: {account: '000123456789', routing: '110000000'}, bacs_debit: {account: '00012345', routing: '108800'}, sepa_debit: {iban: 'DE89 3704 0044 0532 0130 00'}, acss_debit: {account: '000123456789', transit: '11000', institution: '000'},
        au_becs_debit: {account: '000123456', bsb: '000000'}, nz_bank_account: {bank: '11', branch: '0000', account: '0000000', suffix: '010'}, payto: {pay_id: 'ada+succeed@example.com'},
    };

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
            this._ways = [...this._wallets(about), ...about.ways].sort((one, other) => place(one) - place(other));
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
            this._active = this._ways.includes(this._active) ? this._active : this._ways.find((type) => !WALLETS[type]) ?? this._ways[0];
            // Without a card in front, Stripe opens none of them by itself.
            this._isCollapsed = (layout.defaultCollapsed ?? (!this._isTabs && !['card', ...Object.keys(WALLETS)].includes(this._ways[0]))) && this._ways.length > 1 && this._saved.length === 0;
            this._opensToCheck = layout.defaultCollapsed === undefined;
            for (const type of this._ways) {
                this._panels[type] ??= this._panel(type);
            }
            this._root.append(...this._savedList(), this._new = h('div', {}, this._ways.length === 1 ? this._panels[this._ways[0]].node : this._isTabs ? this._tabs() : this._accordion()), ...[this._saveBox(about)].filter(Boolean), h('p', {class: 'soft'}, 'stripe-fake: use test cards only. No real money moves.'));
            this._choose(this._active, true);
        }

        /** Those that this browser has. They pay with a card. */
        _wallets(about) {
            return about.ways.includes('card') ? Object.keys(WALLETS).filter((type) => hasWallet(type) && this._options.wallets?.[WALLETS[type]] !== 'never') : [];
        }

        _tabs() {
            this._heads = Object.fromEntries(this._ways.map((type) => [type, h('button', {type: 'button', role: 'tab', id: `${type}-tab`, value: type, class: 'Tab', 'data-testid': type, 'aria-controls': `${type}-panel`, onclick: () => this._choose(type)}, t(NAMES[type]))]));
            for (const type of this._ways) {
                const node = this._panels[type].node;
                Object.entries({id: `${type}-panel`, role: 'tabpanel', 'aria-labelledby': `${type}-tab`}).forEach(([name, value]) => node.setAttribute(name, value));
            }

            return [h('div', {class: 'tabs', role: 'tablist', 'aria-label': t('Payment method')}, Object.values(this._heads)), ...this._ways.map((type) => this._panels[type].node)];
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
                this._heads[type] = h('div', {role: 'button', tabindex: '0', 'data-value': type, 'data-testid': type, onclick: press, onkeydown: press}, t(NAMES[type]));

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

            return [h('div', {role: 'radiogroup', 'aria-label': t('Saved payment methods'), 'data-testid': 'saved-payment-methods'}, this._saved.map((method) => option(method.id, `${method.card.brand} •••• ${method.card.last4}, ${String(method.card.exp_month).padStart(2, '0')} / ${String(method.card.exp_year).slice(-2)}`)), option('', t('New payment method')))];
        }

        _saveBox(about) {
            this._save = about.maySave ? {input: h('input', {type: 'checkbox', name: 'savePaymentMethod', id: 'payment-savePaymentMethodInput'})} : null;
            if (this._save) {
                this._save.node = h('label', {class: 'choice'}, this._save.input, h('span', {}, t('Save payment details for future purchases')));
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
            if (ACCOUNT_FIELDS[type]) {
                for (const [key, name, label, length] of ACCOUNT_FIELDS[type]) {
                    fields[key] = new Field({name, id: `payment-${name}Input`, label, inputmode: 'numeric', check: accountCheck(length, label.toLowerCase())});
                }
                nodes.push(h('div', {class: 'pair'}, Object.values(fields).map((field) => field.node)));
            }
            if (type === 'fpx') {
                fields.bank = new Field({name: 'bank', id: 'payment-bankInput', label: 'Bank', options: banksOf('fpx'), check: chosenBank});
                nodes.push(fields.bank.node);
            }
            if (type === 'blik') {
                fields.code = new Field({name: 'blikCode', id: 'payment-blikCodeInput', label: 'BLIK code', placeholder: '123456', inputmode: 'numeric', format: (text) => digits(text).slice(0, 6), check: (text) => (text.length < 6 ? validation('incomplete_blik_code', 'Your BLIK code is incomplete.') : null)});
                nodes.push(fields.code.node);
            }
            if (type === 'payto') {
                fields.pay_id = new Field({name: 'payId', id: 'payment-payIdInput', label: 'PayID', placeholder: 'ada+succeed@example.com', check: (text) => (text.trim() === '' ? validation('incomplete_pay_id', 'Your PayID is incomplete.') : null)});
                nodes.push(fields.pay_id.node);
            }
            if (type === 'boleto' || type === 'pix') {
                fields.tax_id = new Field({name: 'taxId', id: 'payment-taxIdInput', label: 'CPF or CNPJ', placeholder: '000.000.000-00', check: (text) => (digits(text).length < 11 ? validation('incomplete_tax_id', 'Your tax ID is incomplete.') : null)});
                nodes.push(fields.tax_id.node);
            }
            if (type !== 'card' && type !== 'sepa_debit' && !ACCOUNT_FIELDS[type]) {
                nodes.push(h('p', {class: 'soft'}, WALLETS[type] || type === 'link' ? t('Another step will appear to pay with {name}.', {name: NAMES[type]}) : t('After submission, you will be asked to approve the payment with {name}.', {name: NAMES[type]})));
            }
            // The bank account behind these two is saved, and Stripe wants to know whose it is.
            const wanted = [...(NEEDED[type] ?? []), ...(this._about.saves && ['ideal', 'bancontact'].includes(type) ? ['name', 'email'] : [])].filter((name, place, all) => all.indexOf(name) === place && !this._isElsewhere(name));
            const pair = [];
            const settings = {
                name: {label: 'Full name', check: checks.name, autocomplete: 'billing name', value: defaults.name ?? ''},
                email: {label: 'Email', type: 'email', check: checks.email, autocomplete: 'billing email', value: defaults.email ?? ''},
                phone: {label: 'Phone number', type: 'tel', check: checks.phone, autocomplete: 'billing tel', value: defaults.phone ?? ''},
                state: {name: 'administrativeArea', label: 'State', check: checks.address, autocomplete: 'billing address-level1', value: defaults.address?.state ?? ''},
                line1: {name: 'addressLine1', label: 'Address', check: checks.address, autocomplete: 'billing address-line1', value: defaults.address?.line1 ?? ''},
                city: {name: 'locality', label: 'City', check: checks.address, autocomplete: 'billing address-level2', value: defaults.address?.city ?? ''},
                country: {label: 'Country', options: countries(COUNTRIES), autocomplete: 'billing country', value: defaults.address?.country ?? HOMES[type] ?? 'US'},
                postal_code: {name: 'postalCode', label: 'ZIP code', placeholder: '12345', autocomplete: 'billing postal-code', value: defaults.address?.postal_code ?? ''},
            };
            for (const name of wanted) {
                const id = settings[name].name ?? name;
                const field = fields[name] = new Field({name: id, id: `payment-${id}Input`, ...settings[name], ...(name === 'name' && type === 'ideal' ? {check: checks.nameOfIdeal} : {})});
                (name === 'country' || name === 'postal_code' ? pair : nodes).push(field.node);
            }
            if (fields.postal_code) {
                const fit = () => {
                    const country = fields.country?.value ?? defaults.address?.country ?? HOMES[type] ?? 'US';
                    fields.postal_code.check = checkPostcode(country);
                    fields.postal_code.label.textContent = t(postcodeOf(country));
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
                return h('details', {}, h('summary', {}, t('Fill in a test card')), h('div', {class: 'cards'}, TEST_CARDS.map(([number, what]) => h('button', {type: 'button', onclick: fill({number, expiry: `12${year}`, cvc: '123', ...(fields.postal_code?.isShown && !fields.postal_code.value ? {postal_code: '12345'} : {})})}, h('span', {}, t(what)), h('span', {dir: 'ltr'}, number)))));
            }
            if (!TEST_ACCOUNTS[type]) {
                return null;
            }
            const {account, iban, pay_id: payId} = TEST_ACCOUNTS[type];

            return h('details', {}, h('summary', {}, t('Fill in a test account')), h('div', {class: 'cards'}, h('button', {type: 'button', onclick: fill(TEST_ACCOUNTS[type])}, h('span', {}, t('Its money comes later')), h('span', {dir: 'ltr'}, iban ?? payId ?? account))));
        }

        _state() {
            const {empty, complete, error} = super._state();
            const map = this._panels?.[this._active]?.map ?? {};
            if (this._chosen) {
                const method = this._saved.find((one) => one.id === this._chosen);
                const {tax_id: _, ...details} = method.billing_details;

                return {collapsed: false, empty: false, complete: true, value: {type: method.type, payment_method: {id: method.id, billing_details: details, type: method.type}}};
            }
            const typed = Object.entries(map).filter(([name]) => name !== 'country').every(([, field]) => field.value === '');
            const details = {
                ...(map.name ? {name: map.name.value} : {}), ...(map.email ? {email: map.email.value} : {}),
                ...(map.country || map.postal_code ? {address: {...(map.country ? {country: map.country.value} : {}), ...(map.postal_code?.isShown ? {postalCode: map.postal_code.value} : {})}} : {}),
            };

            return {
                ...(error ? {error} : {}), collapsed: Boolean(this._isCollapsed), empty: typed || empty, complete: this._active !== null && !this._isCollapsed && complete,
                value: {type: this._active, ...(Object.keys(details).length > 0 && !this._isCollapsed ? {billingDetails: details} : {})},
            };
        }

        _validate() {
            if (!this._isReady) {
                return validation('incomplete_payment_details', 'The Payment Element has not loaded yet. Wait for its ready event.');
            }
            if (this._isCollapsed && this._opensToCheck) {
                this._choose(this._active);
            }
            if (this._active === null || this._isCollapsed) {
                return validation('incomplete_payment_details', 'Please complete your payment details.');
            }

            const problem = this._chosen ? null : super._validate();

            return problem && {...problem, extra_fields: {localized: true}};
        }

        /** What the customer pays with, as stripe.createPaymentMethod() takes it. */
        _data() {
            if (this._chosen) {
                return {payment_method: this._chosen};
            }
            const map = this._panels[this._active].map;
            const defaults = this._options.defaultValues?.billingDetails ?? {};
            if (this._sheet) {
                const sheet = this._sheet;
                this._sheet = null; // Another attempt asks again.

                return {data: merged(dataOf(sheet), {billing_details: merged(sheet.billing, filled({name: defaults.name, email: defaults.email, phone: defaults.phone, address: defaults.address}))})};
            }
            const detail = (name) => (map[name]?.isShown ? map[name].value : undefined);
            const details = {
                card: () => cardOf(map),
                sepa_debit: () => ({iban: map.iban.value}),
                us_bank_account: () => ({routing_number: map.routing.value, account_number: map.account.value}),
                bacs_debit: () => ({sort_code: map.routing.value, account_number: map.account.value}),
                acss_debit: () => ({transit_number: map.transit.value, institution_number: map.institution.value, account_number: map.account.value}),
                au_becs_debit: () => ({bsb_number: map.bsb.value, account_number: map.account.value}),
                nz_bank_account: () => ({bank_code: map.bank.value, branch_code: map.branch.value, account_number: map.account.value, suffix: map.suffix.value}),
                fpx: () => ({bank: map.bank.value}),
                payto: () => ({pay_id: map.pay_id.value.trim()}),
                boleto: () => ({tax_id: map.tax_id.value}),
                pix: () => ({tax_id: map.tax_id.value}),
            }[this._active]?.() ?? {};

            const options = {blik: () => ({code: map.code.value}), wechat_pay: () => ({client: 'web'})}[this._active]?.();

            return {...(options ? {options: {[this._active]: options}} : {}), data: {
                type: this._active,
                [this._active]: details,
                billing_details: filled(merged(
                    {name: defaults.name, email: defaults.email, phone: defaults.phone, address: defaults.address},
                    filled({name: detail('name'), email: detail('email'), phone: detail('phone'), address: {country: detail('country'), postal_code: detail('postal_code'), line1: detail('line1'), city: detail('city'), state: detail('state')}}),
                )),
                ...(this._save?.input.checked && this._active === 'card' ? {allow_redisplay: 'always'} : {}),
            }, ...(this._save?.input.checked && this._about.saveUsage ? {setup_future_usage: this._about.saveUsage} : {})};
        }

        /** What the application promised to send itself, because it told the element never to ask for it. */
        _missing(given, method) {
            for (const name of NEEDED[this._active] ?? []) {
                const path = ['name', 'email', 'phone'].includes(name) ? [name] : ['address', name];
                if (!this._chosen && this._isElsewhere(name) === 'never' && path.reduce((value, one) => value?.[one], given) === undefined) {
                    refuse(`You specified "never" for fields.billing_details.${path.join('.')} when creating the payment Element, but did not pass confirmParams.payment_method_data.billing_details.${path.join('.')} when calling ${method}. If you opt out of collecting data via the payment Element using the fields option, the data must be passed in when calling ${method}.`);
                }
            }
        }

        /** Opens the window in which the customer pays with a wallet or with Link, unless they were there already. */
        async _prepare() {
            if (this._chosen || this._sheet || (!WALLETS[this._active] && this._active !== 'link')) {
                return null;
            }
            const {amount, currency} = this._group._price();
            const email = this._group._find('linkAuthentication')?._fields[0]?.value ?? this._options.defaultValues?.billingDetails?.email;
            this._sheet = await openWallet({type: this._active, amount, currency, wants: {email: this._active === 'link', defaultEmail: email}});

            return this._sheet ? null : validation('payment_canceled', `The customer closed ${NAMES[this._active]}.`);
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
            super(group, type, type === 'shippingAddress' ? {...options, mode: 'shipping'} : options);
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
            const allowed = this._options.allowedCountries ?? this._group._checkout?._countries(this._options.mode) ?? COUNTRIES;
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
                map.postcode.label.textContent = t(postcodeOf(country));
                map.postcode.show(!WITHOUT_POSTCODE.includes(country));
            };
            fit(address.state ?? '');
            map.country.input.addEventListener('input', () => fit(), true);
            if (this._options.fields?.phone === 'always') {
                map.phone = field('phone', {label: 'Phone number', type: 'tel', fill: 'tel', isOptional: this._options.validation?.phone?.required === 'never', check: checks.phone, value: defaults.phone ?? ''});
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

    /** An email address for Link, which would remember the customer. Paying works without it. */
    class LinkSignupElement extends Element {
        _title() {
            return 'Secure Link signup frame';
        }

        _build() {
            const field = this._add(new Field({name: 'email', id: 'linkSignup-emailInput', label: 'Email for Link (optional)', type: 'email', check: (text) => (text === '' ? null : checks.email(text)), isOptional: true, value: this._options.defaultValues?.email ?? ''}));
            this._root.append(field.node, h('p', {class: 'soft'}, 'stripe-fake: no account is made for Link.'));
        }
    }

    /* The next ones belong to Checkout, and show what its session asks for. */

    const needsCheckout = (element) => element._group._checkout ?? refuse(`The ${element._type} Element works with a Checkout Session only. Use stripe.initCheckoutElementsSdk().`);

    class TaxIdElement extends Element {
        _title() {
            return 'Secure tax ID input frame';
        }

        _build() {
            const defaults = this._options.defaultValues ?? {};
            const both = (name, label, check, more) => this._add(new Field({name, id: `taxId-${name}Input`, label, check: (text) => (Object.values(this._map).every((field) => field.value === '') ? null : check(text)), ...more}));
            const need = (code, message) => (text) => (text.trim() === '' ? validation(code, message) : null);
            this._map = {};
            this._map.type = both('taxIdType', 'Kind of tax ID', need('incomplete_tax_id', 'Choose the kind of tax ID.'), {options: [['', 'Select'], ...TAX_IDS.map((type) => [type, type.toUpperCase().replaceAll('_', ' ')])], value: defaults.taxIdType ?? ''});
            this._map.id = both('taxId', 'Tax ID (optional)', need('incomplete_tax_id', 'Your tax ID is incomplete.'), {value: defaults.taxId ?? ''});
            this._map.name = both('businessName', 'Business name', need('incomplete_name', 'Your business name is incomplete.'), {value: defaults.businessName ?? ''});
            this._root.append(h('div', {class: 'pair'}, this._map.type.node, this._map.id.node), this._map.name.node);
        }

        _state() {
            const {empty, complete} = super._state();
            const {type, id, name} = this._map;

            return {empty, complete: complete && !empty, visible: true, value: {businessName: name.value, externalTaxId: id.value, taxIdType: type.value}};
        }

        async getValue() {
            await this._built;

            return {elementType: 'taxId', ...this._state()};
        }

        _info() {
            return this._map && this._map.id.value !== '' ? {taxId: {type: this._map.type.value, value: this._map.id.value}, businessName: this._map.name.value} : null;
        }
    }

    class TermsElement extends Element {
        _title() {
            return 'Secure terms frame';
        }

        async _build() {
            const checkout = needsCheckout(this);
            await checkout._load();
            const box = h('input', {type: 'checkbox', id: 'terms-checkbox', onchange: () => {
                this._isAgreed = box.checked;
                this._problem.textContent = '';
                this._changed();
            }});
            this._isAsked = checkout._known?._asksForTerms === true;
            this._problem = h('p', {class: 'Error', role: 'alert'});
            if (this._isAsked) {
                this._root.append(h('label', {class: 'choice'}, box, h('span', {}, t('I agree to the terms of service'))), this._problem);
            }
        }

        _state() {
            return {empty: !this._isAgreed, complete: !this._isAsked || this._isAgreed === true};
        }

        _validate() {
            if (this._state().complete) {
                return null;
            }
            const problem = validation('terms_of_service', 'Agree to the terms of service first.');
            this._problem.textContent = problem.message;

            return problem;
        }
    }

    class CurrencySelectorElement extends Element {
        _title() {
            return 'Secure currency selector frame';
        }

        async _build() {
            const checkout = needsCheckout(this);
            await checkout._load();
            const draw = () => {
                const {currencyOptions, currency} = checkout._known ?? {};
                const buttons = (currencyOptions ?? []).map((one) => h('button', {type: 'button', class: one.currency === currency ? 'main' : null, 'aria-pressed': String(one.currency === currency), onclick: () => checkout._ask({do: 'session_currency', currency: one.currency})}, `${one.currency.toUpperCase()} ${one.amount}`));
                this._root.replaceChildren(...(buttons.length === 0 ? [] : [h('div', {class: 'actions', role: 'group', 'aria-label': t('Currency')}, buttons)]));
            };
            checkout._watch(draw);
            draw();
        }

        _state() {
            return {empty: false, complete: true};
        }

        _changed() {}
    }

    /** All of Checkout in one element, made of the others. @see https://docs.stripe.com/js/custom_checkout */
    class CheckoutFormElement extends Element {
        _title() {
            return 'Secure checkout form frame';
        }

        async _build() {
            const checkout = needsCheckout(this);
            const answer = await checkout._load();
            if (answer.error) {
                this._isFailed = true;
                this._emit('loaderror', {error: answer.error});
                console.error(`stripe-fake: the Checkout form could not load. ${answer.error.message}`);

                return;
            }
            const known = checkout._known;
            const {expressCheckout = {}, features = {}, contacts} = this._options;
            const parts = [
                ['expressCheckout', expressCheckout], ...(known.email ? [] : [['contactDetails', {}]]), ...(known._countries.length > 0 ? [['shippingAddress', {contacts, fields: {phone: known._asksForPhone ? 'always' : 'auto'}}]] : []),
                ...(known._asksForAddress ? [['address', {mode: 'billing', contacts}]] : []), ...(known._asksForTaxId ? [['taxId', {}]] : []), ...(known.currencyOptions ? [['currencySelector', {}]] : []), ...(known._asksForCard ? [['payment', {wallets: {applePay: 'never', googlePay: 'never'}}]] : []), ...(known._asksForTerms ? [['terms', {}]] : []),
            ];
            const nodes = [];
            this._parts = [];
            for (const [type, options] of parts) {
                const part = this._group.create(type, options);
                part._built = Promise.resolve(part._build());
                await part._built;
                part._isReady = true;
                part.on('change', () => {
                    checkout._moved(part);
                    this._changed();
                });
                if (type === 'expressCheckout') {
                    part.on('confirm', (event) => this._emit('confirm', {...event, elementType: this._type}));
                    part.on('cancel', () => this._emit('cancel'));
                }
                this._parts.push(part);
                nodes.push(part._root);
            }
            const order = h('div', {});
            const problem = h('p', {class: 'Error', role: 'alert'});
            const code = new Field({name: 'promotionCode', id: 'checkoutForm-promotionCodeInput', label: 'Promotion code', isOptional: true});
            const pay = h('button', {type: 'button', class: 'main', 'data-testid': 'checkout-form-submit', onclick: () => {
                const wrong = this._group._validate();
                if (!wrong) {
                    this._emit('confirm', {});
                }
            }});
            const tell = async (what) => {
                const {error} = await checkout._ask(what);
                problem.textContent = error?.message ?? '';
            };
            const draw = () => {
                const session = checkout._known;
                const row = (name, {amount}) => h('p', {class: 'soft'}, `${name}: ${amount}`);
                order.replaceChildren(
                    ...session.lineItems.map((line) => row(`${line.name}${line.quantity > 1 ? ` × ${line.quantity}` : ''}`, line.subtotal)),
                    ...[['Discount', 'discount'], ['Delivery', 'shippingRate'], ['Tax', 'taxExclusive']].filter(([, name]) => session.total[name].minorUnitsAmount > 0).map(([label, name]) => row(t(label), session.total[name])),
                    ...(session.optionalItems ?? []).map((item) => h('label', {class: 'choice'}, h('input', {type: 'checkbox', checked: item.isSelected, onchange: () => tell({do: 'session_optional', price: item.priceId, isAdded: !item.isSelected})}), h('span', {}, `${t('Add')} ${item.name}, ${item.unitAmount.amount}`))),
                    ...(session.shippingOptions.length < 2 ? [] : [h('div', {role: 'radiogroup', 'aria-label': t('Delivery option')}, session.shippingOptions.map((option) => h('label', {class: 'choice'}, h('input', {type: 'radio', name: 'shippingOption', value: option.id, checked: option.id === session.shipping?.shippingOption.id, onchange: () => tell({do: 'session_shipping', rate: option.id})}), h('span', {}, `${option.displayName}, ${option.amount}`))))]),
                );
                pay.textContent = session._mode === 'setup' ? t('Save') : t(session._mode === 'subscription' ? 'Subscribe and pay {amount}' : 'Pay {amount}', {amount: session.total.total.amount});
            };
            checkout._watch(draw);
            draw();
            this._root.append(order, ...(known._takesCodes && features.promotionCodeCollection !== 'never' ? [h('div', {class: 'pair'}, code.node, h('button', {type: 'button', onclick: () => tell({do: 'session_code', code: code.value})}, t('Apply')))] : []), ...nodes, problem, pay);
        }

        _state() {
            return {empty: this._parts?.every((part) => part._state().empty) ?? true, complete: this._parts?.every((part) => part._type === 'expressCheckout' || part._state().complete) ?? false};
        }

        _validate() {
            return this._parts.map((part) => part._validate()).find(Boolean) ?? null;
        }

        async getValue() {
            await this._built;

            return {...this._state()};
        }

        async setView() {}

        destroy() {
            this._parts?.forEach((part) => part.destroy());

            return super.destroy();
        }
    }

    /** The wallets, and what the options call them. */
    const WALLETS = {apple_pay: 'applePay', google_pay: 'googlePay'};
    /** What stripe.createPaymentMethod() makes from a window. The customer has approved the payment there. */
    const dataOf = ({type, card, billing}) => (card ? {type: 'card', card, wallet: type, billing_details: billing} : {type, [type]: {}, approved: true, billing_details: billing});

    /** Buttons that pay at once, for the wallets of this browser and for the types of the payment that have one. */
    class ExpressCheckoutElement extends Element {
        _title() {
            return 'Secure express checkout frame';
        }

        async _build() {
            this._types = [];
            const about = await this._group._open();
            if (about.error) {
                this._isFailed = true;
                this._emit('loaderror', {error: about.error});
                console.error(`stripe-fake: the Express Checkout Element could not load. ${about.error.message}`);

                return;
            }
            this._about = about;
            this._arrange();
        }

        _arrange() {
            const {ways} = this._about;
            const rules = {...this._options.wallets, ...this._options.paymentMethods};
            const order = (this._options.paymentMethodOrder ?? []).map((name) => name.replace(/[A-Z]/g, (letter) => `_${letter.toLowerCase()}`));
            const place = (type) => (order.includes(type) ? order.indexOf(type) : order.length);
            this._types = Object.keys(EXPRESS).filter((type) => rules[EXPRESS[type]] !== 'never' && (WALLETS[type] ? ways.includes('card') && hasWallet(type) : ways.includes(type))).sort((one, other) => place(one) - place(other));
            const isWhite = (type) => String(this._options.buttonTheme?.[EXPRESS[type]] ?? '').startsWith('white');
            this._root.replaceChildren(h('div', {class: 'express'}, this._types.map((type) => h('button', {type: 'button', class: isWhite(type) ? 'white' : null, 'data-testid': type, onclick: () => this._press(type)}, NAMES[type]))));
        }

        _state() {
            return {empty: true, complete: false};
        }

        _aboutReady() {
            return {availablePaymentMethods: this._types.length === 0 ? undefined : Object.fromEntries(Object.entries(EXPRESS).map(([type, name]) => [name, this._types.includes(type)]))};
        }

        _changed() {}

        /** What a handler answers with resolve() or reject(). Without a handler, the customer goes on. */
        _asks(name, detail) {
            return new Promise((resolve) => {
                if (!this._handlers.some((one) => one.name === name)) {
                    resolve({});
                }
                this._emit(name, {...detail, resolve: (answer = {}) => resolve(answer), reject: () => resolve(null)});
            });
        }

        async _press(type) {
            const answer = await this._asks('click', {expressPaymentType: type});
            if (answer === null) {
                return;
            }
            const wanted = {...this._options, ...answer};
            if (wanted.shippingAddressRequired && !this._group._checkout && !(wanted.shippingRates?.length > 0)) {
                refuse('When `shippingAddressRequired` is true, you must specify `shippingRates`.');
            }
            const {amount, currency} = this._group._price();
            const ask = async (name, detail) => {
                const changed = await this._asks(name, detail);

                return changed === null ? {problem: 'This address or way to send it cannot be used.'} : {rates: changed.shippingRates, lines: changed.lineItems, amount: this._group._price().amount};
            };
            const result = await openWallet({
                type, amount, currency, rates: wanted.shippingRates, lines: wanted.lineItems,
                wants: {email: wanted.emailRequired || Boolean(this._group._checkout), phone: wanted.phoneNumberRequired, name: wanted.billingAddressRequired, shipping: wanted.shippingAddressRequired, countries: wanted.allowedShippingCountries},
                on: {address: (about) => ask('shippingaddresschange', about), rate: (shippingRate) => ask('shippingratechange', {shippingRate})},
            });
            if (result === null) {
                this._emit('cancel');

                return;
            }
            this._group._express = result;
            this._emit('confirm', {
                expressPaymentType: type, billingDetails: result.billing, ...(result.shipping ? {shippingAddress: result.shipping} : {}), ...(result.rate ? {shippingRate: result.rate} : {}),
                paymentFailed: () => {
                    this._group._express = null;
                },
            });
        }

        _applied() {
            if (this._about) {
                this._arrange();
            }
        }
    }

    const EXPRESS = {...WALLETS, link: 'link', paypal: 'paypal', amazon_pay: 'amazonPay', klarna: 'klarna'};

    /** The older button, for a payment request that stripe.paymentRequest() made. */
    class PaymentRequestButtonElement extends Element {
        constructor(...given) {
            super(...given);
            if (!(this._options.paymentRequest instanceof PaymentRequest)) {
                refuse('elements.create("paymentRequestButton") needs a paymentRequest from stripe.paymentRequest().');
            }
        }

        _title() {
            return 'Secure payment button frame';
        }

        _build() {
            const [type] = this._options.paymentRequest._wallets();
            if (type) {
                this._root.append(h('div', {class: 'express'}, h('button', {type: 'button', onclick: () => {
                    let isStopped = false;
                    this._emit('click', {preventDefault: () => {
                        isStopped = true;
                    }});
                    if (!isStopped) {
                        this._options.paymentRequest.show();
                    }
                }}, NAMES[type])));
            }
        }

        _state() {
            return {empty: true, complete: false};
        }

        _changed() {}
    }

    /** What an application asks of the wallet of the browser. @see https://docs.stripe.com/js/payment_request */
    class PaymentRequest {
        constructor(stripe, options) {
            if (typeof options.country !== 'string' || typeof options.currency !== 'string' || !Number.isInteger(options.total?.amount)) {
                refuse('stripe.paymentRequest() needs a country, a currency and a total with an amount.');
            }
            this._stripe = stripe;
            this._options = {...options};
            this._handlers = [];
            this._isShown = false;
        }

        _wallets() {
            const {wallets, disableWallets = []} = this._options;

            return Object.keys(WALLETS).filter((type) => hasWallet(type) && !disableWallets.includes(WALLETS[type]) && (!wallets || wallets.includes(WALLETS[type])));
        }

        async canMakePayment() {
            const found = this._wallets();

            return found.length === 0 ? null : {applePay: found.includes('apple_pay'), googlePay: found.includes('google_pay'), link: false};
        }

        isShowing() {
            return this._isShown;
        }

        on(name, handler) {
            if (name === 'source') {
                refuse('stripe-fake has no sources, which Stripe has replaced. Use the paymentmethod event.');
            }
            this._handlers.push({name, handler});

            return this;
        }

        once(name, handler) {
            const once = (event) => {
                this.off(name, once);
                handler(event);
            };

            return this.on(name, once);
        }

        off(name, handler) {
            this._handlers = this._handlers.filter((one) => one.name !== name || (handler && one.handler !== handler));

            return this;
        }

        update(options) {
            if (this._isShown) {
                refuse('You cannot update Payment Request options while the payment sheet is showing.');
            }
            Object.assign(this._options, options);
        }

        abort() {
            this._isShown = false;
        }

        _tell(name, event) {
            const handlers = this._handlers.filter((one) => one.name === name);
            handlers.forEach(({handler}) => handler(event));

            return handlers.length > 0;
        }

        show() {
            const [type] = this._wallets();
            if (!type) {
                refuse('show() can only be called when canMakePayment() finds a wallet.');
            }
            const options = this._options;
            const rates = options.shippingOptions ?? [];
            const ask = (name, detail) => new Promise((resolve) => {
                const isHeard = this._tell(name, {...detail, updateWith: ({status = 'success', shippingOptions, total, displayItems}) => resolve({
                    problem: status === 'success' ? undefined : 'This address or way to send it cannot be used.', rates: shippingOptions, lines: displayItems, amount: total?.amount,
                })});
                if (!isHeard) {
                    resolve({});
                }
            });
            const older = ({name, address}) => ({country: address.country, addressLine: [address.line1].filter(Boolean), region: address.state ?? '', city: address.city ?? '', postalCode: address.postal_code ?? '', recipient: name, phone: '', sortingCode: '', dependentLocality: ''});
            this._isShown = true;
            openWallet({
                type, amount: options.total.amount, currency: options.currency, rates, lines: options.displayItems,
                wants: {email: options.requestPayerEmail, phone: options.requestPayerPhone, name: options.requestPayerName, shipping: options.requestShipping},
                on: {
                    address: (about) => ask('shippingaddresschange', {shippingAddress: older(about)}),
                    rate: (shippingOption) => ask('shippingoptionchange', {shippingOption}),
                    pay: async (result) => {
                        const wantsToken = this._handlers.some((one) => one.name === 'token');
                        const answer = await this._stripe._ask(wantsToken ? {do: 'token', card: result.card} : {do: 'payment_method', data: dataOf(result)});
                        if (answer.error) {
                            return answer.error.message;
                        }

                        return new Promise((resolve) => this._tell(wantsToken ? 'token' : 'paymentmethod', {
                            ...answer, walletName: WALLETS[type], methodName: type === 'apple_pay' ? 'https://apple.com/apple-pay' : 'https://google.com/pay', payerName: result.billing?.name, payerEmail: result.billing?.email, payerPhone: result.billing?.phone,
                            shippingAddress: result.shipping ? older(result.shipping) : undefined, shippingOption: result.rate ?? undefined, complete: (status) => resolve(status === 'success' ? null : 'The payment did not go through.'),
                        }));
                    },
                },
            }).then((result) => {
                this._isShown = false;
                if (result === null) {
                    this._tell('cancel');
                }
            });
        }
    }

    /** A bank account in Australia. */
    class AuBankAccountElement extends BareElement {
        _title() {
            return 'Secure BECS Debit account input frame';
        }

        _build() {
            const field = (name, placeholder, spoken, length, most) => this._add(new Field({name, placeholder, spoken, isBare: true, inputmode: 'numeric', check: accountCheck(length, spoken), disabled: Boolean(this._options.disabled), format: (text) => digits(text).slice(0, most)}));
            this._bsb = field('auBsb', '000-000', 'BSB', 6, 6);
            this._account = field('auBankAccountNumber', '000123456', 'bank account number', 5, 9);
            this._root.append(h('div', {class: 'line'}, this._bsb.node, this._account.node));
        }

        _state() {
            const {empty, complete, error} = super._state();

            return {...(error ? {error} : {}), empty, complete, ...(this._bsb.problem === null ? {bankName: 'STRIPE TEST BANK'} : {})};
        }
    }

    /** One of the older lists of banks, which newer releases of Stripe's script no longer have. */
    class BankElement extends BareElement {
        _title() {
            return 'Secure bank select input frame';
        }

        _build() {
            const field = this._add(new Field({name: 'bank', spoken: 'Bank', isBare: true, options: banksOf(this._bankType()), check: chosenBank, disabled: Boolean(this._options.disabled), value: this._options.value ?? ''}));
            this._root.append(field.node);
        }

        _bankType() {
            return this._type.replace('Bank', '');
        }

        _state() {
            const {empty, complete, error} = super._state();

            return {...(error ? {error} : {}), empty, complete, value: this._fields[0].value};
        }
    }

    /** What an issued card has printed on it, for its owner. @see https://docs.stripe.com/issuing/elements */
    class IssuedCardElement extends BareElement {
        _title() {
            return 'Secure issued card frame';
        }

        async _build() {
            const {issuingCard, ephemeralKeySecret, nonce} = this._options;
            if (!issuingCard || !ephemeralKeySecret || !nonce) {
                refuse(`The ${this._type} Element needs issuingCard, ephemeralKeySecret and nonce.`);
            }
            const {issuedCard, error} = await this._group._stripe._ask({do: 'issued_card', secret: ephemeralKeySecret, card: issuingCard, nonce});
            if (error) {
                this._isFailed = true;
                this._emit('loaderror', {error});
                console.error(`stripe-fake: the ${this._type} Element could not load. ${error.message}`);

                return;
            }
            const {number, cvc, exp_month: month, exp_year: year} = issuedCard;
            this._shown = {number: spaced(number), cvc, expiry: `${String(month).padStart(2, '0')}/${String(year).slice(-2)}`}[this._what()];
            const text = h('span', {}, this._shown);
            Object.assign(text.style, Object.fromEntries(CARD_STYLES.map((name) => [name, this._options.style?.base?.[name]]).filter(([, value]) => typeof value === 'string')));
            this._root.append(text);
        }

        _what() {
            return {issuingCardNumberDisplay: 'number', issuingCardCvcDisplay: 'cvc', issuingCardExpiryDisplay: 'expiry'}[this._type];
        }

        _state() {
            return {empty: false, complete: true};
        }
    }

    class IssuedCardCopyElement extends BareElement {
        _title() {
            return 'Secure copy button frame';
        }

        _build() {
            this._root.append(h('button', {type: 'button', 'aria-label': `Copy ${this._options.toCopy}`, onclick: async () => {
                const source = this._group._all.find((element) => element instanceof IssuedCardElement && element._what() === this._options.toCopy);
                await navigator.clipboard?.writeText(source?._shown?.replaceAll(' ', '') ?? '').catch(() => {});
                this._emit('click');
            }}, 'Copy'));
        }

        _state() {
            return {empty: false, complete: true};
        }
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
        address: AddressElement, card: CardElement, cardCvc: CardPart, cardExpiry: CardPart, cardNumber: CardPart, contactDetails: ContactDetailsElement, expressCheckout: ExpressCheckoutElement, iban: IbanElement, linkAuthentication: LinkAuthenticationElement,
        payment: PaymentElement, paymentMethodMessaging: MessagingElement, paymentRequestButton: PaymentRequestButtonElement, auBankAccount: AuBankAccountElement, epsBank: BankElement, fpxBank: BankElement, idealBank: BankElement, p24Bank: BankElement,
        issuingCardCopyButton: IssuedCardCopyElement, issuingCardCvcDisplay: IssuedCardElement, issuingCardExpiryDisplay: IssuedCardElement, issuingCardNumberDisplay: IssuedCardElement,
        shippingAddress: AddressElement, taxId: TaxIdElement, currencySelector: CurrencySelectorElement, terms: TermsElement, linkSignup: LinkSignupElement, checkoutForm: CheckoutFormElement,
    };
    /** Those that Stripe has and this script has not. */
    const MISSING = {
        issuingAddToWalletButton: 'because no wallet of a real phone is here', issuingCardPinDisplay: 'because your application sends the PIN encrypted for Stripe, and nobody else can read it',
    };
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
            if (['payment', 'subscription'].includes(options.mode)) {
                if (options.amount === undefined || options.currency === undefined) {
                    refuse(options.amount === undefined ? 'Missing value for options: amount should be a number.' : 'Missing value for options: currency should be a string.');
                }
            }
            this._checkSum(options);
            this._checkTypes(options);
        }

        /** Compared with Stripe.js on 2026-12-31. */
        _checkSum(options) {
            const {clientSecret, mode, amount, currency} = options;
            if (clientSecret !== undefined) {
                return;
            }
            if (amount !== undefined && mode === undefined) {
                refuse('Invalid value for elements(): `amount` is only applicable when a `mode` is set.');
            }
            if (amount !== undefined && (!Number.isInteger(amount) || amount < 0)) {
                refuse(`Invalid value for elements(): amount should be a positive amount in the currency's subunit. You specified: ${amount}.`);
            }
            if (amount === 0 && mode === 'payment') {
                refuse('Invalid value for elements(): `amount` must be greater than 0');
            }
            if (currency !== undefined && !CURRENCIES.includes(currency)) {
                refuse(`Invalid value for elements(): currency should be one of the following strings: ${CURRENCIES.join(', ')}. You specified: ${currency}.`);
            }
        }

        /** What a payment or setup has to agree with, when the page made its elements without a client secret. */
        _expected() {
            const {clientSecret, mode, currency, captureMethod, setupFutureUsage, allowedPaymentMethodTypes: allowed, paymentMethodTypes: types} = this._options;

            return clientSecret || this._checkout ? undefined : {mode, currency, captureMethod, usage: setupFutureUsage ?? (mode === 'subscription' ? 'off_session' : undefined), named: allowed ? 'allowed_payment_method_types' : types ? 'payment_method_types' : undefined, types: allowed ?? types};
        }

        /** What names the ways to pay has another name since endive. */
        _checkTypes(options) {
            if (RELEASE === 'endive' && options.paymentMethodTypes !== undefined) {
                refuse('Invalid value for elements(): `paymentMethodTypes` is no longer supported in this version of Stripe.js. Use `allowedPaymentMethodTypes` or Dynamic Payment Methods instead.');
            }
        }

        _open() {
            const {clientSecret, mode, amount, currency, captureMethod = 'automatic', setupFutureUsage, customerSessionClientSecret} = this._options;

            return this._stripe._ask({
                do: 'open', release: RELEASE, ...(clientSecret ? {secret: clientSecret} : {mode, amount, currency, captureMethod, setupFutureUsage}),
                types: this._options.allowedPaymentMethodTypes ?? this._options.paymentMethodTypes, excluded: this._options.excludedPaymentMethodTypes, customerSession: customerSessionClientSecret,
            });
        }

        /** What the customer pays now. */
        _price() {
            const about = this._find('payment')?._about ?? this._find('expressCheckout')?._about ?? {};

            return this._options.clientSecret || this._checkout ? this._checkout?._price() ?? {amount: about.amount, currency: about.currency} : {amount: this._options.mode === 'setup' ? undefined : this._options.amount, currency: this._options.currency ?? 'usd'};
        }

        _find(type) {
            return this._all.find((element) => element._type === type) ?? null;
        }

        _address(mode) {
            return this._all.find((element) => element instanceof AddressElement && element._options.mode === mode) ?? null;
        }

        _billingAddress() {
            return this._address('billing');
        }

        _forget(element) {
            this._all = this._all.filter((one) => one !== element);
        }

        create(type, options = {}) {
            if (MISSING[type]) {
                refuse(`stripe-fake has no ${type} Element, ${MISSING[type]}. It has: ${Object.keys(ELEMENTS).join(', ')}.`);
            }
            if (!ELEMENTS[type]) {
                refuse(`A valid Element name must be provided. Valid Elements are: ${Object.keys(ELEMENTS).join(', ')}; you passed: ${type}.`);
            }
            if (this._all.some((element) => element._type === type && (type !== 'address' || element._options.mode === options?.mode))) {
                refuse(`Can only create one Element of type ${type}.`);
            }
            if (['payment', 'expressCheckout'].includes(type) && !this._options.clientSecret && !this._options.mode && !this._checkout) {
                refuse(`In order to create ${type === 'payment' ? 'a payment' : 'an expressCheckout'} element, you must pass a clientSecret or mode when creating the Elements group.\n\n  e.g. stripe.elements({clientSecret: "{{CLIENT_SECRET}}"})`);
            }
            const element = new ELEMENTS[type](this, type, {...options});
            this._all.push(element);

            return element;
        }

        getElement(type) {
            return type === 'address' ? this._find(type) : this._find(typeof type === 'string' ? type : type?.__elementType);
        }

        update(options = {}) {
            this._checkTypes(options);
            this._checkSum({...this._options, ...options});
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
            if (this._express) {
                this._isSubmitted = true;

                return {selectedPaymentMethod: this._express.type};
            }
            const problem = this._validate() ?? await payment?._prepare();
            if (problem) {
                return {error: problem};
            }
            this._isSubmitted = true;

            return payment ? {selectedPaymentMethod: payment._chosen ? 'card' : payment._active} : {};
        }

        /** What is wrong, once the customer has been to the window of a wallet too. */
        async _ready() {
            return this._validate() ?? (this._express ? null : await this._find('payment')?._prepare()) ?? null;
        }

        /** The first thing that is wrong. Every element shows its own. */
        _validate() {
            if (this._express) {
                return null; // The customer gave everything in the window.
            }

            return this._all.filter((element) => ['payment', 'address', 'shippingAddress', 'contactDetails', 'linkAuthentication', 'taxId', 'terms'].includes(element._type) && element._built).map((element) => element._validate()).find(Boolean) ?? null;
        }

        on() {
            return this;
        }

        addEventListener() {
            return this;
        }

        addListener() {
            return this;
        }

        removeEventListener() {
            return this;
        }

        removeListener() {
            return this;
        }

        removeAllListeners() {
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
            const about = {...(given.return_url ? {return_url: given.return_url} : {}), ...(given.receipt_email ? {receipt_email: given.receipt_email} : {})};
            if (this._express) {
                const express = this._express;
                this._express = null;
                const shipping = given.shipping ?? express.shipping;

                return {data: merged(dataOf(express), {billing_details: given.payment_method_data?.billing_details ?? {}}), ...(shipping ? {shipping} : {}), ...about};
            }
            const payment = this._find('payment') ?? refuse(`Invalid value for ${method}: elements should have a mounted Payment Element or Express Checkout Element.`);
            payment._missing(given.payment_method_data?.billing_details ?? {}, method);
            const collected = payment._data();
            if (collected.data) {
                const email = this._find('linkAuthentication')?._fields[0]?.value;
                collected.data.billing_details = filled(merged(collected.data.billing_details, email ? {email} : {}, this._billingAddress()?._details() ?? {}, given.payment_method_data?.billing_details ?? {})) ?? {};
                collected.data.allow_redisplay ??= given.payment_method_data?.allow_redisplay;
            }
            const shipping = given.shipping ?? this._address('shipping')?._details();

            return {...collected, ...(given.payment_method_options ? {options: merged(collected.options, given.payment_method_options)} : {}), ...(shipping ? {shipping} : {}), ...about};
        }
    }

    /* ---------------------------------------------------------------- stripe */

    /** A window over the page. Its frames have the names of those that Stripe shows when a bank asks about a test card. */
    const openWindow = (title, ...content) => {
        const question = h('div', {class: 'question'}, h('h1', {}, title), content.flat(2));
        const inner = new Frame('Authentication by the bank', question);
        inner.node.id = 'challengeFrame';
        inner.node.name = 'stripe-challenge-frame';
        inner.node.removeAttribute('style');
        const outer = new Frame('Authentication', h('div', {class: 'dialog', role: 'dialog', 'aria-modal': 'true', 'aria-label': title}, inner.node));
        outer.node.removeAttribute('role');
        Object.assign(outer.node.style, {position: 'fixed', inset: '0', width: '100%', height: '100%', zIndex: '2147483647'});
        const holder = h('div', {}, outer.node);
        document.body.append(holder);
        inner.loaded.then(() => {
            const fit = () => {
                inner.node.style.height = `${Math.max(192, question.scrollHeight)}px`;
            };
            new inner.node.contentWindow.ResizeObserver(fit).observe(question);
            fit();
            question.querySelector('button, input')?.focus();
        });

        return {close: () => holder.remove()};
    };

    /** A window in which the customer makes a choice: a text for each answer. */
    const askInWindow = (title, texts, answers) => new Promise((resolve) => {
        const opened = openWindow(title, texts.map((text, place) => h('p', {class: place === 0 ? null : 'soft'}, text)), h('div', {class: 'actions'}, answers.map(([how, text, id], place) => h('button', {type: 'button', class: place === 0 ? 'main' : null, id, onclick: () => {
            opened.close();
            resolve(how);
        }}, text))));
    });

    /** The question that a bank asks on the page. */
    const askBank = (what, by = 'card') => askInWindow(
        by === 'card' ? t('Authenticate your card') : t('Pay with {name}', {name: by}),
        [what, `stripe-fake: here the page of ${by === 'card' ? 'the bank' : by} would open. Choose what the customer does there.`],
        [['approve', 'Complete', 'test-source-authorize-3ds'], ['refuse', 'Fail', 'test-source-fail-3ds']],
    );

    /** What the customer takes along to pay with later: the number is in one of these. */
    const VOUCHERS = {boleto_display_details: 'number', konbini_display_details: null, multibanco_display_details: 'reference', oxxo_display_details: 'number'};
    const askVoucher = (action, what, by) => {
        const number = action[action.type]?.[VOUCHERS[action.type]];

        return askInWindow(t('Pay with {name}', {name: by}), [what, ...(number ? [`Number: ${number}`] : []), 'stripe-fake: the customer takes this voucher along and pays later, or never.'], [['later', 'Close'], ['approve', 'Pay the voucher now']]);
    };

    /* ---------------------------------------------------------------- Wallets */

    /** What a test says that this browser has: window.stripeFake = {wallets: ['applePay']}, or ?wallets=apple_pay in the address of the script. */
    const hasWallet = (type) => (window.stripeFake?.wallets ?? loadedFrom?.searchParams.get('wallets')?.split(',') ?? []).some((name) => name.replace(/[A-Z]/g, (letter) => `_${letter.toLowerCase()}`).trim() === type);
    const PERSON = {name: 'Jenny Rosen', email: 'jenny.rosen@example.com', phone: '+16505550123', address: {line1: '510 Townsend St', line2: null, city: 'San Francisco', state: 'CA', postal_code: '94103', country: 'US'}};
    const PARTIAL = ['city', 'state', 'postal_code', 'country'];
    const partOf = (address) => Object.fromEntries(PARTIAL.map((name) => [name, address[name] ?? '']));

    /**
     * The window of a wallet, or of another way to pay with one button. The customer has an address and a card there already.
     *
     * @param {object} given type; what it costs; "wants" says which details; "rates" are the ways to send it; "on" holds what the application answers to.
     * @returns {Promise<object|null>} What the customer chose, or null when they closed it.
     */
    const openWallet = ({type, amount, currency, wants = {}, rates = [], lines = [], on = {}}) => new Promise((resolve) => {
        const by = NAMES[type];
        const isCard = type === 'apple_pay' || type === 'google_pay';
        const fields = {};
        const add = (name, label, value, settings = {}) => (fields[name] = new Field({name, id: `wallet-${name}`, label, value: value ?? '', ...settings})).node;
        const shown = {rates, chosen: rates[0]?.id ?? null, lines, amount};
        const total = h('p', {});
        const list = h('div', {});
        const problem = h('p', {class: 'Error', role: 'alert'});
        const pay = h('button', {type: 'button', class: 'main'}, isCard || amount !== undefined ? t('Pay {amount}', {amount: ''}).trim() : t('Continue'));
        const rateOf = () => shown.rates.find((rate) => rate.id === shown.chosen);
        const draw = () => {
            total.textContent = shown.amount === undefined || shown.amount === null ? t('To save it for later payments.') : t('To pay: {amount}', {amount: money(shown.amount, currency)});
            list.replaceChildren(
                ...shown.lines.map((line) => h('p', {class: 'soft'}, `${line.name ?? line.label}: ${money(line.amount, currency)}`)),
                ...(shown.rates.length === 0 ? [] : [h('div', {role: 'radiogroup', 'aria-label': 'Shipping'}, shown.rates.map((rate) => h('label', {class: 'choice'}, h('input', {type: 'radio', name: 'rate', value: rate.id, checked: rate.id === shown.chosen, onchange: () => {
                    shown.chosen = rate.id;
                    tell('rate', rate);
                }}), h('span', {}, `${rate.displayName ?? rate.label}, ${money(rate.amount, currency)}`))))]),
            );
        };
        /** Asks the application, which can answer with other ways to send it or another price. */
        const tell = async (what, about) => {
            if (on[what]) {
                pay.disabled = true;
                const answer = await on[what](about);
                problem.textContent = answer?.problem ?? '';
                shown.rates = answer?.rates ?? shown.rates;
                shown.lines = answer?.lines ?? shown.lines;
                shown.amount = answer?.amount ?? shown.amount;
                shown.chosen = rateOf()?.id ?? shown.rates[0]?.id ?? null;
                pay.disabled = Boolean(answer?.problem);
            }
            draw();
        };
        const address = () => ({line1: fields.line1.value, line2: null, city: fields.city.value, state: fields.state.value, postal_code: fields.postal_code.value, country: fields.country.value});
        const finish = async () => {
            const wrong = Object.values(fields).map((field) => {
                field.isLeft = true;
                field.draw();

                return field.problem;
            }).find(Boolean);
            if (wrong) {
                return;
            }
            const full = PERSON.address;
            const result = {
                type, rate: rateOf() ?? null,
                billing: filled({name: fields.name?.value ?? PERSON.name, email: fields.email?.value, phone: fields.phone?.value, address: wants.shipping ? address() : full}),
                shipping: wants.shipping ? {name: fields.name.value, address: address()} : null,
                card: isCard ? {number: digits(fields.card.value), exp_month: 12, exp_year: new Date().getFullYear() + 3, cvc: '123'} : null,
            };
            pay.disabled = true;
            const refused = await on.pay?.(result);
            if (refused) {
                problem.textContent = refused;
                pay.disabled = false;

                return;
            }
            opened.close();
            resolve(result);
        };
        const changed = () => tell('address', {name: fields.name.value, address: partOf(address())});
        const need = (text) => (text.trim() === '' ? validation('incomplete', 'This field is incomplete.') : null);
        const nodes = [
            isCard ? add('card', 'Card', '4242 4242 4242 4242', {options: TEST_CARDS.map(([number, what]) => [number, `${number}: ${what.toLowerCase()}`])}) : null,
            wants.name || wants.shipping ? add('name', 'Full name', PERSON.name, {check: need}) : null,
            wants.email || type === 'link' ? add('email', 'Email', wants.defaultEmail || PERSON.email, {check: checks.email}) : null,
            wants.phone ? add('phone', 'Phone number', PERSON.phone, {check: need}) : null,
            ...(wants.shipping ? [
                add('line1', 'Address', PERSON.address.line1, {check: need}),
                h('div', {class: 'pair'}, add('city', 'City', PERSON.address.city), add('state', 'State', PERSON.address.state), add('postal_code', 'Postal code', PERSON.address.postal_code)),
                add('country', 'Country', wants.countries && !wants.countries.includes('US') ? wants.countries[0] : 'US', {options: countries(wants.countries ?? COUNTRIES)}),
            ] : []),
        ];
        ['city', 'state', 'postal_code', 'country'].forEach((name) => fields[name]?.input.addEventListener('change', changed));
        pay.addEventListener('click', finish);
        const opened = openWindow(by, total, nodes, list, problem, h('p', {class: 'soft'}, `stripe-fake: here the window of ${by} would open.`), h('div', {class: 'actions'}, pay, h('button', {type: 'button', onclick: () => {
            opened.close();
            resolve(null);
        }}, 'Cancel')));
        draw();
        if (wants.shipping) {
            changed();
        }
    });

    const money = (amount, currency) => {
        try {
            const format = new Intl.NumberFormat(language, {style: 'currency', currency});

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
            this._frame = h('iframe', {name: 'embedded-checkout', title: 'Embedded checkout', src: `${SERVER}/c/pay/${session.id}`, allow: 'payment *', scrolling: 'no'});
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
            this._watchers = [];
            const defaults = options.defaultValues ?? {};
            Object.assign(this._typed, filled({email: defaults.email, phone: defaults.phoneNumber, billing: defaults.billingAddress, shipping: defaults.shippingAddress}) ?? {});
            this._group = new Elements(stripe, options.elementsOptions ?? {appearance: options.appearance});
            this._group._checkout = this;
            this._group._open = async () => {
                const known = await this._load();

                return known.error ? known : {ways: this._known._ways, mode: this._known._mode, amount: this._known.total.total.minorUnitsAmount, currency: this._known.currency};
            };
            const saving = options.elementsOptions?.savedPaymentMethod ?? options.savedPaymentMethod ?? {};
            this._hidesSaved = saving.enableRedisplay === 'never';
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

        /** For the elements that show a part of the session. */
        _watch(draw) {
            this._watchers.push(draw);
        }

        _price() {
            return this._known?._mode === 'setup' ? {currency: this._known.currency} : {amount: this._known?.total.total.minorUnitsAmount, currency: this._known?.currency};
        }

        _countries(mode) {
            return mode === 'shipping' && this._known?._countries.length > 0 ? this._known._countries : null;
        }

        /** The tax and the ways to send it can depend on where the customer is. */
        async _moved(element) {
            this._tell();
            if (element instanceof AddressElement && this._known && (this._known.tax.status !== 'ready' || this._hasMoved) && element._state().complete) {
                this._hasMoved = true;
                await this._place();
            }
        }

        _place() {
            return this._ask({do: 'session_place', details: {address: this._address('billing')?.address, shipping: this._address('shipping')}});
        }

        _taxIdInfo() {
            return this._group._find('taxId')?._info() ?? this._typed.taxIdInfo ?? null;
        }

        _tell() {
            if (!this._known) {
                return;
            }
            const session = JSON.stringify(this._session());
            if (session !== this._last) {
                this._last = session;
                this._watchers.forEach((draw) => draw());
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
            const {_asksForCard} = this._known;
            const session = Object.fromEntries(Object.entries(this._known).filter(([name]) => !name.startsWith('_')));
            const names = {individualName: this._typed.individualName ?? null, businessName: this._typed.businessName ?? null};
            const payment = this._group._find('payment');
            const isPaid = !_asksForCard || Boolean(payment?._isReady && payment._state().complete);
            const shipping = this._address('shipping');

            return {
                _sdkVersion: `${RELEASE}_checkout_elements`, ...session, nameCollection: session.nameCollection && names, taxIdInfo: this._taxIdInfo(), savedPaymentMethods: this._hidesSaved ? null : session.savedPaymentMethods, email: this._email() || null, phoneNumber: this._typed.phone ?? null, billingAddress: this._address('billing'), shippingAddress: shipping,
                canConfirm: session.status.type === 'open' && isPaid && Boolean(this._email()),
            };
        }

        /** What a page gets from an action: the session as it is then, or what went wrong. */
        async _did(what, code = null) {
            const answer = await this._ask(what);

            return answer.error ? {type: 'error', error: {message: code === 'invalidCode' ? 'This promotion code is invalid.' : answer.error.message, code}} : {type: 'success', session: this._session()};
        }

        async _type(name, value) {
            this._typed[name] = value ?? undefined;
            this._tell();

            return {type: 'success', session: this._session()};
        }

        _actions() {
            return {
                getSession: () => this._session(),
                applyPromotionCode: (code) => this._did({do: 'session_code', code}, 'invalidCode'),
                removePromotionCode: () => this._did({do: 'session_no_code'}),
                updateShippingOption: (rate) => this._did({do: 'session_shipping', rate}),
                updateEmail: async (email) => (email !== null && !EMAIL.test(email)
                    ? {type: 'error', error: {message: 'Your email address is incomplete.', code: 'incompleteEmail'}}
                    : this._type('email', email)),
                updatePhoneNumber: (phone) => this._type('phone', phone),
                updateBillingAddress: (address) => this._movedTo('billing', address),
                updateShippingAddress: (address) => this._movedTo('shipping', address),
                updateIndividualName: (name) => this._type('individualName', name),
                updateBusinessName: (name) => this._type('businessName', name),
                updateLineItemQuantity: ({lineItem, quantity}) => this._did({do: 'session_quantity', line: lineItem, quantity}),
                addOptionalLineItem: (price) => this._did({do: 'session_optional', price, isAdded: true}),
                removeOptionalLineItem: (price) => this._did({do: 'session_optional', price, isAdded: false}),
                updateTaxIdInfo: async (info) => {
                    const answer = info === null ? {} : await this._ask({do: 'session_tax_id', ...info.taxId});

                    return answer.error ? {type: 'error', error: {message: answer.error.message, code: 'invalidTaxId'}} : this._type('taxIdInfo', info);
                },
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
            };
        }

        async _movedTo(mode, address) {
            this._typed[mode] = address ?? undefined;
            const {error} = this._known.tax.status !== 'ready' || this._hasMoved ? await this._place() : {};
            this._hasMoved ||= this._known.tax.status === 'ready';
            this._tell();

            return error ? {type: 'error', error: {message: error.message, code: null}} : {type: 'success', session: this._session()};
        }

        async _confirm({returnUrl, redirect = 'always', paymentMethod, savePaymentMethod, email, phoneNumber, billingAddress, shippingAddress, expressCheckoutConfirmEvent, onRequiresApproval} = {}) {
            const failed = (error) => ({type: 'error', error: {code: error.decline_code ? 'paymentFailed' : error.code ?? null, message: error.message, ...(error.decline_code ? {paymentFailed: {declineCode: error.decline_code}} : {})}});
            const payment = this._group._find('payment');
            if (expressCheckoutConfirmEvent && !this._group._express) {
                refuse('confirm() got an expressCheckoutConfirmEvent, but the customer pressed no button of the Express Checkout Element.');
            }
            if (this._known._asksForCard && !payment?._isReady && !paymentMethod && !this._group._express) {
                refuse('Please ensure that the Payment Element is mounted and the ready event has been emitted before calling confirm().');
            }
            const isPicked = Boolean(paymentMethod || this._group._express);
            const problem = isPicked ? this._group._find('terms')?._validate() : await this._group._ready();
            if (problem) {
                return failed(problem);
            }
            const express = this._group._express;
            this._group._express = null;
            const paying = !this._known._asksForCard || paymentMethod ? null : express ? dataOf(express) : payment._data().data;
            const taxIdInfo = this._taxIdInfo();
            const billing = merged(paying?.billing_details, filled(this._address('billing') ?? {}), filled(billingAddress ?? {}));
            const shipping = filled(shippingAddress ?? this._address('shipping') ?? express?.shipping ?? {});
            const details = filled({
                email: email ?? (express?.billing?.email || this._email() || billing.email), phone: phoneNumber ?? this._typed.phone ?? express?.billing?.phone ?? this._group._address('billing')?._map?.phone?.value ?? this._group._address('shipping')?._map?.phone?.value,
                name: billing.name, address: billing.address, shipping, tax_id: taxIdInfo?.taxId, business_name: this._typed.businessName ?? taxIdInfo?.businessName, individual_name: this._typed.individualName,
                terms: this._group._find('terms')?._isAgreed ? 'yes' : undefined, wallet: paying?.wallet,
            });
            if (savePaymentMethod === true) {
                details.save = true;
            }
            const send = (answer) => this._ask({do: 'session_confirm', details, saved: paymentMethod, ...(paying ? {data: paying, approved: paying.approved} : {}), answer});
            let result = await send();
            const isElsewhere = result.approve && result.approve !== 'card';
            if (result.approve) {
                await onRequiresApproval?.();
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

        createForm(options = {}) {
            return this._group.create('checkoutForm', options);
        }

        getForm() {
            return this._group._find('checkoutForm');
        }
    }

    for (const [name, title] of Object.entries(NEEDS)) {
        const mode = {billingAddress: 'billing', shippingAddress: 'shipping'}[name];
        CheckoutSdk.prototype[`create${title}Element`] = function (options = {}) {
            const element = mode ? this._group.create('address', {...options, mode}) : this._group.create(name, options);

            return element.on('change', () => this._known && this._moved(element));
        };
        CheckoutSdk.prototype[`get${title}Element`] = function () {
            return mode ? this._group._address(mode) : this._group._find(name);
        };
    }

    /** Whose code, voucher or app each next_action is for. */
    const ACTIONS = {
        blik: 'blik', boleto: 'boleto', cashapp: 'cashapp', konbini: 'konbini', mb_way: 'mb_way', multibanco: 'multibanco', oxxo: 'oxxo', paynow: 'paynow', payto: 'payto', pix: 'pix', promptpay: 'promptpay', swish: 'swish', upi: 'upi', wechat_pay: 'wechat_pay',
    };

    /** The functions for one way to pay, such as confirmIdealPayment, and what Stripe calls it. */
    const BY_TYPE = {
        AmazonPay: 'amazon_pay', BacsDebit: 'bacs_debit', Bancontact: 'bancontact', Card: 'card', Eps: 'eps', Ideal: 'ideal', Klarna: 'klarna', P24: 'p24', PayByBank: 'pay_by_bank', PayPal: 'paypal', RevolutPay: 'revolut_pay', SepaDebit: 'sepa_debit',
        Twint: 'twint', UsBankAccount: 'us_bank_account', AcssDebit: 'acss_debit', Affirm: 'affirm', AfterpayClearpay: 'afterpay_clearpay', Alipay: 'alipay', AuBecsDebit: 'au_becs_debit', Billie: 'billie', Blik: 'blik', Boleto: 'boleto', Cashapp: 'cashapp',
        CustomerBalance: 'customer_balance', Fpx: 'fpx', GrabPay: 'grabpay', Konbini: 'konbini', Mobilepay: 'mobilepay', Multibanco: 'multibanco', Oxxo: 'oxxo', PayNow: 'paynow', Pix: 'pix', PromptPay: 'promptpay', WechatPay: 'wechat_pay',
        Bizum: 'bizum', KakaoPay: 'kakao_pay', KrCard: 'kr_card', MbWay: 'mb_way', NaverPay: 'naver_pay', Payco: 'payco', PayTo: 'payto', SamsungPay: 'samsung_pay', Satispay: 'satispay', Swish: 'swish', Upi: 'upi',
    };
    /** What Stripe's script can do and this one cannot. */
    const UNSUPPORTED = {
        'confirmGiropayPayment confirmSofortPayment confirmSofortSetup': 'because Stripe has discontinued that way to pay',
        'createSource retrieveSource': 'because Stripe has replaced sources. Use createPaymentMethod()',
        'processOrder retrieveOrder': 'because Stripe has withdrawn orders',
        'initializePricing': 'because the fake has no pricing policies',
    };

    class StripeFake {
        constructor(key, options = {}) {
            if (typeof key !== 'string' || key === '') {
                refuse('Missing value for Stripe(): apiKey should be a string.');
            }
            if (/^(sk|rk)_/.test(key)) {
                refuse('You should not use your secret key with Stripe.js.\n          Please pass a publishable key instead.');
            }
            if (key.startsWith('pk_live_')) {
                refuse('stripe-fake refuses live keys. Use a test key.');
            }
            speak(options.locale);
            this._key = key;
            this._account = options.stripeAccount;
        }

        async _ask(what) {
            try {
                // Without a type of its own, a browser does not ask the server first.
                const answer = await fetch(`${SERVER}/_fake/elements`, {method: 'POST', body: JSON.stringify({key: this._key, account: this._account, locale: language, ...what})});

                const told = await answer.json();
                if (told.error && LOCAL.includes(told.error.message)) {
                    told.error.message = t(told.error.message);
                }

                return told;
            } catch {
                return {error: {type: 'api_connection_error', message: `There is no answer from stripe-fake at ${SERVER}. Check that it runs, and that the Content-Security-Policy of the page allows it.`}};
            }
        }

        registerAppInfo() {}

        _registerWrapper() {}

        elements(options = {}) {
            if (options.locale !== undefined) {
                speak(options.locale);
            }

            return new Elements(this, {...options});
        }

        /* Payments and setups. */

        _checkSecret(secret, method, kind) {
            if (typeof secret === 'string' && SECRET.test(secret) && !secret.startsWith(kind)) {
                const [wanted, given] = kind === 'pi_' ? ['PaymentIntent', 'SetupIntent'] : ['SetupIntent', 'PaymentIntent'];
                refuse(`Invalid value for ${method} intent secret: value should be a ${wanted} client secret. You specified: a ${given} client secret.`);
            }
            if (typeof secret !== 'string' || !SECRET.test(secret)) {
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
            if (action.type === 'redirect_to_url' || action.type === 'alipay_handle_redirect') {
                return goTo(action[action.type].url);
            }
            if (['verify_with_microdeposits', 'display_bank_transfer_instructions'].includes(action.type)) {
                return result;
            }
            const what = intent.amount === undefined ? t('To save it for later payments.') : t('To pay: {amount}', {amount: money(intent.amount, intent.currency)});
            const by = Object.entries(ACTIONS).find(([start]) => action.type.startsWith(start))?.[1];
            const how = action.type in VOUCHERS ? await askVoucher(action, what, NAMES[by]) : await askBank(what, action.type === 'use_stripe_sdk' ? 'card' : NAMES[by] ?? 'the app');

            return how === 'later' ? result : this._ask({do: how, secret});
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
            if (elements && !elements._find('payment')?._container && !elements._find('expressCheckout')?._container) {
                refuse(`Invalid value for ${method}: elements should have a mounted Payment Element or Express Checkout Element.`);
            }
            if (redirect !== 'if_required' && !confirmParams.return_url) {
                refuse(`${method}: the \`confirmParams.return_url\` argument is required unless passing \`redirect: 'if_required'\``);
            }
            let paying;
            if (elements) {
                if (!elements._options.clientSecret && !elements._isSubmitted) {
                    refuse(`elements.submit() must be called before ${method}. Call elements.submit() as soon as your customer presses pay, prior to any asynchronous work. Integration guide: https://stripe.com/docs/payments/accept-a-payment-deferred`);
                }
                const problem = await elements._ready();
                if (problem) {
                    return {error: problem};
                }
                paying = {...elements._collect(confirmParams, method), elements: elements._expected()};
            } else {
                const {payment_method: named, payment_method_data: data, confirmation_token: token, return_url, shipping, receipt_email, payment_method_options} = confirmParams;
                paying = {payment_method: named, data, confirmation_token: token ?? options.confirmationToken, return_url, shipping, receipt_email, options: payment_method_options};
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
            const own = {
                iban: () => ({iban: source._fields[0].value}), auBankAccount: () => ({bsb_number: source._bsb.value, account_number: source._account.value}),
                ...Object.fromEntries(['epsBank', 'fpxBank', 'idealBank', 'p24Bank'].map((name) => [name, () => ({bank: source._fields[0].value})])),
            }[source._type];
            if (own) {
                const problem = source._validate();

                return problem ? {error: problem} : {details: own()};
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
            const {return_url, shipping, receipt_email, setup_future_usage, payment_method_options: options} = data;

            return this._act(await this._ask({do: 'confirm', secret, expects: type, ...paying, return_url, shipping, receipt_email, setup_future_usage, options}), secret, handleActions);
        }

        /* Bank accounts, and who somebody is. */

        async _verifyMicrodeposits(secret, name, kind, {amounts, descriptor_code} = {}) {
            this._checkSecret(secret, `stripe.${name}`, kind);

            return this._ask({do: 'verify', secret, amounts, descriptor_code});
        }

        verifyMicrodepositsForPayment(secret, data) {
            return this._verifyMicrodeposits(secret, 'verifyMicrodepositsForPayment', 'pi_', data);
        }

        verifyMicrodepositsForSetup(secret, data) {
            return this._verifyMicrodeposits(secret, 'verifyMicrodepositsForSetup', 'seti_', data);
        }

        async _collectBankAccount(kind, {clientSecret: secret, params = {}} = {}) {
            const method = `stripe.collectBankAccountFor${kind === 'pi_' ? 'Payment' : 'Setup'}`;
            this._checkSecret(secret, method, kind);
            if (params.payment_method_type !== 'us_bank_account') {
                refuse(`${method} takes params.payment_method_type us_bank_account only.`);
            }
            const known = await this._ask({do: 'retrieve', secret});
            const name = known.error ? null : await askInWindow('Connect your bank account', ['Choose what comes of a debit from it.', 'stripe-fake: here the customer would sign in to their bank.'], [
                ['pm_usBankAccount_success', 'Account that pays'], ['pm_usBankAccount_insufficientFunds', 'Account without enough money'], ['pm_usBankAccount_accountClosed', 'Closed account'],
                ['pm_usBankAccount_failMicrodeposits', 'Account to verify with microdeposits'], [null, 'Cancel'],
            ]);

            return name === null ? known : this._ask({do: 'collect_bank', secret, account_name: name, billing_details: params.payment_method_data?.billing_details});
        }

        collectBankAccountForPayment(options) {
            return this._collectBankAccount('pi_', options);
        }

        collectBankAccountForSetup(options) {
            return this._collectBankAccount('seti_', options);
        }

        async _connectAccounts({clientSecret: secret} = {}, token = false) {
            const known = await this._ask({do: 'connect_bank', secret});
            const connects = !known.error && await askInWindow('Connect your bank account', ['The bank is StripeBank, and the account ends in 6789.', 'stripe-fake: here the customer would sign in to their bank.'], [[true, 'Connect account'], [false, 'Cancel']]);

            return connects ? this._ask({do: 'connect_bank', secret, connects, token}) : known;
        }

        collectFinancialConnectionsAccounts(options) {
            return this._connectAccounts(options);
        }

        async collectBankAccountToken(options) {
            const result = await this._connectAccounts(options, true);

            return result.error ? result : {token: null, ...result};
        }

        async verifyIdentity(secret) {
            const known = await this._ask({do: 'identity', secret});
            if (known.error) {
                return known;
            }
            const answer = await askInWindow('Verify your identity', ['Choose what Stripe finds.', 'stripe-fake: here the person would photograph their document.'], [
                ['verify', 'Everything is fine'], ['fail', 'The document cannot be verified'], ['wait', 'Still checking'], [null, 'Cancel'],
            ]);

            return answer === null ? {error: {type: 'validation_error', code: 'session_cancelled', message: 'The person closed the window.'}} : this._ask({do: 'identity', secret, answer});
        }

        async createEphemeralKeyNonce({issuingCard} = {}) {
            return typeof issuingCard === 'string' ? {nonce: `ephkn_${crypto.getRandomValues(new Uint32Array(4)).join('')}`} : refuse('stripe.createEphemeralKeyNonce() needs an issuingCard.');
        }

        async handleNextAction({clientSecret: secret, hashedValue} = {}) {
            if (hashedValue !== undefined) {
                refuse('stripe-fake does not support handleNextAction() with a hashedValue. Pass the clientSecret.');
            }
            if (typeof secret !== 'string' || !SECRET.test(secret)) {
                refuse('stripe.handleNextAction() needs the clientSecret of a payment or a setup.');
            }
            const known = await this._ask({do: 'retrieve', secret});

            return known.error ? known : this._act(known, secret);
        }

        async handleCardAction(secret) {
            this._checkSecret(secret, 'stripe.handleCardAction', 'pi_');
            const known = await this._ask({do: 'retrieve', secret});
            if (!known.error && known.paymentIntent.confirmation_method !== 'manual') {
                refuse('handleCardAction: The PaymentIntent supplied does not require manual server-side confirmation. Please use confirmCardPayment instead to complete the payment.');
            }
            if (!known.error && known.paymentIntent.status !== 'requires_action') {
                return {error: {type: 'invalid_request_error', code: 'payment_intent_unexpected_state', message: `handleCardAction: the PaymentIntent is not in the requires_action state. Its status is ${known.paymentIntent.status}.`}};
            }

            return known.error ? known : this._act(known, secret);
        }

        /* What the server of the application goes on with. */

        async _submitted(elements, method) {
            if (!elements._isSubmitted) {
                refuse(`elements.submit() must be called before ${method}. Call elements.submit() as soon as your customer presses pay, prior to any asynchronous work. Integration guide: https://stripe.com/docs/payments/accept-a-payment-deferred`);
            }
            const problem = await elements._ready();

            return problem ? {error: problem} : null;
        }

        async createPaymentMethod(given = {}, older, details = {}) {
            const method = 'stripe.createPaymentMethod()';
            if (given.elements) {
                if (given.elements._options.paymentMethodCreation !== 'manual') {
                    refuse("To use createPaymentMethod with the Payment Element, your elements instance must be created with paymentMethodCreation: 'manual'.");
                }
                const problem = await this._submitted(given.elements, method);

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
            const problem = await this._submitted(elements, method);

            return problem ?? this._ask({do: 'confirmation_token', ...elements._collect(params, method), setup_future_usage: elements._options.setupFutureUsage ?? (['setup', 'subscription'].includes(elements._options.mode) ? 'off_session' : undefined), mode: elements._options.mode, typesNamedBy: elements._options.allowedPaymentMethodTypes ? 'allowed_payment_method_types' : elements._options.paymentMethodTypes ? 'payment_method_types' : undefined});
        }

        async createToken(source, details = {}) {
            if (['account', 'person'].includes(source)) {
                return this._ask({do: 'token', kind: source, data: details});
            }
            if (source === 'pii' || source === 'bank_account') {
                return this._ask({do: 'token', kind: source, data: source === 'pii' ? {id_number: details.personal_id_number ?? details.id_number} : details});
            }
            if (source === 'cvc_update') {
                const problem = details instanceof CardPart && details._type === 'cardCvc' ? details._validate() : refuse('stripe.createToken("cvc_update") needs a cardCvc Element.');

                return problem ? {error: problem} : this._ask({do: 'token', kind: source, data: {cvc: details._part.value}});
            }
            if (!(source instanceof Element) || !(source instanceof CardElement || source instanceof CardPart)) {
                refuse(`stripe-fake can make a token from a card element, bank_account, pii, cvc_update, account or person only. It got: ${source instanceof Element ? source._type : source}.`);
            }
            const card = this._typedCard(source, 'stripe.createToken()');

            return card.error ? card : this._ask({do: 'token', card: {address_zip: card.billing?.address?.postal_code, ...details, ...card.card}});
        }

        paymentRequest(options = {}) {
            return new PaymentRequest(this, options);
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

        /** The same session, shown by one element that has all the others in it. */
        initCheckoutFormSdk(options = {}) {
            return this.initCheckoutElementsSdk({...options, elementsOptions: {appearance: options.appearance, savedPaymentMethod: options.savedPaymentMethod}});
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
    for (const [names, reason] of Object.entries(UNSUPPORTED)) {
        for (const name of names.split(' ')) {
            StripeFake.prototype[name] = () => {
                if (RELEASE === 'endive' && name === 'createSource') {
                    throw Object.assign(new Error(`Unsupported on version [${RELEASE}]: stripe.${name}`), {name: 'VersionError'});
                }
                refuse(`stripe-fake does not support stripe.${name}(), ${reason}.`);
            };
        }
    }

    const Stripe = function (key, options) {
        return new StripeFake(key, options);
    };
    Stripe.version = RELEASE;
    window.Stripe = Stripe;
})();
