// Pays, or does not, on the test pages of Klarna and Pay by Bank: node approve.mjs <address> approve|refuse
import { chromium } from '@playwright/test';

const [address, answer] = process.argv.slice(2);
const isApproved = answer !== 'refuse';
const browser = await chromium.launch();
const context = await browser.newContext({ locale: 'en-GB' });
const page = await context.newPage();
page.setDefaultTimeout(20000);
const isBack = page.waitForRequest((request) => new URL(request.url()).host === 'example.com', { timeout: 45000 });
isBack.catch(() => {});

/** Clicks what has this name, in whichever frame. */
const click = async (name, exact = false) => {
    for (let tries = 0; tries < 60; tries++) {
        for (const frame of page.frames()) {
            const found = frame.getByText(name, { exact }).filter({ visible: true }).first();
            if (await found.count().catch(() => 0) && await found.click({ timeout: 2000 }).then(() => true, () => false)) {
                return;
            }
        }
        await page.waitForTimeout(250);
    }
    throw new Error(`Nothing to click for ${name}`);
};

const klarna = async () => {
    await page.getByLabel('Mobile number').first().fill('+447755564318');
    await page.getByRole('button', { name: 'Continue' }).click();
    const code = page.locator('#otp_field');
    await code.click();
    await code.pressSequentially('123456', { delay: 100 });
    if (!isApproved) {
        await page.locator('#offers-selector-continue-button').click();
        await page.locator('#buy_button').waitFor();
        await page.waitForTimeout(1000); // The button is there before it listens.
        await page.getByRole('button', { name: 'Close' }).last().click();
        await click('Back to store');
        const reason = page.locator('button[data-fs-rating-value=other]');
        if (await Promise.race([isBack.then(() => false), reason.waitFor({ timeout: 0 }).then(() => true)])) { // It asks why for a payment only.
            await reason.click();
            await page.locator('#feedback-form-submit').click();
        }

        return;
    }
    await page.locator('#offers-selector-continue-button').waitFor();
    const isSaving = await page.getByText('For all future payments').count() > 0;
    if (!isSaving) {
        await click('Pay in 3', true); // It offers what the customer chose last time.
    }
    await page.locator('#offers-selector-continue-button').click();
    if (!isSaving) {
        await page.locator('#mandatory_terms-checkbox').check({ force: true });
    }
    await page.locator('#buy_button').click();
};
const bank = async () => {
    for (let tries = 0; tries < 5 && !await page.getByText('Continue on Web').count(); tries++) { // The list is there before it listens.
        await click('Monzo', true);
        await page.waitForTimeout(1000);
        await page.getByText('Continue', { exact: true }).first().click({ timeout: 3000 }).catch(() => {});
        await page.getByText('Continue on Web').waitFor({ timeout: 6000 }).catch(() => {});
    }
    await click('Continue on Web');
    await page.waitForURL('https://payments.stripe.com/**');
    await click(isApproved ? /^authorize/i : /^fail/i);
};

try {
    await page.goto(address);
    await (new URL(page.url()).host.endsWith('klarna.com') ? klarna() : bank());
    await Promise.race([isBack, page.waitForTimeout(15000)]); // Pay by Bank does not always go back.
} finally {
    await browser.close();
}
