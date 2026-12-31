import {bank, expect, fillInCard, paymentFields, test} from './support.mjs';

/** Runs in the page of the application, and gives back what the script says without what a browser can't send. */
const inPage = (page, code, given = {}) => page.evaluate(`(async (given) => { const stripe = window.shop ??= Stripe('pk_test_shop'); ${code} })(${JSON.stringify(given)})`);
/** A button of the application that starts something, whose answer the test reads later. */
const start = (page, code, given = {}) => page.evaluate(`((given) => { const stripe = window.shop ??= Stripe('pk_test_shop'); window.answer = (async () => { ${code} })(); window.answer.catch((error) => { window.wrong = error.message; }); })(${JSON.stringify(given)})`);
const answer = (page) => page.evaluate('window.answer');
const express = (page) => page.frameLocator('iframe[title="Secure express checkout frame"]');
const withWallets = (page, ...wallets) => page.addInitScript(`window.stripeFake = {wallets: ${JSON.stringify(wallets)}}`);

test('pays with Apple Pay from the Express Checkout Element, with shipping', async ({page, app, fake}) => {
    await withWallets(page, 'applePay');
    await page.goto(app.address);
    await start(page, `
        const elements = stripe.elements({mode: 'payment', amount: 1000, currency: 'gbp'});
        const element = elements.create('expressCheckout', {emailRequired: true, shippingAddressRequired: true, shippingRates: [{id: 'slow', displayName: 'Slow', amount: 0}, {id: 'fast', displayName: 'Fast', amount: 500}]});
        window.told = [];
        element.on('ready', ({availablePaymentMethods}) => window.told.push(availablePaymentMethods));
        element.on('click', ({resolve}) => resolve({lineItems: [{name: 'Tea', amount: 1000}]}));
        element.on('shippingaddresschange', ({address, resolve}) => { window.told.push(address.country); resolve(); });
        element.on('shippingratechange', ({shippingRate, resolve}) => { elements.update({amount: 1000 + shippingRate.amount}); resolve({lineItems: [{name: 'Tea', amount: 1000}, {name: shippingRate.displayName, amount: shippingRate.amount}]}); });
        const event = await new Promise((resolve) => { element.on('confirm', resolve); element.mount('#one'); });
        await elements.submit();
        const {confirmationToken, error} = await stripe.createConfirmationToken({elements});
        return {error, token: confirmationToken?.id, type: event.expressPaymentType, email: event.billingDetails.email, rate: event.shippingRate.id};
    `);
    await express(page).getByRole('button', {name: 'Apple Pay'}).click();
    const sheet = bank(page);
    await expect(sheet.getByText('To pay: £10.00')).toBeVisible();
    await sheet.getByLabel('Fast').check();
    await expect(sheet.getByText('To pay: £15.00')).toBeVisible();
    await sheet.getByLabel('Email').fill('ada@example.com');
    await sheet.getByRole('button', {name: 'Pay'}).click();
    const {token, ...rest} = await answer(page);
    expect(rest).toMatchObject({type: 'apple_pay', email: 'ada@example.com', rate: 'fast'});
    expect(await page.evaluate('window.told')).toEqual([{applePay: true, googlePay: false, link: false, paypal: false, amazonPay: false, klarna: false}, 'US']);
    const payment = await fake.post('payment_intents', {amount: 1500, currency: 'gbp', confirm: true, confirmation_token: token, return_url: 'https://shop.example', expand: ['latest_charge']});
    expect(payment).toMatchObject({status: 'succeeded', shipping: {address: {city: 'San Francisco'}}});
    expect(payment.latest_charge.payment_method_details.card.wallet).toMatchObject({type: 'apple_pay'});
});

