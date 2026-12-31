import {bank, expect, fillInCard, paymentFields, replaceStripe, test} from './support.mjs';

/** Mounts a Payment Element, and keeps its events. */
const mountPayment = (page, options, element = {}) => page.evaluate(([options, element]) => {
    window.stripe = Stripe('pk_test_shop');
    window.elements = stripe.elements(options);
    window.events = [];
    const payment = elements.create('payment', element);
    ['ready', 'change', 'loaderror'].forEach((name) => payment.on(name, (event) => events.push({name, ...event})));
    payment.mount('#one');

    return new Promise((resolve) => payment.on('ready', () => resolve()) && payment.on('loaderror', () => resolve()));
}, [options, element]);
const confirm = (page, options = {}) => page.evaluate((options) => stripe.confirmPayment({elements, redirect: 'if_required', ...options}), options);

test('pays with the Payment Element and comes back to the application', async ({page, app, fake}) => {
    const payment = await fake.post('payment_intents', {amount: 5000, currency: 'usd'});
    await page.goto(app.address);
    await mountPayment(page, {clientSecret: payment.client_secret});
    await fillInCard(paymentFields(page), '4242424242424242');
    page.evaluate(() => stripe.confirmPayment({elements, confirmParams: {return_url: `${location.origin}/thanks?order=1`}})).catch(() => {});
    await page.waitForURL(/thanks/);

    const back = new URL(page.url()).searchParams;
    expect(Object.fromEntries(back)).toEqual({order: '1', payment_intent: payment.id, payment_intent_client_secret: payment.client_secret, redirect_status: 'succeeded'});
    expect((await fake.get(`payment_intents/${payment.id}`)).status).toBe('succeeded');
    const [method] = (await fake.get('events?type=payment_intent.succeeded')).data;
    expect(method.data.object.id).toBe(payment.id);
    const charge = await fake.get(`charges/${method.data.object.latest_charge}`);
    expect(charge.billing_details.address).toMatchObject({country: 'US', postal_code: '12345'});
});

test('tells what is wrong with a card before it sends anything', async ({page, app, fake}) => {
    const payment = await fake.post('payment_intents', {amount: 5000, currency: 'usd'});
    await page.goto(app.address);
    await mountPayment(page, {clientSecret: payment.client_secret});
    const fields = paymentFields(page);
    await expect.poll(() => page.evaluate(() => events.map(({name}) => name))).toEqual(['ready', 'change']);

    expect((await confirm(page)).error).toEqual({type: 'validation_error', code: 'incomplete_number', message: 'Your card number is incomplete.', extra_fields: {localized: true}});
    await expect(fields.getByText('Your security code is incomplete.')).toBeVisible();
    await fields.getByLabel('Card number').fill('4242424242424241');
    await expect(fields.getByText('Your card number is invalid.')).toBeVisible();
    await fillInCard(fields, '4242424242424242');
    await fields.getByLabel('Expiration date').fill('12/20');
    await expect(fields.getByText('Your card’s expiration year is in the past.')).toBeVisible();
    await fields.getByLabel('Expiration date').fill('1/40');
    await expect(fields.getByLabel('Expiration date')).toHaveValue('01 / 40');
    expect(await page.evaluate(() => events.at(-1))).toEqual({name: 'change', elementType: 'payment', collapsed: false, empty: false, complete: true, value: {type: 'card', billingDetails: {address: {country: 'US', postalCode: '12345'}}}});
    await expect(page.locator('#one')).toHaveClass(/StripeElement--complete/);
});

