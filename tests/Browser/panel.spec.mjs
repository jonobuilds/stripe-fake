import {expect, test} from './support.mjs';

test('opens the panel with the first request, keeps it up to date and lets a month pass', async ({page, fake}) => {
    const problems = [];
    page.on('pageerror', (error) => problems.push(error.message));
    page.on('console', (message) => message.type() === 'error' && !message.text().includes('favicon') && problems.push(message.text()));
    await page.goto(fake.address);
    await expect(page.getByText('Nothing has happened yet')).toBeVisible();

    const customer = await fake.post('customers', {name: 'Ada', payment_method: 'pm_card_visa', invoice_settings: {default_payment_method: 'pm_card_visa'}});
    await expect(page.getByRole('link', {name: 'Ada'})).toBeVisible();
    const price = await fake.post('prices', {currency: 'gbp', unit_amount: 1000, recurring: {interval: 'month'}, product_data: {name: 'Pro'}});
    await fake.post('subscriptions', {customer: customer.id, items: [{price: price.id}]});
    await expect(page.getByRole('cell', {name: 'active'})).toBeVisible();

    await page.getByRole('link', {name: 'Ada'}).click();
    await page.getByText('Everything about it, as JSON').click();
    await fake.post(`customers/${customer.id}`, {email: 'ada@example.com'});
    await expect(page.getByText('ada@example.com', {exact: true})).toBeVisible();
    await expect(page.getByText('"email": "ada@example.com"')).toBeVisible(); // Still open.

    await page.getByRole('button', {name: 'Decline their card from now on'}).click();
    await page.getByRole('button', {name: 'A month (32 days)'}).click();
    await expect(page.getByRole('status').filter({hasText: '32 days have passed.'})).toContainText('invoice.payment_failed');
    await expect(page.getByRole('cell', {name: 'Past due'})).toBeVisible();
    expect(problems).toEqual([]);
});
