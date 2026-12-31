import {readFileSync} from 'node:fs';
import {expect, test} from './support.mjs';

const open = async (page, app, fake) => {
    await page.goto(app.address);
    await page.addScriptTag({url: `${fake.address}/v1.0/connect.js`});
};
const session = async (fake, account, components) => (await fake.post('account_sessions', {account, components: Object.fromEntries(components.map((name) => [name, {enabled: true}]))})).client_secret;

test('takes a seller through onboarding inside the page', async ({page, app, fake}) => {
    const account = await fake.post('accounts', {type: 'express', country: 'GB', capabilities: {card_payments: {requested: true}, transfers: {requested: true}}});
    const secret = await session(fake, account.id, ['account_onboarding', 'notification_banner']);
    await open(page, app, fake);
    await page.evaluate((secret) => {
        window.events = [];
        const connect = StripeConnect.init({publishableKey: 'pk_test_shop', fetchClientSecret: async () => secret});
        const banner = connect.create('notification-banner');
        banner.setOnNotificationsChange((event) => events.push(event));
        const form = connect.create('account-onboarding');
        form.setOnExit(() => events.push('exit'));
        document.body.append(banner, form);
    }, secret);

    const form = page.frameLocator('stripe-connect-account-onboarding iframe');
    await form.getByRole('button', {name: 'Fill in test data'}).click();
    await form.getByRole('button', {name: 'Agree and submit'}).click();
    await expect(form.getByText('You have left the form.')).toBeVisible();
    await expect.poll(() => page.evaluate(() => events)).toEqual([{total: 1, actionRequired: 1}, 'exit']);
    expect((await fake.get(`accounts/${account.id}`)).payouts_enabled).toBe(true);
});

test('speaks the language that the page names, and changes it', async ({page, app, fake}) => {
    const account = await fake.post('accounts', {type: 'express', country: 'GB', capabilities: {card_payments: {requested: true}, transfers: {requested: true}}});
    const secret = await session(fake, account.id, ['account_onboarding', 'payouts']);
    await open(page, app, fake);
    await page.evaluate((secret) => {
        window.connect = StripeConnect.init({publishableKey: 'pk_test_shop', fetchClientSecret: async () => secret, locale: 'de-DE'});
        document.body.append(connect.create('payouts'), connect.create('account-onboarding'));
    }, secret);

    const payouts = page.frameLocator('stripe-connect-payouts iframe');
    const form = page.frameLocator('stripe-connect-account-onboarding iframe');
    await expect(payouts.getByText('Es gibt noch keine Auszahlungen.')).toBeVisible();
    await expect(form.getByLabel('Vorname').first()).toBeVisible();
    await page.evaluate(() => connect.update({locale: 'fr-FR'}));
    await expect(payouts.locator('html')).toHaveAttribute('lang', 'fr');
    await expect(form.locator('html')).toHaveAttribute('lang', 'fr');
    await expect(page.locator('stripe-connect-payouts iframe')).toHaveCount(1);
});

test('works with the package of Stripe', async ({page, app, fake}) => {
    const {result: account} = await fake.call(['connectAccount']);
    const secret = await session(fake, account.id, ['payments']);
    await open(page, app, fake);
    // The package takes a script that is there already.
    const code = readFileSync(new URL('node_modules/@stripe/connect-js/dist/pure.js', import.meta.url), 'utf8');
    await page.addScriptTag({content: `window.exports = {};${code.replace("'use strict';", '')};window.load = exports.loadConnectAndInitialize;`});
    await page.evaluate((secret) => {
        window.errors = [];
        const connect = load({publishableKey: 'pk_test_shop', fetchClientSecret: async () => secret});
        const payments = connect.create('payments');
        const payouts = connect.create('payouts');
        payouts.setOnLoadError(({error}) => errors.push(error.message));
        document.body.append(payments, payouts);
    }, secret);

    await expect(page.frameLocator('stripe-connect-payments iframe').getByText('There are no payments yet.')).toBeVisible();
    await expect.poll(() => page.evaluate(() => errors[0])).toContain('components[payouts][enabled]');
    expect(await page.evaluate(() => {
        try {
            StripeConnect.init({publishableKey: 'pk_test_shop', fetchClientSecret: async () => ''}).create('sales-robot');
        } catch (error) {
            return error.message;
        }
    })).toBe('There is no component sales-robot.');
});