test('shows declined cards, those that are not for tests, and what the bank asks', async ({page, app, fake}) => {
    const payment = await fake.post('payment_intents', {amount: 5000, currency: 'usd'});
    await page.goto(app.address);
    await mountPayment(page, {clientSecret: payment.client_secret});
    const fields = paymentFields(page);

    await fields.getByText('Fill in a test card').click();
    await fields.getByRole('button', {name: 'Has too little money'}).click();
    expect((await confirm(page)).error).toMatchObject({type: 'card_error', code: 'card_declined', decline_code: 'insufficient_funds', message: 'Your card has insufficient funds. Try a different card.', doc_url: 'https://stripe.com/docs/error-codes/card-declined', payment_intent: {id: payment.id, status: 'requires_payment_method', source: null}});
    await fields.getByLabel('Card number').fill('4111111111111111');
    expect((await confirm(page)).error).toMatchObject({type: 'card_error', decline_code: 'test_mode_live_card'});

    await fields.getByLabel('Card number').fill('4000002760003184');
    const refused = confirm(page);
    await bank(page).getByRole('button', {name: 'Fail'}).click();
    expect((await refused).error.code).toBe('payment_intent_authentication_failure');
    const paid = confirm(page);
    await bank(page).getByRole('button', {name: 'Complete'}).click();
    expect((await paid).paymentIntent).toMatchObject({status: 'succeeded', amount: 5000});
    await expect(page.locator('iframe#challengeFrame')).toHaveCount(0);
});

test('follows what a test planned for the next confirmation', async ({page, app, fake}) => {
    const payment = await fake.post('payment_intents', {amount: 5000, currency: 'usd'});
    await fake.call(['nextConfirmation'], ['declines', 'lost_card']);
    await page.goto(app.address);
    await mountPayment(page, {clientSecret: payment.client_secret});
    await fillInCard(paymentFields(page), '4242424242424242');
    expect((await confirm(page)).error.decline_code).toBe('lost_card');
    expect((await confirm(page)).paymentIntent.status).toBe('succeeded');
});

test('goes to the page of Klarna and back, and takes a card when the customer changes their mind', async ({page, app, fake}) => {
    const payment = await fake.post('payment_intents', {amount: 5000, currency: 'eur', allowed_payment_method_types: ['card', 'klarna', 'sepa_debit']});
    await page.goto(app.address);
    await mountPayment(page, {clientSecret: payment.client_secret}, {layout: 'tabs'});
    const fields = paymentFields(page);
    await fields.getByRole('tab', {name: 'Klarna'}).click();
    await fields.getByLabel('Email').fill('ada@example.com');
    const leave = () => page.evaluate(() => stripe.confirmPayment({elements, confirmParams: {return_url: `${location.origin}/thanks`}})).catch(() => {});
    leave();
    await page.waitForURL(/authenticate/);
    await page.getByRole('button', {name: 'Refuse'}).click();
    await page.waitForURL(/redirect_status=failed/);

    await page.goto(app.address);
    await mountPayment(page, {clientSecret: payment.client_secret});
    await fields.getByRole('button', {name: 'Klarna'}).click();
    await fields.getByLabel('Email').fill('ada@example.com');
    leave();
    await page.waitForURL(/authenticate/);
    await page.goBack();
    await mountPayment(page, {clientSecret: payment.client_secret});
    await fillInCard(fields, '4242424242424242');
    expect((await confirm(page)).paymentIntent.status).toBe('succeeded');
});

test('pays from a bank account, whose money comes later', async ({page, app, fake}) => {
    for (const [currency, type, fill] of [
        ['eur', 'sepa_debit', (fields) => fields.getByLabel('IBAN').fill('DE89370400440532013000')],
        ['usd', 'us_bank_account', async (fields) => {
            await fields.getByLabel('Routing number').fill('110000000');
            await fields.getByLabel('Account number').fill('000123456789');
        }],
        ['gbp', 'bacs_debit', async (fields) => {
            await fields.getByText('Fill in a test account').click();
            await fields.getByRole('button', {name: 'Its money comes later'}).click();
            await fields.getByLabel('Address').fill('1 High Street');
            await fields.getByLabel('City').fill('Leeds');
            await fields.getByLabel('Postal code').fill('LS1 1AA');
        }],
    ]) {
        const payment = await fake.post('payment_intents', {amount: 5000, currency, allowed_payment_method_types: [type]});
        await page.goto(app.address);
        await mountPayment(page, {clientSecret: payment.client_secret});
        const fields = paymentFields(page);
        await fields.getByLabel('Full name').fill('Ada Lovelace');
        await fields.getByLabel('Email').fill('ada@example.com');
        await fill(fields);
        expect((await confirm(page)).paymentIntent, type).toMatchObject({status: 'processing'});
    }
});