test('shows no wallet unless the test says that the browser has one, and tells when it is closed', async ({page, app, fake}) => {
    await page.goto(app.address);
    expect(await inPage(page, `
        const element = stripe.elements({mode: 'payment', amount: 1000, currency: 'gbp'}).create('expressCheckout');
        const ready = new Promise((resolve) => element.on('ready', (event) => resolve(event.availablePaymentMethods ?? 'none')));
        element.mount('#one');
        return [await ready, await stripe.paymentRequest({country: 'GB', currency: 'gbp', total: {label: 'Tea', amount: 100}}).canMakePayment()];
    `)).toEqual(['none', null]);
    const payment = await fake.post('payment_intents', {amount: 1000, currency: 'usd', allowed_payment_method_types: ['card', 'link', 'klarna']});
    await start(page, `
        const elements = stripe.elements({clientSecret: given.secret});
        const element = elements.create('expressCheckout');
        window.told = [];
        element.on('cancel', () => window.told.push('cancel'));
        const confirmed = new Promise((resolve) => element.on('confirm', resolve));
        element.mount('#two');
        await confirmed;
        const {paymentIntent, error} = await stripe.confirmPayment({elements, confirmParams: {return_url: 'https://shop.example'}, redirect: 'if_required'});
        return error?.message ?? paymentIntent.status;
    `, {secret: payment.client_secret});
    const buttons = page.locator('#two iframe').contentFrame();
    await buttons.getByRole('button', {name: 'Klarna'}).click();
    await bank(page).getByRole('button', {name: 'Cancel'}).click();
    await buttons.getByRole('button', {name: 'Link'}).click();
    await bank(page).getByRole('button', {name: 'Pay'}).click();
    expect(await answer(page)).toBe('succeeded');
    expect(await page.evaluate('window.told')).toEqual(['cancel']);
    expect((await fake.get(`payment_intents/${payment.id}?expand[]=payment_method`)).payment_method).toMatchObject({type: 'link', link: {email: 'jenny.rosen@example.com'}});
});

test('pays with the older payment request button', async ({page, app, fake}) => {
    await withWallets(page, 'googlePay');
    await page.goto(app.address);
    const payment = await fake.post('payment_intents', {amount: 1000, currency: 'gbp'});
    await start(page, `
        const request = stripe.paymentRequest({country: 'GB', currency: 'gbp', total: {label: 'Tea', amount: 1000}, requestPayerEmail: true});
        const can = await request.canMakePayment();
        const paid = new Promise((resolve) => request.on('paymentmethod', async (event) => {
            const {paymentIntent} = await stripe.confirmCardPayment(given.secret, {payment_method: event.paymentMethod.id}, {handleActions: false});
            event.complete('success');
            resolve([can.googlePay, event.payerEmail, event.walletName, paymentIntent.status]);
        }));
        stripe.elements().create('paymentRequestButton', {paymentRequest: request}).mount('#one');
        return paid;
    `, {secret: payment.client_secret});
    await page.frameLocator('iframe[title="Secure payment button frame"]').getByRole('button', {name: 'Google Pay'}).click();
    await bank(page).getByRole('button', {name: 'Pay'}).click();
    expect(await answer(page)).toEqual([true, 'jenny.rosen@example.com', 'googlePay', 'succeeded']);
});

test('pays with a wallet and with Link in the Payment Element', async ({page, app, fake}) => {
    await withWallets(page, 'google_pay');
    await page.goto(app.address);
    for (const [name, type] of [['Google Pay', 'card'], ['Link', 'link']]) {
        const payment = await fake.post('payment_intents', {amount: 1000, currency: 'usd', allowed_payment_method_types: ['card', 'link']});
        await start(page, `
            document.querySelector('#one').replaceChildren();
            const elements = stripe.elements({clientSecret: given.secret});
            elements.create('payment', {layout: 'tabs'}).mount('#one');
            await new Promise((resolve) => { window.pay = resolve; });
            const {paymentIntent, error} = await stripe.confirmPayment({elements, confirmParams: {return_url: 'https://shop.example'}, redirect: 'if_required'});
            return error?.message ?? paymentIntent.status;
        `, {secret: payment.client_secret});
        await paymentFields(page).getByRole('tab', {name}).click();
        await page.evaluate('window.pay()');
        await bank(page).getByRole('button', {name: 'Pay'}).click();
        expect(await answer(page)).toBe('succeeded');
        expect((await fake.get(`payment_intents/${payment.id}?expand[]=payment_method`)).payment_method.type).toBe(type);
    }
});