test('tells the page about taxes, and shows a chart and nothing for no money', async ({page, app, fake}) => {
    const {result: account} = await fake.call(['connectAccount']);
    await fake.post('payment_intents', {amount: 5000, currency: 'usd', payment_method: 'pm_card_visa', allowed_payment_method_types: ['card'], confirm: true}, account.id);
    const secret = await session(fake, account.id, ['tax_registrations', 'reporting_chart', 'instant_payouts_promotion']);
    await open(page, app, fake);
    await page.evaluate((secret) => {
        window.events = [];
        const connect = StripeConnect.init({publishableKey: 'pk_test_shop', fetchClientSecret: async () => secret});
        const taxes = connect.create('tax-registrations');
        taxes.setDisplayCountries(['GB', 'IE']);
        taxes.setOnAfterTaxRegistrationAdded(({id}) => events.push(id.slice(0, 7)));
        const chart = connect.create('reporting-chart');
        chart.setReportName('gross_volume');
        chart.setIntervalStart(new Date(Date.UTC(2020, 0, 1)));
        chart.setHeight('320px');
        const promotion = connect.create('instant-payouts-promotion');
        promotion.setOnInstantPayoutsPromotionLoaded(({promotionShown}) => events.push(promotionShown));
        document.body.append(taxes, chart, promotion);
    }, secret);

    const taxes = page.frameLocator('stripe-connect-tax-registrations iframe');
    await expect(taxes.getByLabel('Country').locator('option')).toHaveText(['Choose', 'Ireland', 'United Kingdom']);
    await taxes.getByLabel('Country').selectOption('GB');
    await taxes.getByRole('button', {name: 'Add'}).click();
    await expect(taxes.getByText('Your registration was added.')).toBeVisible();
    await expect(page.frameLocator('stripe-connect-reporting-chart iframe').getByRole('img', {name: 'Gross volume'})).toBeVisible();
    await expect(page.locator('stripe-connect-reporting-chart iframe')).toHaveCount(1);
    await expect(page.locator('stripe-connect-instant-payouts-promotion iframe')).toBeHidden();
    expect((await page.evaluate(() => events)).sort()).toEqual([false, 'taxreg_']);
});

test('shows the number of an issued card with a key of the platform', async ({page, app, fake}) => {
    const {result: account} = await fake.call(['connectAccount']);
    const holder = await fake.post('issuing/cardholders', {type: 'company', name: 'Pots', billing: {address: {line1: '1 Main St', city: 'Austin', state: 'TX', postal_code: '78701', country: 'US'}}}, account.id);
    const card = await fake.post('issuing/cards', {cardholder: holder.id, currency: 'usd', type: 'virtual'}, account.id);
    const secret = await session(fake, account.id, ['issuing_card']);
    await page.exposeFunction('askPlatform', async (issuingCard, nonce) => (await fake.post('ephemeral_keys', {issuing_card: issuingCard, nonce}, account.id)).secret);
    await open(page, app, fake);
    await page.evaluate(([secret, card]) => {
        const element = StripeConnect.init({publishableKey: 'pk_test_shop', fetchClientSecret: async () => secret}).create('issuing-card');
        element.setDefaultCard(card);
        element.setFetchEphemeralKey(async ({issuingCard, nonce}) => ({issuingCard, nonce, ephemeralKeySecret: await askPlatform(issuingCard, nonce)}));
        document.body.append(element);
    }, [secret, card.id]);

    const frame = page.frameLocator('stripe-connect-issuing-card iframe');
    await frame.getByRole('button', {name: 'Show numbers'}).click();
    await expect(frame.getByText(card.last4, {exact: false}).last()).toBeVisible();
    await expect(frame.getByText('Security code')).toBeVisible();
});
