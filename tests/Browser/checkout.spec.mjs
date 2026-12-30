import {bank, expect, fillInCard, paymentFields, replaceStripe, test} from './support.mjs';

const tea = {quantity: 2, price_data: {currency: 'gbp', unit_amount: 1200, product_data: {name: 'Tea'}}};
const payInFrame = async (page, number) => {
    const checkout = page.frameLocator('iframe[name="embedded-checkout"]');
    await expect(checkout.getByRole('heading', {name: 'Tea'})).toBeVisible();
    await checkout.getByLabel('Email').fill('ada@example.com');
    await checkout.getByLabel('Card number').fill(number);
    await checkout.getByLabel('Expiry date').fill('12/34');
    await checkout.getByLabel('Security code').fill('123');
    await checkout.getByLabel('Name on the card').fill('Ada');
    await checkout.getByRole('button', {name: 'Pay £24.00'}).last().click();

    return checkout;
};

test('completes embedded Checkout and leaves for the return_url', async ({page, app, fake}) => {
    await replaceStripe(page, fake.address);
    const session = await fake.post('checkout/sessions', {mode: 'payment', ui_mode: 'embedded_page', line_items: [tea], return_url: `${app.address}/thanks?session={CHECKOUT_SESSION_ID}`});
    await page.goto(`${app.address}/react?kind=embedded&secret=${session.client_secret}`);
    const checkout = await payInFrame(page, '4000002760003184');
    await checkout.getByRole('button', {name: 'Approve'}).click();
    await page.waitForURL(`${app.address}/thanks?session=${session.id}`);
    expect((await fake.get(`checkout/sessions/${session.id}`))).toMatchObject({status: 'complete', payment_status: 'paid', amount_total: 2400});
});

test('tells the application when embedded Checkout is complete, without leaving', async ({page, app, fake}) => {
    await replaceStripe(page, fake.address);
    const session = await fake.post('checkout/sessions', {mode: 'payment', ui_mode: 'embedded_page', line_items: [tea], redirect_on_completion: 'never'});
    await page.goto(`${app.address}/react?kind=embedded&secret=${session.client_secret}`);
    const checkout = await payInFrame(page, '4242424242424242');
    await expect(checkout.getByRole('heading', {name: 'Thank you'})).toBeVisible();
    await expect(page.locator('output')).toHaveText('done');
});

test('completes a Checkout Session with elements', async ({page, app, fake}) => {
    await replaceStripe(page, fake.address);
    const coupon = await fake.post('coupons', {percent_off: 25, duration: 'once'});
    await fake.post('promotion_codes', {code: 'SPRING', promotion: {type: 'coupon', coupon: coupon.id}});
    const session = await fake.post('checkout/sessions', {mode: 'payment', ui_mode: 'elements', line_items: [tea], allow_promotion_codes: true, return_url: `${app.address}/thanks?session={CHECKOUT_SESSION_ID}`});
    await page.goto(`${app.address}/react?kind=checkout&secret=${session.client_secret}`);
    await expect(page.getByRole('heading')).toHaveText('Tea: £24.00');
    await page.getByRole('button', {name: 'Wrong code'}).click();
    await expect(page.locator('output')).toHaveText('This promotion code is invalid.');
    await page.getByRole('button', {name: 'Right code'}).click();
    await expect(page.getByRole('heading')).toHaveText('Tea: £18.00');

    await expect(page.getByRole('button', {name: 'Pay'})).toBeDisabled();
    await page.getByRole('button', {name: 'Email'}).click();
    await fillInCard(paymentFields(page), '4000000000000002');
    await page.getByRole('button', {name: 'Pay'}).click();
    await expect(page.locator('output')).toHaveText('Your card has been declined.');
    await paymentFields(page).getByLabel('Card number').fill('4000002760003184');
    await page.getByRole('button', {name: 'Pay'}).click();
    await bank(page).getByRole('button', {name: 'Complete'}).click();
    await page.waitForURL(`${app.address}/thanks?session=${session.id}`);
    expect((await fake.get(`checkout/sessions/${session.id}`))).toMatchObject({status: 'complete', amount_total: 1800, customer_details: {email: 'ada@example.com'}});
});

test('starts a subscription with the form of Checkout before clover', async ({page, app, fake}) => {
    const plan = {quantity: 1, price_data: {currency: 'usd', unit_amount: 2000, recurring: {interval: 'month'}, product_data: {name: 'Pro'}}};
    const session = await fake.post('checkout/sessions', {mode: 'subscription', ui_mode: 'elements', line_items: [plan], subscription_data: {trial_period_days: 14}, return_url: `${app.address}/thanks`});
    await page.goto(app.address);
    const shown = await page.evaluate(async (secret) => {
        window.checkout = await Stripe('pk_test_shop').initCheckout({fetchClientSecret: async () => secret});
        checkout.createPaymentElement().mount('#one');
        checkout.createBillingAddressElement().mount('#two');

        return checkout.session();
    }, session.client_secret);
    expect(shown).toMatchObject({total: {total: {minorUnitsAmount: 0}}, recurring: {interval: 'month', dueNext: {total: {minorUnitsAmount: 2000, amount: '$20.00'}}, trial: {trialPeriodDays: 14}}, canConfirm: false});

    await fillInCard(paymentFields(page), '4242424242424242');
    const address = page.frameLocator('iframe[title="Secure address input frame"]');
    await address.getByLabel('Full name').fill('Ada');
    await address.getByLabel('Address', {exact: true}).fill('1 Main Street');
    await address.getByLabel('City').fill('Springfield');
    await address.getByLabel('State').selectOption('IL');
    await address.getByLabel('ZIP code').fill('62701');
    const result = await page.evaluate(() => checkout.confirm({email: 'ada@example.com', redirect: 'if_required'}));
    expect(result).toMatchObject({type: 'success', session: {status: {type: 'complete', paymentStatus: 'paid'}}});
    const {data: [subscription]} = await fake.get('subscriptions');
    expect(subscription.status).toBe('trialing');
    expect((await fake.get(`customers/${subscription.customer}`)).email).toBe('ada@example.com');
});
