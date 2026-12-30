/*
 * The stand-in for Stripe's Connect embedded components that the local server of stripe-fake serves. Each component shows a page of the
 * server in a frame, about the connected account of the account session.
 *
 * https://docs.stripe.com/connect/get-started-connect-embedded-components
 */
(() => {
    'use strict';

    const loadedFrom = document.currentScript && document.currentScript.src ? new URL(document.currentScript.src) : null;
    // A test can also answer the requests to connect-js.stripe.com with this script, and then only the server knows where it is.
    const SERVER = loadedFrom && /^https?:$/.test(loadedFrom.protocol) && !/(^|\.)stripe\.com$/.test(loadedFrom.hostname) ? loadedFrom.origin : '__SERVER__';
    const COMPONENTS = '__COMPONENTS__';
    /** What a component is told. The page of the server does nothing with those that only change texts or filters. */
    const LISTENERS = {
        'account-onboarding': ['OnExit', 'OnStepChange'], 'account-management': ['OnSectionOpen'], 'notification-banner': ['OnNotificationsChange'],
        'payment-details': ['OnClose'], 'payout-details': ['OnClose'], 'payment-disputes': ['OnDisputesLoaded'],
        'payout-reconciliation-report': ['OnReportAvailabilityLoaded'], 'instant-payouts-promotion': ['OnInstantPayoutsPromotionLoaded', 'OnInstantPayoutCreated'],
        'tax-settings': ['OnTaxSettingsUpdated'], 'tax-registrations': ['OnAfterTaxRegistrationAdded', 'OnAfterTaxRegistrationExpired'], 'terminal-hardware-shop': ['OnCheckoutFinished'],
    };
    const SETTINGS = {
        'account-onboarding': ['FullTermsOfServiceUrl', 'RecipientTermsOfServiceUrl', 'PrivacyPolicyUrl', 'SkipTermsOfServiceCollection', 'CollectionOptions'],
        'account-management': ['CollectionOptions'], 'notification-banner': ['CollectionOptions'],
        payments: ['DefaultFilters'], 'payment-details': ['Payment'], 'payment-disputes': ['Payment'], 'payout-details': ['Payout'],
        'issuing-card': ['DefaultCard', 'CardSwitching', 'FetchEphemeralKey', 'ShowSpendControls'], 'issuing-cards-list': ['FetchEphemeralKey', 'ShowSpendControls', 'IssuingProgram'],
        'financial-account': ['FinancialAccount'], 'financial-account-transactions': ['FinancialAccount'], 'payment-method-settings': ['PaymentMethodConfiguration'],
        'tax-settings': ['HideProductTaxCodeSelector', 'DisplayHeadOfficeCountries'], 'tax-registrations': ['DisplayCountries'],
        'reporting-chart': ['ReportName', 'IntervalStart', 'IntervalEnd', 'IntervalType', 'Height'],
    };
    /** The settings that the page of the server needs to know. Changing one shows the component again. */
    const SENT = ['DefaultCard', 'CardSwitching', 'ShowSpendControls', 'FinancialAccount', 'PaymentMethodConfiguration', 'HideProductTaxCodeSelector', 'DisplayHeadOfficeCountries', 'DisplayCountries', 'ReportName', 'IntervalStart', 'IntervalEnd', 'IntervalType', 'Height', 'DefaultFilters'];
    const ID_OF = {'payment-details': 'Payment', 'payment-disputes': 'Payment', 'payout-details': 'Payout', 'financial-account': 'FinancialAccount', 'financial-account-transactions': 'FinancialAccount', 'reporting-chart': 'ReportName'};

    class IntegrationError extends Error {
        constructor(message) {
            super(message);
            this.name = 'IntegrationError';
        }
    }

    class Component extends HTMLElement {
        #connector = null;
        #frame = null;
        #told = {};
        #turn = 0;

        constructor() {
            super();
            const name = this.component;
            for (const what of ['OnLoadError', 'OnLoaderStart', ...(LISTENERS[name] || []), ...(SETTINGS[name] || [])]) {
                const set = (value) => {
                    this.#told[what] = value;
                    if (what === ID_OF[name] || SENT.includes(what)) {
                        this.#show();
                    }
                };
                // The package @stripe/connect-js puts a method of its own over the first and calls the second.
                this[`set${what}`] = set;
                this[`set${what}InternalOnly`] = set;
            }
        }

        get component() {
            return this.localName.replace('stripe-connect-', '');
        }

        /** Its page in the language that the application chose since. */
        #again = (event) => {
            if (event.detail === this.#connector) {
                this.#show();
            }
        };

        setConnector(connector) {
            this.#connector = connector;
            this.#show();
        }

        connectedCallback() {
            window.addEventListener('message', this.#hear);
            document.addEventListener('stripe-fake:locale', this.#again);
            this.#show();
        }

        disconnectedCallback() {
            window.removeEventListener('message', this.#hear);
            document.removeEventListener('stripe-fake:locale', this.#again);
            if (this.#frame) {
                this.#frame.remove();
                this.#frame = null;
            }
        }

        async #show() {
            const connector = this.#connector;
            const id = ID_OF[this.component] ? this.#told[ID_OF[this.component]] : undefined;
            if (!connector || !this.isConnected || (ID_OF[this.component] && !id)) {
                return;
            }
            const turn = ++this.#turn;
            let secret;
            try {
                secret = await connector.secret();
                if (typeof secret !== 'string' || !/^accs_secret_\w+$/.test(secret)) {
                    throw new IntegrationError('fetchClientSecret has to give the client_secret of an account session.');
                }
            } catch (error) {
                this.#fail(error instanceof Error ? error.message : String(error), 'authentication_error');

                return;
            }
            // Several settings in a row load the page once.
            if (!this.isConnected || this.#connector !== connector || turn !== this.#turn) {
                return;
            }
            const settings = new URLSearchParams();
            if (id && !SENT.includes(ID_OF[this.component])) {
                settings.set('id', id);
            }
            for (const name of (SETTINGS[this.component] || []).filter((name) => SENT.includes(name) && this.#told[name] !== undefined && this.#told[name] !== null)) {
                const value = this.#told[name];
                settings.set(name, value instanceof Date ? value.toISOString() : (typeof value === 'object' && !Array.isArray(value) ? JSON.stringify(value) : String(value)));
            }
            if (connector.locale()) {
                settings.set('locale', connector.locale());
            }
            const frame = document.createElement('iframe');
            frame.title = `stripe-fake: ${this.component.replace(/-/g, ' ')}`;
            frame.style.cssText = 'display:block;border:0;width:100%;height:200px';
            frame.src = `${SERVER}/connect/${secret}/${this.component}${settings.size ? `?${settings}` : ''}`;
            if (this.#frame) {
                this.#frame.remove();
            }
            this.#frame = frame;
            this.append(frame);
            this.#tell('OnLoaderStart', {elementTagName: this.component});
        }

        #hear = (event) => {
            if (!this.#frame || event.source !== this.#frame.contentWindow || event.origin !== SERVER || !event.data) {
                return;
            }
            const data = event.data;
            if (data.stripeFake === 'height') {
                this.#frame.style.height = `${Math.ceil(Number(data.height) || 0)}px`;
            } else if (data.stripeFake === 'tell' && data.error) {
                this.#fail(data.error, 'api_error');
            } else if (data.stripeFake === 'tell' && (LISTENERS[this.component] || []).includes(data.event)) {
                data.value ? this.#tell(data.event, data.value) : this.#tell(data.event);
            } else if (data.stripeFake === 'tell' && data.event === 'nothing') {
                this.#frame.style.display = 'none';
            } else if (data.stripeFake === 'tell' && data.event === 'card') {
                this.#fetchKey(data.card);
            } else if (data.stripeFake === 'tell' && data.event === 'exit') {
                this.#tell('OnExit');
            } else if (data.stripeFake === 'tell' && data.event === 'notifications') {
                this.#tell('OnNotificationsChange', {total: data.total, actionRequired: data.actionRequired});
            } else if (data.stripeFake === 'tell' && data.event === 'disputes') {
                this.#tell('OnDisputesLoaded', {total: data.total});
            }
        };

        /** With a key for the card from the platform, the page can show its number. */
        async #fetchKey(card) {
            const fetchKey = this.#told.FetchEphemeralKey;
            const frame = this.#frame;
            if (typeof fetchKey !== 'function') {
                return;
            }
            const nonce = `ephkn_${crypto.getRandomValues(new Uint32Array(4)).join('')}`;
            try {
                const answer = await fetchKey({issuingCard: card, nonce});
                if (!answer || answer.issuingCard !== card || answer.nonce !== nonce || typeof answer.ephemeralKeySecret !== 'string') {
                    throw new IntegrationError('fetchEphemeralKey has to give issuingCard, nonce and ephemeralKeySecret.');
                }
                if (this.#frame === frame && frame) {
                    frame.contentWindow.postMessage({stripeFake: 'key', card, nonce, secret: answer.ephemeralKeySecret}, SERVER);
                }
            } catch (error) {
                this.#fail(error instanceof Error ? error.message : String(error), 'authentication_error');
            }
        }

        #tell(what, value) {
            if (typeof this.#told[what] === 'function') {
                this.#told[what](value);
            }
        }

        #fail(message, type) {
            console.warn(`stripe-fake: ${this.component}: ${message}`);
            this.#tell('OnLoadError', {error: {type, message}, elementTagName: this.component});
        }
    }

    for (const name of COMPONENTS) {
        if (!customElements.get(`stripe-connect-${name}`)) {
            customElements.define(`stripe-connect-${name}`, class extends Component {});
        }
    }
    const init = (options) => {
        if (!options || typeof options.publishableKey !== 'string' || typeof options.fetchClientSecret !== 'function') {
            throw new IntegrationError('init() takes a publishableKey and a function fetchClientSecret.');
        }
        if (!options.publishableKey.startsWith('pk_test_')) {
            throw new IntegrationError('stripe-fake takes publishable test keys only, such as pk_test_shop.');
        }
        let secret = options.metaOptions && options.metaOptions.eagerClientSecretPromise ? Promise.resolve(options.metaOptions.eagerClientSecretPromise) : null;
        let locale = options.locale;
        const connect = {
            // Without one, the pages follow the browser.
            locale: () => locale,
            secret: () => {
                if (secret === null) {
                    secret = Promise.resolve().then(() => options.fetchClientSecret());
                    // The next component may try again.
                    secret.catch(() => {
                        secret = null;
                    });
                }

                return secret;
            },
        };

        return {
            connect,
            create: (name) => {
                if (!COMPONENTS.includes(name)) {
                    throw new IntegrationError(`There is no component ${name}.`);
                }
                const element = document.createElement(`stripe-connect-${name}`);
                element.setConnector(connect);

                return element;
            },
            // Its pages look plain whatever the appearance says.
            update: (changes) => {
                if (changes && changes.locale && changes.locale !== locale) {
                    locale = changes.locale;
                    document.dispatchEvent(new CustomEvent('stripe-fake:locale', {detail: connect}));
                }
            },
            logout: async () => {
                secret = null;
            },
            debugInstance: () => ({}),
        };
    };

    const waiting = window.StripeConnect && typeof window.StripeConnect.onLoad === 'function' ? window.StripeConnect.onLoad : null;
    window.StripeConnect = {
        init,
        // Set after the script has loaded, it runs at once.
        set onLoad(listener) {
            if (typeof listener === 'function') {
                Promise.resolve().then(listener);
            }
        },
    };
    if (waiting) {
        waiting();
    }
})();