test('saves a card, also with a customer session that shows it again', async ({page, app, fake}) => {
    const customer = await fake.post('customers', {email: 'ada@example.com'});
    const setup = await fake.post('setup_intents', {customer: customer.id});
    await page.goto(app.address);
    await mountPayment(page, {clientSecret: setup.client_secret});
    await fillInCard(paymentFields(page), '4242424242424242');
    const {setupIntent} = await page.evaluate(() => stripe.confirmSetup({elements, redirect: 'if_required'}));
    expect(setupIntent).toMatchObject({id: setup.id, status: 'succeeded'});
    await fake.post(`payment_methods/${setupIntent.payment_method}`, {allow_redisplay: 'always'});

    const session = await fake.post('customer_sessions', {customer: customer.id, components: {payment_element: {enabled: true, features: {payment_method_redisplay: 'enabled', payment_method_save: 'enabled', payment_method_save_usage: 'off_session'}}}});
    const payment = await fake.post('payment_intents', {amount: 5000, currency: 'usd', customer: customer.id});
    await page.goto(app.address);
    await mountPayment(page, {clientSecret: payment.client_secret, customerSessionClientSecret: session.client_secret});
    await expect(paymentFields(page).getByLabel(/visa •••• 4242/)).toBeChecked();
    expect((await confirm(page)).paymentIntent).toMatchObject({status: 'succeeded', payment_method: setupIntent.payment_method});

    const other = await fake.post('payment_intents', {amount: 5000, currency: 'usd', customer: customer.id});
    await page.goto(app.address);
    await mountPayment(page, {clientSecret: other.client_secret, customerSessionClientSecret: session.client_secret});
    await paymentFields(page).getByLabel('New payment method').check();
    await fillInCard(paymentFields(page), '5555555555554444');
    await paymentFields(page).getByLabel('Save payment details for future purchases').check();
    expect((await confirm(page)).paymentIntent).toMatchObject({status: 'succeeded', setup_future_usage: 'off_session'});
    expect((await fake.get(`customers/${customer.id}/payment_methods`)).data).toHaveLength(2);
});

test('collects a card first and lets the server pay with a confirmation token', async ({page, app, fake}) => {
    await fake.post('customers');
    await page.goto(app.address);
    await mountPayment(page, {mode: 'payment', amount: 5000, currency: 'usd'});
    await page.evaluate(() => new Promise((resolve) => {
        const address = elements.create('address', {mode: 'shipping'});
        address.on('ready', resolve);
        address.mount('#two');
    }));
    const address = page.frameLocator('iframe[title="Secure address input frame"]');
    await address.getByLabel('Full name').fill('Ada Lovelace');
    await address.getByLabel('Address', {exact: true}).fill('1 Main Street');
    await address.getByLabel('City').fill('Springfield');
    await address.getByLabel('State').selectOption('IL');
    await address.getByLabel('ZIP code').fill('62701');
    await fillInCard(paymentFields(page), '4000002760003184');

    expect(await page.evaluate(() => stripe.createConfirmationToken({elements}).catch((error) => error.name))).toBe('IntegrationError');
    expect(await page.evaluate(() => elements.submit())).toEqual({selectedPaymentMethod: 'card'});
    const {confirmationToken} = await page.evaluate(() => stripe.createConfirmationToken({elements, params: {return_url: 'https://shop.example/back'}}));
    expect(confirmationToken).toMatchObject({object: 'confirmation_token', payment_method_preview: {type: 'card', card: {last4: '3184', exp_year: 2034}}, shipping: {name: 'Ada Lovelace'}});

    const payment = await fake.post('payment_intents', {amount: 5000, currency: 'usd', confirm: true, confirmation_token: confirmationToken.id});
    expect(payment).toMatchObject({status: 'requires_action', next_action: {type: 'use_stripe_sdk'}, shipping: {address: {state: 'IL'}}});
    const handled = page.evaluate((clientSecret) => stripe.handleNextAction({clientSecret}), payment.client_secret);
    await bank(page).getByRole('button', {name: 'Complete'}).click();
    expect((await handled).paymentIntent.status).toBe('succeeded');
});

