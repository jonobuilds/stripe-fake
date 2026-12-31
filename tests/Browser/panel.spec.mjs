import {createServer} from 'node:http';
import {expect, test} from './support.mjs';

test.use({viewport: {width: 1280, height: 900}}); // Wide enough for a list and what is opened beside it.

test('follows a customer and the webhooks of an application that has an error', async ({page, fake}) => {
    const problems = [];
    page.on('pageerror', (error) => problems.push(error.message));
    page.on('console', (message) => message.type() === 'error' && !message.text().includes('favicon') && problems.push(message.text()));
    let isMended = false;
    const app = createServer((request, response) => {
        let body = '';
        request.on('data', (part) => (body += part));
        request.on('end', () => {
            const isWrong = !isMended && JSON.parse(body).type === 'invoice.payment_failed';
            response.writeHead(isWrong ? 500 : 200).end(isWrong ? 'No plan here' : 'ok');
        });
    });
    await new Promise((resolve) => app.listen(0, '127.0.0.1', resolve));

    await page.goto(fake.address);
    await page.getByLabel('Where does your app take webhooks?').fill(`http://127.0.0.1:${app.address().port}/hook`);
    await page.getByRole('button', {name: 'Save'}).click();
    await expect(page.getByRole('status').filter({hasText: 'Webhooks go to'})).toBeVisible();

    const customer = await fake.post('customers', {name: 'Ada', payment_method: 'pm_card_visa', invoice_settings: {default_payment_method: 'pm_card_visa'}});
    await expect(page.getByText('Ada is a new customer')).toBeVisible(); // The page opened by itself.
    const price = await fake.post('prices', {currency: 'gbp', unit_amount: 1000, recurring: {interval: 'month'}, product_data: {name: 'Pro'}});
    await fake.post('subscriptions', {customer: customer.id, items: [{price: price.id}]});

    await page.getByRole('link', {name: /^Customers/}).click();
    await expect(page.getByRole('heading', {name: 'Customer timeline'})).toBeVisible();
    await page.getByRole('button', {name: 'It is declined'}).click();
    await expect(page.getByText('The renewal of Ada for £10.00 was declined', {exact: true})).toBeVisible();
    await expect(page.getByText('Failed, 500')).toBeVisible();

    await page.getByRole('link', {name: 'invoice.payment_failed'}).click();
    await expect(page.getByRole('heading', {name: 'invoice.payment_failed'})).toBeFocused();
    await expect(page.getByText('No plan here')).toBeVisible();
    await page.getByText(/^Show all \d+ lines$/).click();
    await expect(page.getByText('"type": "invoice.payment_failed"')).toBeVisible();
    isMended = true;
    await page.getByRole('button', {name: 'Send again', exact: true}).click();
    await expect(page.getByText('OK, sent 2×')).toBeVisible();
    await expect(page.getByText('"type": "invoice.payment_failed"')).toBeVisible(); // Still open.

    await page.goBack();
    await expect(page.getByRole('heading', {name: 'Make something happen'})).toBeVisible();
    await page.getByRole('combobox', {name: 'The next payment in your app'}).selectOption('Customer must approve it');
    await expect(page.getByRole('status').filter({hasText: 'Now pay in your app'})).toBeVisible();
    const payment = await fake.post('payment_intents', {amount: 500, currency: 'gbp', customer: customer.id, payment_method: 'pm_card_visa', confirm: true, return_url: 'https://shop.example'});
    expect(payment.status).toBe('requires_action');
    await page.getByRole('button', {name: 'They approve'}).click();
    await expect(page.getByText('Ada paid £5.00')).toBeVisible();

    await page.getByRole('link', {name: /^Requests/}).click();
    await page.getByRole('link', {name: 'POST /v1/payment_intents'}).click();
    await expect(page.getByText('return_url: https://shop.example')).toBeVisible();
    expect(problems).toEqual([]);
    app.closeAllConnections();
    app.close();
});
