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
    const MISSING = 'balance-report documents financial-account financial-account-transactions instant-payouts-promotion issuing-card issuing-cards-list payment-method-settings payout-reconciliation-report reporting-chart tax-registrations tax-settings terminal-hardware-orders terminal-hardware-shop'.split(' ');
    /** What a component is told. The page of the server does nothing with those that only change texts or filters. */
    const LISTENERS = {
        'account-onboarding': ['OnExit', 'OnStepChange'], 'account-management': ['OnSectionOpen'], 'notification-banner': ['OnNotificationsChange'],
        'payment-details': ['OnClose'], 'payout-details': ['OnClose'], 'payment-disputes': ['OnDisputesLoaded'],
    };
    const SETTINGS = {
        'account-onboarding': ['FullTermsOfServiceUrl', 'RecipientTermsOfServiceUrl', 'PrivacyPolicyUrl', 'SkipTermsOfServiceCollection', 'CollectionOptions'],
        'account-management': ['CollectionOptions'], 'notification-banner': ['CollectionOptions'],
        payments: ['DefaultFilters'], 'payment-details': ['Payment'], 'payment-disputes': ['Payment'], 'payout-details': ['Payout'],
    };
    const ID_OF = {'payment-details': 'Payment', 'payment-disputes': 'Payment', 'payout-details': 'Payout'};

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

        constructor() {
            super();
            const name = this.component;
            for (const what of ['OnLoadError', 'OnLoaderStart', ...(LISTENERS[name] || []), ...(SETTINGS[name] || [])]) {
                const set = (value) => {
                    this.#told[what] = value;
                    if (what === ID_OF[name]) {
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

        setConnector(connector) {
            this.#connector = connector;
            this.#show();
        }

        connectedCallback() {
            window.addEventListener('message', this.#hear);
            this.#show();
        }

        disconnectedCallback() {
            window.removeEventListener('message', this.#hear);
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
            if (!this.isConnected || this.#connector !== connector) {
                return;
            }
            const frame = document.createElement('iframe');
            frame.title = `stripe-fake: ${this.component.replace(/-/g, ' ')}`;
            frame.style.cssText = 'display:block;border:0;width:100%;height:200px';
            frame.src = `${SERVER}/connect/${secret}/${this.component}${id ? `?id=${encodeURIComponent(id)}` : ''}`;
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
            } else if (data.stripeFake === 'tell' && data.event === 'exit') {
                this.#tell('OnExit');
            } else if (data.stripeFake === 'tell' && data.event === 'notifications') {
                this.#tell('OnNotificationsChange', {total: data.total, actionRequired: data.actionRequired});
            } else if (data.stripeFake === 'tell' && data.event === 'disputes') {
                this.#tell('OnDisputesLoaded', {total: data.total});
            }
        };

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
    // A name that fails with a reason is better than an empty place in the page.
    for (const name of MISSING) {
        if (!customElements.get(`stripe-connect-${name}`)) {
            customElements.define(`stripe-connect-${name}`, class extends HTMLElement {
                setConnector() {
                    throw new IntegrationError(`stripe-fake does not have the component ${name}.`);
                }
            });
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
        const connect = {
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
                    throw new IntegrationError(MISSING.includes(name) ? `stripe-fake does not have the component ${name}.` : `There is no component ${name}.`);
                }
                const element = document.createElement(`stripe-connect-${name}`);
                element.setConnector(connect);

                return element;
            },
            // Its pages look plain whatever the appearance says.
            update: () => {},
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