const TYPES = [
    ['boleto', 'brl', {'CPF or CNPJ': '000.000.000-00', 'Full name': 'Ada', Email: 'ada@example.com', Address: 'Rua 1', City: 'Rio', State: 'RJ', 'Postal code': '20000'}, 'Pay the voucher now', 'succeeded'],
    ['oxxo', 'mxn', {'Full name': 'Ada Lovelace', Email: 'ada@example.com'}, 'Close', 'requires_action'],
    ['blik', 'pln', {'BLIK code': '123456'}, 'Complete', 'succeeded'],
    ['wechat_pay', 'cny', {}, 'Complete', 'succeeded'],
    ['paynow', 'sgd', {}, 'Fail', 'refused'],
    ['acss_debit', 'cad', {'Transit number': '11000', 'Institution number': '000', 'Account number': '000123456789', 'Full name': 'Ada', Email: 'ada@example.com'}, null, 'any'],
    ['au_becs_debit', 'aud', {BSB: '000000', 'Account number': '000123456', 'Full name': 'Ada', Email: 'ada@example.com'}, null, 'processing'],
];
for (const [type, currency, fields, press, status] of TYPES) {
    test(`pays with ${type} in the Payment Element`, async ({page, app, fake}) => {
        await page.goto(app.address);
        const payment = await fake.post('payment_intents', {amount: 10000, currency, allowed_payment_method_types: [type], ...(type === 'acss_debit' ? {payment_method_options: {acss_debit: {mandate_options: {payment_schedule: 'sporadic', transaction_type: 'personal'}}}} : {})});
        await start(page, `
            const elements = stripe.elements({clientSecret: given.secret});
            elements.create('payment').mount('#one');
            await new Promise((resolve) => { window.pay = resolve; });
            const {paymentIntent, error} = await stripe.confirmPayment({elements, confirmParams: {return_url: 'https://shop.example'}, redirect: 'if_required'});
            return error ? (error.type === 'validation_error' ? error.message : 'refused') : paymentIntent.status;
        `, {secret: payment.client_secret});
        await expect(paymentFields(page).getByText('stripe-fake: use test cards only')).toBeVisible();
        for (const [label, value] of Object.entries(fields)) {
            await paymentFields(page).getByLabel(label, {exact: true}).fill(value);
        }
        await page.evaluate('window.pay()');
        if (press) {
            await bank(page).getByRole('button', {name: press}).click();
        }
        const found = await answer(page);
        status === 'any' ? expect(['processing', 'requires_action', 'succeeded']).toContain(found) : expect(found).toBe(status);
    });
}