test('pays with the older elements for a card, and makes payment methods and tokens from them', async ({page, app, fake}) => {
    const payment = await fake.post('payment_intents', {amount: 5000, currency: 'usd'});
    await page.goto(app.address);
    await page.evaluate(() => {
        window.stripe = Stripe('pk_test_shop');
        const elements = stripe.elements();
        window.number = elements.create('cardNumber');
        number.mount('#one');
        elements.create('cardExpiry').mount('#two');
        elements.create('cardCvc').mount('#three');
    });
    expect(await page.evaluate(() => stripe.createPaymentMethod({type: 'card', card: number}))).toEqual({error: {type: 'validation_error', code: 'incomplete_number', message: 'Your card number is incomplete.'}});
    await page.frameLocator('iframe[title="Secure card number input frame"]').locator('[name=cardnumber]').pressSequentially('378282246310005');
    await page.frameLocator('iframe[title="Secure expiration date input frame"]').getByPlaceholder('MM / YY').pressSequentially('1234');
    await page.frameLocator('iframe[title="Secure CVC input frame"]').locator('[name=cvc]').fill('1234');

    const {paymentMethod} = await page.evaluate(() => stripe.createPaymentMethod({type: 'card', card: number, billing_details: {email: 'ada@example.com'}}));
    expect(paymentMethod).toMatchObject({type: 'card', card: {brand: 'amex', exp_month: 12, exp_year: 2034}, billing_details: {email: 'ada@example.com'}});
    const {token} = await page.evaluate(() => stripe.createToken(number));
    expect(token).toMatchObject({id: 'tok_amex', object: 'token', type: 'card', card: {last4: '8431'}});
    const {paymentIntent} = await page.evaluate((secret) => stripe.confirmCardPayment(secret, {payment_method: {card: number}, receipt_email: 'ada@example.com'}), payment.client_secret);
    expect(paymentIntent).toMatchObject({status: 'succeeded', receipt_email: 'ada@example.com'});
});

test('works in React without a change, with the script of the fake in place of js.stripe.com', async ({page, app, fake}) => {
    await replaceStripe(page, fake.address);
    const payment = await fake.post('payment_intents', {amount: 5000, currency: 'usd'});
    await page.goto(`${app.address}/react?kind=payment&secret=${payment.client_secret}`);
    await fillInCard(paymentFields(page), '4000002760003184');
    const address = page.frameLocator('iframe[title="Secure address input frame"]');
    await address.getByLabel('Full name').fill('Ada');
    await address.getByLabel('Country or region').selectOption('GB');
    await expect(address.getByLabel('State')).toBeHidden();
    await address.getByLabel('Address', {exact: true}).fill('1 High Street');
    await address.getByLabel('City').fill('Leeds');
    await address.getByLabel('Postal code').fill('LS1 1AA');
    await page.getByRole('button', {name: 'Pay'}).click();
    await bank(page).getByRole('button', {name: 'Complete'}).click();
    await expect(page.locator('output')).toHaveText('succeeded');
    expect((await fake.get(`payment_intents/${payment.id}`)).shipping).toMatchObject({name: 'Ada', address: {country: 'GB', postal_code: 'LS1 1AA'}});

    const second = await fake.post('payment_intents', {amount: 700, currency: 'usd'});
    await page.goto(`${app.address}/react?kind=card&secret=${second.client_secret}`);
    const card = page.frameLocator('iframe[title="Secure card payment input frame"]');
    await card.getByPlaceholder('Card number').pressSequentially('4242424242424242');
    await page.keyboard.type('1234123');
    await page.getByRole('button', {name: 'Pay'}).click();
    await expect(page.locator('output')).toHaveText('succeeded');
});

test('is what loadStripe finds when the page loads it first', async ({page, app, fake}) => {
    const payment = await fake.post('payment_intents', {amount: 700, currency: 'usd'});
    const asked = [];
    page.on('request', (request) => asked.push(request.url()));
    await page.goto(`${app.address}/loaded?kind=card&secret=${payment.client_secret}`);
    const card = page.frameLocator('iframe[title="Secure card payment input frame"]');
    await card.getByPlaceholder('Card number').pressSequentially('4242424242424242');
    await page.keyboard.type('1234123');
    await page.getByRole('button', {name: 'Pay'}).click();
    await expect(page.locator('output')).toHaveText('succeeded');
    expect(asked.filter((url) => url.includes('stripe.com'))).toEqual([]);
});

