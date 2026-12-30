// Pays on Stripe's page of Checkout, one card after the other: node pay.mjs <address> '[["4000002760003184","fail"],["4242424242424242",null]]'
// The second value is what the customer answers when their bank asks. It prints what the page says after each card.
import { chromium } from '@playwright/test';

const [address, cards] = process.argv.slice(2);
const browser = await chromium.launch();
const page = await (await browser.newContext({ locale: 'en-GB', viewport: { width: 1200, height: 1400 } })).newPage();
page.setDefaultTimeout(20000);
let isBack = false;
page.on('request', (request) => {
    isBack ||= new URL(request.url()).host === 'example.com';
});

/** What fits in whichever frame. A Checkout Session and a payment link name their fields differently. */
const find = async (selector) => {
    for (const frame of page.frames()) {
        const found = frame.locator(selector).filter({ visible: true }).first();
        if (await found.count().catch(() => 0)) {
            return found;
        }
    }

    return null;
};
const fill = async (selector, value) => {
    const field = await find(selector);
    if (field !== null && await field.isEditable()) {
        await field.fill(value);
    }
};
/** Clicks an answer on the page of the bank, which is in a frame in a frame. */
const answerBank = async (name) => {
    for (const frame of page.frames()) {
        const button = frame.getByRole('button', { name });
        if (await button.count().catch(() => 0) && await button.first().click({ timeout: 2000 }).then(() => true, () => false)) {
            await page.waitForTimeout(1500); // The button is there before it listens.

            return await button.count().catch(() => 0) === 0;
        }
    }

    return false;
};

try {
    await page.goto(address);
    for (let tries = 0; tries < 60 && await find('#cardNumber, [name=number]') === null; tries++) {
        await page.waitForTimeout(500);
    }
    for (const [number, answer] of JSON.parse(cards)) {
        await fill('[name=email]', 'sam@example.com');
        await fill('#cardNumber, [name=number]', number);
        await fill('#cardExpiry, [name=expiry]', '12 / 34');
        await fill('#cardCvc, [name=cvc]', '123');
        await fill('#billingName, [name=name]', 'Sam');
        await (await find('#billingCountry, [name=country]'))?.selectOption('IE'); // Where it asks for no postal code.
        const saves = page.frames().map((frame) => frame.locator('#enableStripePass:checked, [name=linkOptIn]:checked'));
        for (const box of saves) {
            await box.evaluateAll((boxes) => boxes.forEach((one) => one.click())).catch(() => {});
        }
        await (await find('[data-testid=hosted-payment-submit-button], [data-testid=payment-form-submit-button]')).click();
        const said = () => find('.ConfirmPaymentButton-Error, .FieldError, .p-FieldError, [role=alert]:not(:empty)');
        await page.waitForTimeout(1500); // Until what it said before is gone.
        let hasAnswered = answer === null;
        for (let tries = 0; tries < 120 && !isBack && !(hasAnswered && await said() !== null); tries++) {
            hasAnswered ||= await answerBank(answer === 'fail' ? /^fail/i : /^complete/i);
            await page.waitForTimeout(500);
        }
        if (isBack) {
            break;
        }
        await page.waitForTimeout(3000); // What it said before can still be there.
        console.log(await (await said())?.innerText());
    }
} finally {
    await browser.close();
}
if (!isBack) {
    process.exitCode = JSON.parse(cards).at(-1)[1] === 'fail' ? 0 : 1;
}
