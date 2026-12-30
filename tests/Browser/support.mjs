import {spawn} from 'node:child_process';
import {createServer} from 'node:http';
import {fileURLToPath} from 'node:url';
import {test as base} from '@playwright/test';
import {build} from 'esbuild';

export {expect} from '@playwright/test';

const root = fileURLToPath(new URL('../..', import.meta.url));

/** The form encoding that Stripe's API takes. */
const encoded = (params) => {
    const form = new URLSearchParams();
    const add = (name, value) => {
        if (value !== null && typeof value === 'object') {
            Object.entries(value).forEach(([inner, one]) => add(name ? `${name}[${inner}]` : inner, one));
        } else {
            form.append(name, value);
        }
    };
    add('', params);

    return form;
};

export const test = base.extend({
    /** A server of its own for each test, and what the server of the application would ask it. */
    fake: async ({}, use) => {
        const command = process.env.STRIPE_FAKE ? [process.env.STRIPE_FAKE] : ['php', `${root}/bin/stripe-fake`];
        const program = spawn(command[0], [...command.slice(1), '--port=0']);
        const address = await new Promise((resolve) => program.stdout.once('data', (text) => resolve(String(text).match(/http:\S+/)[0])));
        const send = async (method, path, body, type = 'application/x-www-form-urlencoded', account = null) => {
            const response = await fetch(address + path, {method, body, headers: {authorization: 'Bearer sk_test_shop', 'content-type': type, ...(account ? {'stripe-account': account} : {})}});
            const answer = await response.json();
            if (answer.error) {
                throw new Error(answer.error.message);
            }

            return answer;
        };
        await use({
            address,
            post: (path, params = {}, account = null) => send('POST', `/v1/${path}`, encoded(params), undefined, account),
            get: (path) => send('GET', `/v1/${path}`),
            call: (...steps) => send('POST', '/_fake', JSON.stringify(steps), 'application/json'),
        });
        const {problems} = await send('DELETE', '/_fake');
        program.kill();
        base.expect(problems, 'what the fake could not do').toEqual([]);
    },

    /** The application: one page that loads the script from the fake, and one with React that loads it as an application does by itself. */
    app: async ({fake, page}, use) => {
        const {outputFiles: [script]} = await build({entryPoints: [`${root}/tests/Browser/react.jsx`], bundle: true, write: false, jsx: 'automatic', define: {'process.env.NODE_ENV': '"development"'}});
        const pages = {
            '/': `<!DOCTYPE html><title>Shop</title><script src="${fake.address}/endive/stripe.js"></script><div id="one"></div><div id="two"></div><div id="three"></div>`,
            '/strict': `<!DOCTYPE html><title>Shop</title><script src="${fake.address}/v3/"></script><div id="one"></div>`,
            '/react': '<!DOCTYPE html><title>Shop</title><main></main><script src="/react.js"></script>',
            '/loaded': `<!DOCTYPE html><title>Shop</title><script src="${fake.address}/endive/stripe.js"></script><main></main><script src="/react.js"></script>`,
            '/thanks': '<!DOCTYPE html><title>Thanks</title><h1>Thank you</h1>',
        };
        const server = createServer((request, response) => {
            const {pathname} = new URL(request.url, 'http://localhost');
            response.setHeader('content-type', pathname === '/react.js' ? 'text/javascript; charset=utf-8' : 'text/html; charset=utf-8');
            if (pathname === '/strict') {
                response.setHeader('content-security-policy', `default-src 'self'; script-src ${fake.address}; connect-src ${fake.address}; frame-src 'self' ${fake.address}`);
            }
            response.end(pathname === '/react.js' ? script.text : pages[pathname] ?? '');
        });
        await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
        const problems = [];
        page.on('pageerror', (error) => problems.push(error.message));
        page.on('console', (message) => message.type() === 'error' && !message.text().includes('favicon') && problems.push(message.text()));
        await use({address: `http://127.0.0.1:${server.address().port}`, problems});
        server.close();
        server.closeAllConnections();
        base.expect(problems, 'what the browser complains about').toEqual([]);
    },
});

/** Lets the application, which asks for js.stripe.com, have the script of the fake. The guide shows the same. */
export const replaceStripe = (page, address) => page.route('https://js.stripe.com/**', async (route) => {
    const {pathname} = new URL(route.request().url());
    await route.fulfill({response: await route.fetch({url: address + pathname})});
});

export const paymentFields = (page) => page.frameLocator('iframe[title="Secure payment input frame"]');

export const fillInCard = async (fields, number) => {
    await fields.getByLabel('Card number').fill(number);
    await fields.getByLabel('Expiration date').fill('12 / 34');
    await fields.getByLabel('Security code').fill('123');
    if (await fields.getByLabel('ZIP code').isVisible()) {
        await fields.getByLabel('ZIP code').fill('12345');
    }
};

export const bank = (page) => page.frameLocator('body > div > iframe[name^="__privateStripeFrame"]').frameLocator('#challengeFrame');
