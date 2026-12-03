/**
 * The buyer in a real browser: buys in the store and pays on the checkout page of the payment service.
 *
 * One browser stays open for the whole run: the runner sends one JSON command per line on stdin and
 * reads one JSON result per line on stdout. The buyer logs in once and keeps the session and the cart.
 *
 * node tests/e2e/browser/buyer.js --store=<url> --login=<user> --password=<pwd> [--headed]
 *
 * Commands ({"command": "...", ...options}):
 *   checkout {checkout, product?, gateway, billing, screenshot}
 *       Adds the product to the cart (when given), fills the checkout form, selects the gateway and places
 *       the order. Ends on the checkout page of the payment service, or on the store when it is not accepted.
 *   pay {url, card?, expiration?, cvv?, amount?, cancel?, noReturn?, screenshot}
 *       Pays (or cancels with "No deseo continuar") and goes back to the store, where it reads the page.
 *   cart
 *       Items of the cart of the buyer, without leaving the current page.
 *   cartUpdate
 *       Sends a Store API cart update of the buyer, as another checkout tab would.
 *   checkoutRefresh
 *       Reads the checkout of the Store API, as the checkout page does when it is opened.
 *   reset
 *       Starts a new WooCommerce session (empty cart, no notices), the buyer stays logged in.
 */
const readline = require('readline');
const { chromium } = require('playwright');

const args = Object.fromEntries(process.argv.slice(2).map((arg) => {
    const [key, ...value] = arg.replace(/^--/, '').split('=');

    return [key, value.length ? value.join('=') : true];
}));

const storeUrl = String(args.store).replace(/\/$/, '');
const storeHost = new URL(storeUrl).host;

(async () => {
    // --headed shows the browser, slowed down so a person can follow each step.
    const browser = await chromium.launch({ headless: !args.headed, slowMo: args.headed ? 250 : 0 });
    const context = await browser.newContext({ locale: 'es-CO', viewport: { width: 1280, height: 900 } });
    const page = await context.newPage();
    let loggedIn = false;

    const lines = readline.createInterface({ input: process.stdin });

    for await (const line of lines) {
        if (!line.trim()) {
            continue;
        }

        const options = JSON.parse(line);
        const result = {};

        if (options.command === 'close') {
            break;
        }

        try {
            if (options.command === 'checkout') {
                if (!loggedIn) {
                    await login(page);
                    loggedIn = true;
                }

                Object.assign(result, await checkout(page, options));
            } else if (options.command === 'pay') {
                Object.assign(result, await pay(page, options));
            } else if (options.command === 'cartUpdate') {
                // A Store API cart update of the buyer (another checkout tab, a late request of the checkout block).
                result.status = await cartUpdate(context);
            } else if (options.command === 'checkoutRefresh') {
                // The checkout block reads the checkout (GET) when the checkout page is opened or reloaded.
                const cart = await context.request.get(`${storeUrl}/wp-json/wc/store/v1/cart`);
                const response = await context.request.get(`${storeUrl}/wp-json/wc/store/v1/checkout`, {
                    headers: { Nonce: cart.headers()['nonce'] || '' },
                });
                result.status = response.status();
            } else if (options.command === 'reset') {
                // A new WooCommerce session (cart and notices) for the next scenario, the buyer stays logged in.
                await context.clearCookies({ name: /^(wp_woocommerce_session_|woocommerce_)/ });
            } else if (options.command === 'cart') {
                Object.assign(result, await cart(context));
            } else {
                throw new Error(`Unknown command ${options.command}`);
            }
        } catch (error) {
            result.error = error.message;
        }

        result.finalUrl = page.url();

        if (options.screenshot) {
            result.screenshot = `${options.screenshot}.png`;
            await page.screenshot({ path: result.screenshot, fullPage: true }).catch(() => {});
        }

        process.stdout.write(JSON.stringify(result) + '\n');
    }

    await browser.close();
})().catch((error) => {
    process.stdout.write(JSON.stringify({ error: error.message }) + '\n');
    process.exit(1);
});

async function login(page) {
    await page.goto(`${storeUrl}/wp-login.php`, { waitUntil: 'domcontentloaded' });
    await page.fill('#user_login', String(args.login));
    await page.fill('#user_pass', String(args.password));
    await page.click('#wp-submit');
    await page.waitForURL((url) => !url.pathname.includes('wp-login'), { timeout: 30000 });
    await page.waitForLoadState('networkidle');
}