const PERSON = {'Full name': 'Ada', Email: 'ada@example.com'};
const HOME = {Address: 'Main 1', City: 'Rio', State: 'RJ', 'Postal code': '20000'};
const SAVED = [
    ['blik', {'BLIK code': '123456'}, 'Complete'],
    ['boleto', {'CPF or CNPJ': '000.000.000-00', ...PERSON, ...HOME}, null],
    ['crypto', {}, 'Complete'],
    ['payto', {PayID: 'ada+succeed@example.com', 'Full name': 'Ada'}, 'Complete'],
    ['pix', {'CPF or CNPJ': '000.000.000-00', ...PERSON}, 'Complete'],
    ['upi', {'Full name': 'Ada', ...HOME}, 'Complete'],
];
for (const [type, fields, press] of SAVED) {
    test(`saves ${type} in the Payment Element`, async ({page, app, fake}) => {
        await page.goto(app.address);
        const customer = await fake.post('customers');
        const setup = await fake.post('setup_intents', {customer: customer.id, allowed_payment_method_types: [type]});
        await start(page, `
            const elements = stripe.elements({clientSecret: given.secret});
            elements.create('payment').mount('#one');
            await new Promise((resolve) => { window.pay = resolve; });
            const {setupIntent, error} = await stripe.confirmSetup({elements, confirmParams: {return_url: given.back}, redirect: 'if_required'});
            return error?.message ?? setupIntent.status;
        `, {secret: setup.client_secret, back: `${app.address}/thanks`});
        await expect(paymentFields(page).getByText('stripe-fake: use test cards only')).toBeVisible();
        for (const [label, value] of Object.entries(fields)) {
            await paymentFields(page).getByLabel(label, {exact: true}).fill(value);
        }
        await page.evaluate('window.pay()');
        if (type === 'crypto') { // The customer connects a wallet at another address.
            await page.getByRole('button', {name: 'Approve'}).click();
            await page.waitForURL(/thanks.*redirect_status=succeeded/);
        } else {
            press && await bank(page).getByRole('button', {name: press}).click();
            expect(await answer(page)).toBe('succeeded');
        }
        expect(await fake.get(`setup_intents/${setup.id}?expand[]=payment_method`)).toMatchObject({status: 'succeeded', payment_method: {type, customer: customer.id}});
    });
}

test('saves PayPal, which the customer approves on its page', async ({page, app, fake}) => {
    await page.goto(app.address);
    const customer = await fake.post('customers');
    const setup = await fake.post('setup_intents', {customer: customer.id, allowed_payment_method_types: ['card', 'paypal']});
    await start(page, `
        const elements = stripe.elements({clientSecret: given.secret});
        elements.create('payment', {layout: 'tabs'}).mount('#one');
        await new Promise((resolve) => { window.pay = resolve; });
        return stripe.confirmSetup({elements, confirmParams: {return_url: given.back}});
    `, {secret: setup.client_secret, back: `${app.address}/thanks`});
    await paymentFields(page).getByRole('tab', {name: 'PayPal'}).click();
    await page.evaluate('window.pay()');
    await page.getByRole('button', {name: 'Approve'}).click();
    await page.waitForURL(/thanks.*redirect_status=succeeded/);
    expect(await fake.get(`setup_intents/${setup.id}?expand[]=payment_method`)).toMatchObject({status: 'succeeded', payment_method: {type: 'paypal', customer: customer.id}});
});

test('connects a bank account, and verifies one with microdeposits', async ({page, app, fake}) => {
    await page.goto(app.address);
    const customer = await fake.post('customers');
    const setup = await fake.post('setup_intents', {customer: customer.id, allowed_payment_method_types: ['us_bank_account']});
    const collect = `
        const {setupIntent, error} = await stripe.collectBankAccountForSetup({clientSecret: given.secret, params: {payment_method_type: 'us_bank_account', payment_method_data: {billing_details: {name: 'Ada', email: 'ada@example.com'}}}});
        if (error || setupIntent.status !== 'requires_confirmation') return error?.message ?? setupIntent.status;
        const confirmed = await stripe.confirmUsBankAccountSetup(given.secret);
        return confirmed.error?.message ?? [confirmed.setupIntent.status, confirmed.setupIntent.next_action?.type ?? null];
    `;
    await start(page, collect, {secret: setup.client_secret});
    await bank(page).getByRole('button', {name: 'Cancel'}).click();
    expect(await answer(page)).toBe('requires_payment_method');
    await start(page, collect, {secret: setup.client_secret});
    await bank(page).getByRole('button', {name: 'Account to verify with microdeposits'}).click();
    expect(await answer(page)).toEqual(['requires_action', 'verify_with_microdeposits']);
    expect(await inPage(page, "return (await stripe.verifyMicrodepositsForSetup(given.secret, {amounts: [32, 45]})).setupIntent.status;", {secret: setup.client_secret})).toBe('succeeded');

    const session = await fake.post('financial_connections/sessions', {account_holder: {type: 'customer', customer: customer.id}, permissions: ['payment_method']});
    await start(page, 'return (await stripe.collectFinancialConnectionsAccounts({clientSecret: given.secret})).financialConnectionsSession.accounts.length;', {secret: session.client_secret});
    await bank(page).getByRole('button', {name: 'Connect account'}).click();
    expect(await answer(page)).toBe(1);
});

