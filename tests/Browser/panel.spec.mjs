import {expect, test} from './support.mjs';

test('opens the panel with the first request, keeps it up to date and lets a month pass', async ({page, fake}) => {
    const problems = [];
    page.on('pageerror', (error) => problems.push(error.message));
    page.on('console', (message) => message.type() === 'error' && !message.text().includes('favicon') && problems.push(message.text()));
    await page.goto(fake.address);
    await expect(page.getByText('Waiting for your app')).toBeVisible();

    const customer = await fake.post('customers', {name: 'Ada', payment_method: 'pm_card_visa', invoice_settings: {default_payment_method: 'pm_card_visa'}});
    await expect(page.getByRole('link', {name: 'Ada'})).toBeVisible();
    const price = await fake.post('prices', {currency: 'gbp', unit_amount: 1000, recurring: {interval: 'month'}, product_data: {name: 'Pro'}});
    await fake.post('subscriptions', {customer: customer.id, items: [{price: price.id}]});
    await expect(page.getByRole('cell', {name: /^Active/})).toBeVisible();

    await page.getByRole('link', {name: 'Ada'}).click();
    await page.getByText('As JSON').last().click();
    await fake.post(`customers/${customer.id}`, {email: 'ada@example.com'});
    await expect(page.getByText('ada@example.com ·')).toBeVisible();
    await expect(page.getByText('"email": "ada@example.com"')).toBeVisible(); // Still open.

    await page.getByRole('button', {name: 'Is declined'}).click();
    await expect(page.getByRole('button', {name: 'Is declined', pressed: true})).toBeVisible();
    await page.getByRole('button', {name: 'Skip 1 month'}).click();
    await expect(page.getByRole('status').filter({hasText: '1 month (32 days) later.'})).toBeVisible();
    await expect(page.getByRole('complementary')).toContainText('A payment of £10.00 by Ada failed');
    await expect(page.getByText('Payment failed', {exact: true})).toBeVisible();

    await page.getByRole('combobox', {name: 'Next payment in your app'}).selectOption('Customer must approve it');
    await expect(page.getByRole('status').filter({hasText: 'Now pay in your app'})).toBeVisible();
    const payment = await fake.post('payment_intents', {amount: 500, currency: 'gbp', customer: customer.id, payment_method: 'pm_card_visa', confirm: true, return_url: 'https://shop.example'});
    expect(payment.status).toBe('requires_action');
    await page.getByRole('link', {name: 'Payments', exact: true}).click();
    await page.getByRole('button', {name: 'Approve'}).click();
    await expect(page.getByRole('row', {name: /£5\.00.*Paid/})).toBeVisible();
    expect(problems).toEqual([]);
});
