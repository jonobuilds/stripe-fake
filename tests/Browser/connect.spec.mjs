import {readFileSync} from 'node:fs';
import {expect, test} from './support.mjs';

const open = async (page, app, fake) => {
    await page.goto(app.address);
    await page.addScriptTag({url: `${fake.address}/v1.0/connect.js`});
};
const session = async (fake, account, components) => (await fake.post('account_sessions', {account, components: Object.fromEntries(components.map((name) => [name, {enabled: true}]))})).client_secret;

test('takes a seller through onboarding inside the page', async ({page, app, fake}) => {
    const account = await fake.post('accounts', {type: 'express', country: 'GB', capabilities: {transfers: {requested: true}}});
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

test('works with the package of Stripe, and says what is missing', async ({page, app, fake}) => {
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
            StripeConnect.init({publishableKey: 'pk_test_shop', fetchClientSecret: async () => ''}).create('tax-settings');
        } catch (error) {
            return error.message;
        }
    })).toBe('stripe-fake does not have the component tax-settings.');
});