test('works with a strict Content-Security-Policy', async ({page, app, fake}) => {
    const payment = await fake.post('payment_intents', {amount: 5000, currency: 'usd'});
    await page.goto(`${app.address}/strict`);
    await mountPayment(page, {clientSecret: payment.client_secret});
    await fillInCard(paymentFields(page), '4000002760003184');
    const paid = confirm(page);
    await bank(page).getByRole('button', {name: 'Complete'}).click();
    expect((await paid).paymentIntent.status).toBe('succeeded');
});

test('says what an application does wrong', async ({page, app, fake}) => {
    const payment = await fake.post('payment_intents', {amount: 5000, currency: 'usd'});
    await page.goto(app.address);
    const thrown = (code) => page.evaluate(`(async () => { try { const stripe = Stripe('pk_test_shop'); ${code}; return 'nothing'; } catch (error) { return error.name + ': ' + error.message; } })()`);

    expect(await thrown("Stripe('sk_test_shop')")).toContain('IntegrationError: You should not use your secret key');
    expect(await thrown("Stripe('pk_live_shop')")).toContain('refuses live keys');
    expect(await thrown("stripe.elements().create('payment')")).toContain('you must pass a clientSecret or mode');
    expect(await thrown("stripe.elements().create('issuingCardPinDisplay')")).toContain('stripe-fake has no issuingCardPinDisplay Element');
    expect(await thrown("stripe.elements().create('card').mount('#none')")).toContain('applies to no DOM elements');
    expect(await thrown("await stripe.confirmPayment({elements: stripe.elements({mode: 'payment', amount: 100, currency: 'usd'}), confirmParams: {return_url: 'https://shop.example'}})")).toContain('You must pass in a clientSecret');
    expect(await thrown(`await stripe.confirmPayment({elements: stripe.elements({clientSecret: '${payment.client_secret}'})})`)).toContain('should have a mounted Payment Element');
    expect(await thrown(`await stripe.confirmPayment({clientSecret: '${payment.client_secret}'})`)).toContain('return_url');
    expect(await thrown(`await stripe.handleCardAction('${payment.client_secret}')`)).toContain('does not require manual server-side confirmation');
    expect(await thrown("stripe.elements({mode: 'payment', amount: 100, currency: 'usd', paymentMethodTypes: ['card']})")).toContain('allowedPaymentMethodTypes');
    expect(await thrown("stripe.elements({mode: 'payment', currency: 'usd'})")).toContain('Missing value for options: amount should be a number.');
    expect(await thrown('await stripe.createSource()')).toBe('VersionError: Unsupported on version [endive]: stripe.createSource');
    expect(await page.evaluate(() => Stripe('pk_test_shop').retrievePaymentIntent('pi_1_secret_2'))).toMatchObject({error: {type: 'invalid_request_error', code: 'resource_missing'}});
});

test('pays with a payment method by its ID, and without one says what is missing', async ({page, app, fake}) => {
    const payment = await fake.post('payment_intents', {amount: 5000, currency: 'usd'});
    await page.goto(app.address);
    const [card, nothing, paid] = await page.evaluate(async (clientSecret) => {
        const stripe = Stripe('pk_test_shop');

        return [
            await stripe.confirmCardPayment(clientSecret), await stripe.confirmPayment({clientSecret, redirect: 'if_required'}),
            await stripe.confirmPayment({clientSecret, redirect: 'if_required', confirmParams: {payment_method: 'pm_card_visa'}}),
        ];
    }, payment.client_secret);
    expect(card.error).toMatchObject({code: 'payment_intent_incompatible_payment_method', payment_intent: {id: payment.id}});
    expect(nothing.error).toMatchObject({code: 'payment_intent_unexpected_state', message: 'A processing error occurred.', shouldRetry: false, payment_intent: {id: payment.id}});
    expect(paid.paymentIntent.status).toBe('succeeded');
});