test('checks who somebody is, and shows them the card that was issued to them', async ({page, app, fake}) => {
    await page.goto(app.address);
    const check = await fake.post('identity/verification_sessions', {type: 'document'});
    await start(page, 'return stripe.verifyIdentity(given.secret);', {secret: check.client_secret});
    await bank(page).getByRole('button', {name: 'Everything is fine'}).click();
    expect((await answer(page)).error).toBeUndefined();
    expect((await fake.get(`identity/verification_sessions/${check.id}`)).status).toBe('verified');

    const holder = await fake.post('issuing/cardholders', {name: 'Ada Lovelace', type: 'individual', billing: {address: {line1: '1 St', city: 'SF', state: 'CA', postal_code: '94111', country: 'US'}}});
    const card = await fake.post('issuing/cards', {cardholder: holder.id, currency: 'usd', type: 'virtual', status: 'active'});
    const {nonce} = await inPage(page, 'return stripe.createEphemeralKeyNonce({issuingCard: given.card});', {card: card.id});
    const response = await fetch(`${fake.address}/v1/ephemeral_keys`, {method: 'POST', headers: {authorization: 'Bearer sk_test_shop', 'stripe-version': '2026-12-16.endive'}, body: new URLSearchParams({issuing_card: card.id, nonce})});
    const key = await response.json();
    await inPage(page, `
        const elements = stripe.elements();
        const options = {issuingCard: given.card, nonce: given.nonce, ephemeralKeySecret: given.key};
        elements.create('issuingCardNumberDisplay', options).mount('#one');
        elements.create('issuingCardCvcDisplay', options).mount('#two');
    `, {card: card.id, nonce, key: key.secret});
    const shown = await fake.get(`issuing/cards/${card.id}?expand[]=number&expand[]=cvc`);
    await expect(page.locator('#one iframe').contentFrame().locator('body')).toHaveText(shown.number.replace(/(.{4})(?=.)/g, '$1 '));
    await expect(page.locator('#two iframe').contentFrame().locator('body')).toHaveText(shown.cvc);
});

test('makes tokens of a bank account, a personal number and a security code, and pays from Australia', async ({page, app, fake}) => {
    await page.goto(app.address);
    const payment = await fake.post('payment_intents', {amount: 1000, currency: 'aud', allowed_payment_method_types: ['au_becs_debit']});
    await start(page, `
        const account = {country: 'US', currency: 'usd', routing_number: '110000000', account_number: '000123456789', account_holder_name: 'Ada', account_holder_type: 'individual'};
        const elements = stripe.elements();
        const cvc = elements.create('cardCvc');
        const becs = elements.create('auBankAccount', {iconStyle: 'default'});
        cvc.mount('#one');
        becs.mount('#two');
        await new Promise((resolve) => { window.pay = resolve; });
        const {paymentIntent, error} = await stripe.confirmAuBecsDebitPayment(given.secret, {payment_method: {au_becs_debit: becs, billing_details: {name: 'Ada', email: 'ada@example.com'}}});
        return [(await stripe.createToken('bank_account', account)).token.type, (await stripe.createToken('pii', {personal_id_number: '000000000'})).token.type, (await stripe.createToken('cvc_update', cvc)).token.type, error?.message ?? paymentIntent.status];
    `, {secret: payment.client_secret});
    await page.locator('#one iframe').contentFrame().getByLabel('CVC').fill('123');
    await page.locator('#two iframe').contentFrame().getByLabel('BSB').fill('000000');
    await page.locator('#two iframe').contentFrame().getByLabel('bank account number').fill('000123456');
    await page.evaluate('window.pay()');
    expect(await answer(page)).toEqual(['bank_account', 'pii', 'cvc_update', 'processing']);
});

