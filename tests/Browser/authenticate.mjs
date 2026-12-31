// Clicks through Stripe's test page for bank authentication: node authenticate.mjs <address> complete|fail
import { chromium } from '@playwright/test';

const [address, answer] = process.argv.slice(2);
const browser = await chromium.launch();
try {
    const page = await browser.newPage();
    const isAlone = address.includes('/three_d_secure/challenge/'); // Without a payment there is no page to go back to.
    const isBack = page.waitForRequest((request) => (isAlone ? new URL(request.url()).pathname.startsWith('/3d_secure_2/notify') : new URL(request.url()).host === 'example.com'), { timeout: 40000 }).then((request) => (isAlone ? request.response() : null));
    await page.goto(address);
    const button = answer === 'fail' ? /^fail/i : /^complete/i;
    let isDone = false;
    for (let tries = 0; tries < 50 && !isDone; tries++) {
        for (const frame of page.frames().filter((frame) => new URL(frame.url(), address).host === 'testmode-acs.stripe.com')) {
            const found = frame.getByRole('button', { name: button });
            isDone = await found.click({ timeout: 2000 }).then(() => true, () => false);
        }
        await page.waitForTimeout(200);
    }
    await isBack;
} finally {
    await browser.close();
}
