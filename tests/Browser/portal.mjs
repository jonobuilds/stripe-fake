// Goes through one flow of Stripe's customer portal: node portal.mjs <address> '{"feedback":"It\'s too expensive"}'
// It chooses the reason, if one is given, and confirms. Adding a card is left out, because Stripe asks for a captcha there.
import { chromium } from '@playwright/test';

const [address, given] = process.argv.slice(2);
const { feedback } = JSON.parse(given);
const browser = await chromium.launch();
const page = await (await browser.newContext({ locale: 'en-GB', viewport: { width: 1200, height: 1400 } })).newPage();
page.setDefaultTimeout(20000);
let isBack = false;
page.on('request', (request) => {
    isBack ||= new URL(request.url()).host === 'example.com' && request.isNavigationRequest();
});

try {
    await page.goto(address);
    const confirm = page.getByRole('button', { name: /^(Cancel plan|Confirm|Pay and)/ }).last();
    await confirm.waitFor();
    if (feedback !== undefined) {
        await page.getByText(feedback).click({ force: true });
    }
    await page.waitForTimeout(1000);
    await confirm.click();
    for (let tries = 0; tries < 90 && !isBack; tries++) {
        await page.waitForTimeout(500);
    }
    if (!isBack) {
        console.log((await page.locator('body').innerText()).slice(0, 1500));
        process.exitCode = 1;
    }
} finally {
    await browser.close();
}