const tea = {quantity: 1, adjustable_quantity: {enabled: true, minimum: 1, maximum: 5}, price_data: {currency: 'gbp', unit_amount: 1200, product_data: {name: 'Tea'}}};

test('lets the customer change their order in Checkout with elements, and pay with a saved card', async ({page, app, fake}) => {
    await page.goto(app.address);
    const customer = await fake.post('customers', {email: 'ada@example.com'});
    const card = await fake.post('payment_methods', {type: 'card', card: {token: 'tok_visa'}, allow_redisplay: 'always'});
    await fake.post(`payment_methods/${card.id}/attach`, {customer: customer.id});
    const extra = await fake.post('prices', {currency: 'gbp', unit_amount: 300, product_data: {name: 'Milk'}});
    const session = await fake.post('checkout/sessions', {
        mode: 'payment', ui_mode: 'elements', customer: customer.id, line_items: [tea], optional_items: [{price: extra.id, quantity: 1}], tax_id_collection: {enabled: true}, consent_collection: {terms_of_service: 'required'},
        customer_update: {name: 'auto', address: 'auto'}, return_url: `${app.address}/thanks`,
    });
    const result = await inPage(page, `
        const checkout = stripe.initCheckoutElementsSdk({clientSecret: given.secret});
        const {actions} = await checkout.loadActions();
        const totals = [];
        const note = ({session, error}) => totals.push(error?.message ?? session.total.total.minorUnitsAmount);
        const [line] = actions.getSession().lineItems;
        note(await actions.updateLineItemQuantity({lineItem: line.id, quantity: 3}));
        note(await actions.updateLineItemQuantity({lineItem: line.id, quantity: 9}));
        note(await actions.addOptionalLineItem(given.extra));
        const selected = actions.getSession().optionalItems[0].isSelected;
        note(await actions.removeOptionalLineItem(given.extra));
        const wrong = await actions.updateTaxIdInfo({taxId: {type: 'gb_vat', value: 'nope'}, businessName: 'Ada Ltd'});
        const right = await actions.updateTaxIdInfo({taxId: {type: 'gb_vat', value: 'GB123456789'}, businessName: 'Ada Ltd'});
        const terms = checkout.createTermsElement();
        terms.mount('#one');
        const saved = actions.getSession().savedPaymentMethods[0].id;
        window.finish = () => actions.confirm({paymentMethod: saved, redirect: 'if_required'});
        const refused = await actions.confirm({paymentMethod: saved, redirect: 'if_required'});
        return {totals, selected, wrong: wrong.error.code, right: right.type, saved, refused: refused.error.message};
    `, {secret: session.client_secret, extra: extra.id});
    expect(result).toMatchObject({totals: [3600, expect.stringContaining('1 to 5'), 3900, 3600], selected: true, wrong: 'invalidTaxId', right: 'success', saved: card.id});
    await page.locator('#one iframe').contentFrame().getByLabel('I agree').check();
    expect((await page.evaluate('window.finish()')).type).toBe('success');
    const done = await fake.get(`checkout/sessions/${session.id}?expand[]=payment_intent`);
    expect(done).toMatchObject({status: 'complete', amount_total: 3600, consent: {terms_of_service: 'accepted'}, customer_details: {name: 'Ada Ltd', tax_ids: [{type: 'gb_vat', value: 'GB123456789'}]}, payment_intent: {payment_method: card.id}});
    expect((await fake.get(`customers/${customer.id}/tax_ids`)).data).toHaveLength(1);
});