async function checkout(page, options) {
    if (options.product) {
        await page.goto(`${storeUrl}/?add-to-cart=${options.product}`, { waitUntil: 'domcontentloaded' });
    }

    await page.goto(options.checkout, { waitUntil: 'networkidle' });
    await page.waitForSelector('input[name="radio-control-wc-payment-method-options"]', { timeout: 30000 }).catch(() => {});

    const methods = await page.$$eval(
        'input[name="radio-control-wc-payment-method-options"]',
        (inputs) => inputs.map((input) => input.value)
    );

    if (!methods.includes(options.gateway)) {
        return { methods, error: `The gateway ${options.gateway} is not offered in the checkout` };
    }

    await fillBilling(page, options.billing);
    await page.locator('#radio-control-wc-payment-method-options-' + options.gateway).check();

    if (options.screenshot) {
        await page.screenshot({ path: `${options.screenshot}-form.png`, fullPage: true });
    }

    // The order placed by the checkout (Store API response) and whether the buyer went through the receipt page.
    let orderId = 0;
    let receiptPage = false;
    const watchCheckout = async (response) => {
        if (response.request().method() === 'POST' && /\/wc\/store\/v1\/checkout(\?|$)/.test(response.url())) {
            const body = await response.json().catch(() => ({}));
            orderId = Number(body.order_id) || orderId;
        }
    };
    const watchOrderPay = (frame) => {
        const match = frame.url().match(/order-pay\/(\d+)/);

        if (match) {
            orderId = Number(match[1]);
            receiptPage = true;
        }
    };
    page.on('response', watchCheckout);
    page.on('framenavigated', watchOrderPay);

    try {
        // A notice of a previous payment (a rejection) can still be on the checkout.
        await markNoticesSeen(page);
        await page.getByRole('button', { name: /Realizar el pedido|Place order/i }).click();

        const deadline = Date.now() + 60000;

        while (Date.now() < deadline) {
            if (new URL(page.url()).host !== storeHost) {
                await page.waitForLoadState('networkidle');

                return { methods, orderId, receiptPage, processUrl: page.url() };
            }

            const errors = await notices(page, '.wc-block-components-notice-banner.is-error, .woocommerce-error');

            if (errors.length) {
                return { methods, orderId, notices: errors };
            }

            await page.waitForTimeout(500);
        }
    } finally {
        page.off('response', watchCheckout);
        page.off('framenavigated', watchOrderPay);
    }

    throw new Error('Placing the order did not reach the payment service');
}

async function fillBilling(page, billing) {
    // A saved address is shown as a summary, the form opens with "Editar".
    if (!await page.locator('#billing-first_name').isVisible()) {
        await page.locator('.wc-block-components-address-card__edit').first().click().catch(() => {});
    }

    await page.fill('#email', billing.email);
    await selectIfVisible(page, '#billing-country', billing.country);
    await page.fill('#billing-first_name', billing.first_name);
    await page.fill('#billing-last_name', billing.last_name);
    await page.fill('#billing-address_1', billing.address_1);
    await page.fill('#billing-city', billing.city);
    await selectIfVisible(page, '#billing-state', billing.state);

    if (await page.locator('#billing-postcode').isVisible()) {
        await page.fill('#billing-postcode', billing.postcode);
    }

    await page.fill('#billing-phone', billing.phone);
}

async function selectIfVisible(page, selector, value) {
    if (value && await page.locator(selector).isVisible()) {
        await page.selectOption(selector, value);
    }
}