test('opens no way to pay by itself without a card, and asks iDEAL customers for their name', async ({page, app, fake}) => {
    const payment = await fake.post('payment_intents', {amount: 5000, currency: 'eur', allowed_payment_method_types: ['ideal', 'bancontact']});
    await page.goto(app.address);
    await mountPayment(page, {clientSecret: payment.client_secret});
    await expect.poll(() => page.evaluate(() => events.at(-1))).toEqual({name: 'change', elementType: 'payment', collapsed: true, complete: false, empty: true, value: {type: 'ideal'}});
    expect((await confirm(page)).error).toMatchObject({type: 'validation_error', code: 'invalid_name_ideal'});
    await paymentFields(page).getByLabel('Full name').fill('Ada Lovelace');
    page.evaluate(() => stripe.confirmPayment({elements, confirmParams: {return_url: `${location.origin}/thanks`}})).catch(() => {});
    await page.waitForURL(/authenticate/);
});

test('speaks the language that the application names', async ({page, app, fake}) => {
    const payment = await fake.post('payment_intents', {amount: 5000, currency: 'eur'});
    await page.goto(app.address);
    await mountPayment(page, {clientSecret: payment.client_secret, locale: 'de'});
    const fields = paymentFields(page);
    await expect(fields.getByLabel('Kartennummer')).toBeVisible();
    await expect(fields.locator('html')).toHaveAttribute('lang', 'de');
    await expect(fields.locator('select[name="country"] option[value="AT"]')).toHaveText('Österreich');
    const {error} = await confirm(page);
    expect(error).toMatchObject({code: 'incomplete_number'});
    expect(error.message).not.toBe('Your card number is incomplete.');

    await page.evaluate(() => elements.getElement('payment').destroy());
    await mountPayment(page, {clientSecret: payment.client_secret, locale: 'ar'});
    await expect(paymentFields(page).locator('html')).toHaveAttribute('dir', 'rtl');
});

test.describe('in a French browser', () => {
    test.use({locale: 'fr-CA'});

    test('follows the browser, and says in its language that a card is declined', async ({page, app, fake}) => {
        const payment = await fake.post('payment_intents', {amount: 5000, currency: 'eur'});
        await page.goto(app.address);
        await mountPayment(page, {clientSecret: payment.client_secret});
        const fields = paymentFields(page);
        await expect(fields.locator('html')).toHaveAttribute('lang', 'fr');
        await fields.locator('input[name="number"]').fill('4000000000000002');
        await fields.locator('input[name="expiry"]').fill('12 / 34');
        await fields.locator('input[name="cvc"]').fill('123');
        await fields.locator('select[name="country"]').selectOption('FR');
        const {error} = await confirm(page);
        expect(error.code).toBe('card_declined');
        expect(error.message).toMatch(/refusée/);
    });
});

test('refuses a payment that is not like the elements that the page made', async ({page, app, fake}) => {
    await page.goto(app.address);
    const thrown = (options) => page.evaluate((options) => { try { Stripe('pk_test_shop').elements(options); return 'nothing'; } catch (error) { return error.message; } }, options);
    expect(await thrown({mode: 'payment', amount: 0, currency: 'usd'})).toBe('Invalid value for elements(): `amount` must be greater than 0');
    expect(await thrown({mode: 'payment', amount: 10.5, currency: 'usd'})).toContain('You specified: 10.5.');
    expect(await thrown({mode: 'payment', amount: 100, currency: 'USD'})).toContain('currency should be one of the following strings: aed, afn');
    expect(await thrown({amount: 100, currency: 'usd'})).toContain('only applicable when a `mode` is set');
    expect(await thrown({mode: 'subscription', amount: 0, currency: 'usd'})).toBe('nothing');

    await mountPayment(page, {mode: 'payment', amount: 5000, currency: 'usd'});
    await fillInCard(paymentFields(page), '4242424242424242');
    const pay = async (params) => {
        const {client_secret: clientSecret} = await fake.post('payment_intents', {amount: 6000, currency: 'usd', automatic_payment_methods: {enabled: 'true'}, ...params});

        return page.evaluate(async (clientSecret) => {
            await elements.submit();

            return stripe.confirmPayment({elements, clientSecret, confirmParams: {return_url: `${location.origin}/thanks`}, redirect: 'if_required'});
        }, clientSecret);
    };
    expect((await pay({currency: 'eur'})).error).toMatchObject({type: 'invalid_request_error', param: 'currency', payment_intent: {status: 'requires_payment_method'}});
    expect((await pay({})).paymentIntent).toMatchObject({status: 'succeeded', amount: 6000});
});