test('shows tax and another currency in Checkout with elements', async ({page, app, fake}) => {
    await page.goto(app.address);
    await fake.call(['chargesTax', 20]);
    const price = await fake.post('prices', {currency: 'gbp', unit_amount: 1000, tax_behavior: 'exclusive', currency_options: {eur: {unit_amount: 1100, tax_behavior: 'exclusive'}}, product_data: {name: 'Tea'}});
    const session = await fake.post('checkout/sessions', {mode: 'payment', ui_mode: 'elements', customer_email: 'ada+location_FR@example.com', line_items: [{price: price.id, quantity: 1}], automatic_tax: {enabled: true}, return_url: `${app.address}/thanks`});
    await start(page, `
        const checkout = stripe.initCheckoutElementsSdk({clientSecret: given.secret});
        const {actions} = await checkout.loadActions();
        const before = actions.getSession();
        checkout.createCurrencySelectorElement().mount('#one');
        const {session: after} = await actions.updateBillingAddress({name: 'Ada', address: {country: 'GB', postal_code: 'SW1A 1AA'}});
        window.checkout = actions;
        return [before.currency, before.currencyOptions.length, before.tax.status, after.tax.status, after.total.taxExclusive.minorUnitsAmount > 0];
    `, {secret: session.client_secret});
    expect(await answer(page)).toEqual(['eur', 2, 'requires_billing_address', 'ready', true]);
    await page.locator('#one iframe').contentFrame().getByRole('button', {name: 'GBP'}).click();
    await expect.poll(() => page.evaluate('window.checkout.getSession().currency')).toBe('gbp');
});

test('completes a Checkout Session with the form that has everything, and with a wallet', async ({page, app, fake}) => {
    await withWallets(page, 'applePay');
    for (const kind of ['card', 'wallet']) {
        await page.goto(app.address);
        const session = await fake.post('checkout/sessions', {mode: 'payment', ui_mode: 'form', line_items: [tea], return_url: `${app.address}/thanks`});
        await start(page, `
            const checkout = stripe.initCheckoutFormSdk({clientSecret: given.secret});
            const {actions} = await checkout.loadActions();
            const form = checkout.createForm();
            const event = await new Promise((resolve) => { form.on('confirm', resolve); form.mount('#one'); });
            return actions.confirm({[event.expressPaymentType ? 'expressCheckoutConfirmEvent' : 'formConfirmEvent']: event, redirect: 'if_required'});
        `, {secret: session.client_secret});
        const form = page.locator('#one iframe').contentFrame();
        if (kind === 'card') {
            await form.getByLabel('Email').first().fill('ada@example.com');
            await fillInCard(form, '4242424242424242');
            await form.getByRole('button', {name: 'Pay £12.00'}).click();
        } else {
            await form.getByRole('button', {name: 'Apple Pay'}).click();
            await bank(page).getByRole('button', {name: 'Pay'}).click();
        }
        expect((await answer(page)).error).toBeUndefined();
        expect(await fake.get(`checkout/sessions/${session.id}`)).toMatchObject({status: 'complete', payment_status: 'paid'});
    }
});

test('keeps what a seller types in a token', async ({page, app, fake}) => {
    await page.goto(app.address);
    const [account, person] = await inPage(page, `
        const one = await stripe.createToken('account', {business_type: 'company', company: {name: 'Pots'}, tos_shown_and_accepted: true});
        const other = await stripe.createToken('person', {first_name: 'Ada', dob: {day: 10, month: 12, year: 1985}, relationship: {representative: true}});
        return [one.token?.id ?? one.error.message, other.token?.id ?? other.error.message];
    `, {});
    const made = await fake.post('accounts', {type: 'custom', country: 'US', capabilities: {transfers: {requested: true}}, account_token: account});
    expect(made).toMatchObject({business_type: 'company', company: {name: 'Pots'}});
    expect(await fake.post(`accounts/${made.id}/persons`, {person_token: person})).toMatchObject({first_name: 'Ada', dob: {year: 1985}});
});