async function pay(page, options) {
    let storeRedirect = '';

    // Where the plugin sends the buyer when the payment service returns them to the store.
    const watchReturn = (response) => {
        const url = new URL(response.url());

        if (url.host === storeHost && url.searchParams.has('wc-api') && response.status() >= 300 && response.status() < 400) {
            storeRedirect = response.headers()['location'] || '';
        }
    };
    page.on('response', watchReturn);

    try {
        // The buyer is already on the checkout page of the session after placing the order.
        if (!page.url().startsWith(options.url)) {
            await page.goto(options.url, { waitUntil: 'networkidle' });
        }

        if (options.cancel) {
            await page.getByRole('button', { name: /No deseo continuar/i }).click();
        } else {
            if (options.amount) {
                const amount = page.locator('input[type=text]').first();
                await amount.fill(String(options.amount));
                await amount.press('Tab');
            }

            await page.getByRole('button', { name: /Tarjeta de Crédito/i }).click();
            await page.locator('#cardNumber').fill(String(options.card));
            await page.locator('#date').fill(String(options.expiration));
            await page.locator('#cvv').fill(String(options.cvv));
            await page.getByRole('button', { name: /^Pagar/ }).click();
        }

        if (options.noReturn) {
            // The buyer leaves the result on screen and never goes back to the store.
            await page.getByText(/Transacción/i).first().waitFor({ timeout: 60000 }).catch(() => {});

            return { storeRedirect };
        }

        await returnToStore(page);

        // The checkout block shows the notices a moment after the page loads.
        if (!await page.locator('.woocommerce-order').count()) {
            await page.waitForSelector(NOTICES, { timeout: 10000 }).catch(() => {});
        }

        return { storeRedirect, notices: await notices(page), orderPage: await orderPage(page) };
    } finally {
        page.off('response', watchReturn);
    }
}

/**
 * After the payment the service shows the result and offers to go back to the store.
 */
async function returnToStore(page) {
    const deadline = Date.now() + 90000;

    while (Date.now() < deadline) {
        if (new URL(page.url()).host === storeHost) {
            await page.waitForLoadState('networkidle');

            return;
        }

        const back = page.getByRole('button', { name: /(Regresar|Volver).*comercio/i })
            .or(page.getByRole('link', { name: /(Regresar|Volver).*comercio/i }));

        if (await back.first().isVisible().catch(() => false)) {
            await back.first().click();
        }

        // When the session can still be paid the service asks to confirm leaving it.
        const leave = page.getByRole('button', { name: /salir del proceso/i });

        if (await leave.first().isVisible().catch(() => false)) {
            await leave.first().click();
        }

        await page.waitForTimeout(1000);
    }

    throw new Error(`The buyer was not sent back to the store, last page: ${page.url()}`);
}

/**
 * Payment details the plugin shows on the order received page (woocommerce/checkout/thankyou.php).
 */
async function orderPage(page) {
    if (!await page.locator('.woocommerce-order').count()) {
        return null;
    }

    return page.evaluate(() => {
        const details = {};

        document.querySelectorAll('.woocommerce-order-overview li').forEach((item) => {
            const value = item.querySelector('strong');

            if (value) {
                const label = item.textContent.replace(value.textContent, '').trim().replace(/:$/, '');
                details[label] = value.textContent.trim();
            }
        });

        const notice = document.querySelector('.woocommerce-order .woocommerce-notice');

        return { notice: notice ? notice.textContent.replace(/\s+/g, ' ').trim() : '', details };
    });
}

const NOTICES = '.woocommerce-error, .woocommerce-message, .woocommerce-info, .wc-block-components-notice-banner';

async function notices(page, selector = NOTICES) {
    // The page can be navigating (placing the order, going back to the store): no notices yet.
    return page.$$eval(
        selector,
        (items) => items
            .filter((item) => !item.hasAttribute('data-e2e-seen'))
            .map((item) => item.textContent.replace(/\s+/g, ' ').trim())
            .filter(Boolean)
    ).catch(() => []);
}

/**
 * Marks the notices already on the page, so only the ones that appear after an action are read.
 */
async function cartUpdate(context) {
    const cart = await context.request.get(`${storeUrl}/wp-json/wc/store/v1/cart`);
    const response = await context.request.post(`${storeUrl}/wp-json/wc/store/v1/cart/update-customer`, {
        headers: { Nonce: cart.headers()['nonce'] || '' },
        data: {},
    });

    return response.status();
}

async function markNoticesSeen(page) {
    await page.$$eval(NOTICES, (items) => items.forEach((item) => item.setAttribute('data-e2e-seen', '1'))).catch(() => {});
}

/**
 * The cart is read with the cookies of the browser, without leaving the page the buyer is on.
 */
async function cart(context) {
    const response = await context.request.get(`${storeUrl}/wp-json/wc/store/v1/cart`);
    const data = await response.json();

    return { items: (data.items || []).map((item) => ({ id: item.id, quantity: item.quantity })) };
}
