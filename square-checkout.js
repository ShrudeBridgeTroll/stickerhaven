/* ==========================================
   STICKERHAVEN SQUARE CHECKOUT V2
   Sandbox + Production + USPS + Sales Tax
   ========================================== */

(() => {

    'use strict';

    // ======================================
    // PUBLIC LAUNCH CONTROL
    // ======================================

    const PUBLIC_CHECKOUT_ENABLED = true;

    const params = new URLSearchParams(
        location.search
    );

    const sandbox =
        params.get('square_test') === '1';

    const adminTest =
        !sandbox &&
        params.get('live_test') === '1';

    const production = !sandbox;

    if (
        !sandbox &&
        !adminTest &&
        !PUBLIC_CHECKOUT_ENABLED
    ) return;

    const pay = document.getElementById(
        'square-checkout'
    );

    const feedback = document.getElementById(
        'cart-feedback'
    );

    if (!pay || !feedback) return;

    const endpoint = sandbox

        ? '/api/create-checkout.php'

        : '/api/create-live-checkout.php';

    const CART_KEY = 'stickerhaven_cart_v1';

    let csrf = null;

    let authorized = !adminTest;

    let busy = false;

    let quoteKey = null;

    let snapshot = null;

    let shippingSnapshot = null;

    let shippingOptions = [];

    let revision = 0;

    // ======================================
    // FORMAT MONEY
    // ======================================

    const money = cents =>

        (cents / 100).toLocaleString(

            'en-US',

            {
                style: 'currency',
                currency: 'USD'
            }
        );

    // ======================================
    // BUILD CHECKOUT INTERFACE
    // ======================================

    const panel = document.createElement(
        'section'
    );

    panel.className = 'sh-tax-panel';

    const modeLabel = sandbox

        ? 'SANDBOX · Fictional customer details only'

        : adminTest

            ? 'STUDIO · Production payment test'

            : 'SECURE CHECKOUT';

    panel.innerHTML = `

        <p class="sh-tax-kicker">
            ${modeLabel}
        </p>

        <h3>Delivery & Payment</h3>

        <div class="sh-customer">

            <label>
                Full name

                <input
                    id="sh-customer-name"
                    autocomplete="name"
                    maxlength="120"
                    required
                >
            </label>

            <label>
                Email address

                <input
                    id="sh-customer-email"
                    type="email"
                    autocomplete="email"
                    maxlength="254"
                    required
                >
            </label>

            <p>
                Your order confirmation will be
                sent to this email address.
            </p>

        </div>

        <label>

            Delivery method

            <select id="square-fulfillment">

                <option value="shipping">
                    Ship my order
                </option>

                <option value="pickup">
                    Local pickup — FREE
                </option>

            </select>

        </label>

        <div class="sh-address">

            <label>

                Street address

                <input
                    name="street"
                    autocomplete="shipping address-line1"
                    maxlength="120"
                    required
                >

            </label>

            <label>

                Apartment / unit (optional)

                <input
                    name="unit"
                    autocomplete="shipping address-line2"
                    maxlength="120"
                >

            </label>

            <label>

                City

                <input
                    name="city"
                    autocomplete="shipping address-level2"
                    maxlength="120"
                    required
                >

            </label>

            <div class="sh-address-grid">

                <label>

                    State

                    <select
                        name="state"
                        autocomplete="shipping address-level1"
                        required
                    >

                        <option value="">
                            Select
                        </option>

                    </select>

                </label>

                <label>

                    ZIP code

                    <input
                        name="zip"
                        autocomplete="shipping postal-code"
                        inputmode="numeric"
                        maxlength="10"
                        required
                        pattern="[0-9]{5}(-[0-9]{4})?"
                    >

                </label>

            </div>

        </div>

        <div class="sh-shipping-section" hidden>

            <button
                type="button"
                class="sh-shipping-button sh-quote-button"
            >
                Find shipping options
            </button>

            <div
                class="sh-shipping-options"
                aria-live="polite"
            ></div>

        </div>

        <button
            type="button"
            class="sh-quote-button sh-total-button"
        >
            Calculate order total
        </button>

        <div
            class="sh-quote-summary"
            aria-live="polite"
            hidden
        ></div>

    `;

    pay.before(panel);

    // ======================================
    // ELEMENT REFERENCES
    // ======================================

    const customerName = panel.querySelector(
        '#sh-customer-name'
    );

    const customerEmail = panel.querySelector(
        '#sh-customer-email'
    );

    const method = panel.querySelector(
        '#square-fulfillment'
    );

    const addr = panel.querySelector(
        '.sh-address'
    );

    const fields = [

        ...addr.querySelectorAll('input,select')
    ];

    const shippingSection = panel.querySelector(
        '.sh-shipping-section'
    );

    const shippingButton = panel.querySelector(
        '.sh-shipping-button'
    );

    const shippingContainer = panel.querySelector(
        '.sh-shipping-options'
    );

    const quoteButton = panel.querySelector(
        '.sh-total-button'
    );

    const summary = panel.querySelector(
        '.sh-quote-summary'
    );

    if (sandbox) {

        method.options[0].textContent =
            'Shipping — $4.99 Sandbox rate';

        method.options[1].textContent =
            'Local pickup — FREE (test)';
    }

    // ======================================
    // UNITED STATES
    // ======================================

    const states = (

        'AL AK AZ AR CA CO CT DE DC FL GA HI ' +

        'ID IL IN IA KS KY LA ME MD MA MI MN ' +

        'MS MO MT NE NV NH NJ NM NY NC ND OH ' +

        'OK OR PA RI SC SD TN TX UT VT VA WA ' +

        'WV WI WY'

    ).split(' ').sort();

    const stateSelect = addr.querySelector(
        '[name=state]'
    );

    for (const state of states) {

        stateSelect.add(

            new Option(state, state)
        );
    }

    // ======================================
    // READ CURRENT CART
    // ======================================

    function readCart() {

        let cart;

        try {

            cart = JSON.parse(

                localStorage.getItem(CART_KEY)
                    || '[]'
            );

        } catch {

            throw new Error(
                'Unable to read your shopping cart.'
            );
        }

        if (
            !Array.isArray(cart) ||
            !cart.length
        ) {

            throw new Error(
                'Add stickers to your cart first.'
            );
        }

        return cart.map(item => ({

            id: item.id,

            qty: item.qty
        }));
    }

    // ======================================
    // SELECTED SHIPPING SERVICE
    // ======================================

    function selectedShipping() {

        if (method.value === 'pickup') {

            return 'local_pickup';
        }

        const selected =

            shippingContainer.querySelector(
                'input[name="sh-shipping-service"]:checked'
            );

        return selected?.value || '';
    }

    // ======================================
    // BUILD CUSTOMER REQUEST
    // ======================================

    function current() {

        const shipping =
            method.value === 'shipping';

        const address = shipping

            ? {

                name: customerName.value.trim(),

                ...Object.fromEntries(

                    fields.map(field => [

                        field.name,

                        field.value.trim()
                    ])
                )
            }

            : null;

        const data = {

            fulfillment: method.value,

            items: readCart(),

            address,

            customerName:
                customerName.value.trim(),

            customerEmail:
                customerEmail.value.trim()
        };

        if (production) {

            data.shippingService =
                selectedShipping();
        }

        return data;
    }

    // Exclude the shipping service itself
    // when checking whether available
    // shipping options are still current.

    function shippingContext() {

        const data = current();

        return JSON.stringify({

            items: data.items,

            fulfillment: data.fulfillment,

            address: data.address
        });
    }

    // ======================================
    // BUTTON STATE
    // ======================================

    function refreshButtons() {

        shippingButton.disabled =
            busy || !authorized;

        quoteButton.disabled =
            busy || !authorized;

        pay.disabled =

            busy ||

            !authorized ||

            !quoteKey;

        pay.textContent = sandbox

            ? 'Continue to Square (test)'

            : adminTest

                ? 'Continue to Square (REAL PAYMENT)'

                : 'Continue to secure payment';
    }

    // ======================================
    // INVALIDATE OLD TOTAL
    // ======================================

    function invalidateQuote() {

        revision++;

        quoteKey = null;

        snapshot = null;

        summary.hidden = true;

        summary.replaceChildren();

        refreshButtons();
    }

    function invalidateShipping() {

        shippingSnapshot = null;

        shippingOptions = [];

        shippingContainer.replaceChildren();

        invalidateQuote();
    }

    // ======================================
    // DELIVERY METHOD CHANGED
    // ======================================

    function updateMethod() {

        const shipping =
            method.value === 'shipping';

        addr.hidden = !shipping;

        fields.forEach(field => {

            field.disabled = !shipping;
        });

        shippingSection.hidden =

            !production || !shipping;

        invalidateShipping();

        feedback.textContent = shipping

            ? production

                ? 'Enter your address to find shipping options.'

                : 'Calculate your Sandbox order total.'

            : 'Calculate your local pickup total.';
    }

    method.addEventListener(
        'change',
        updateMethod
    );

    addr.addEventListener(
        'input',
        invalidateShipping
    );

    addr.addEventListener(
        'change',
        invalidateShipping
    );

    customerName.addEventListener(
        'input',
        invalidateShipping
    );

    customerEmail.addEventListener(
        'input',
        invalidateQuote
    );

    document.addEventListener(

        'stickerhaven:cart-changed',

        invalidateShipping
    );

    window.addEventListener(

        'storage',

        event => {

            if (event.key === CART_KEY) {

                invalidateShipping();
            }
        }
    );

    // ======================================
    // VALIDATE CUSTOMER INFORMATION
    // ======================================

    function validateFields(
        requireContact = false
    ) {

        if (!customerName.reportValidity()) {

            return false;
        }

        if (
            requireContact &&
            !customerEmail.reportValidity()
        ) {

            return false;
        }

        if (
            customerEmail.value !== '' &&
            !customerEmail.reportValidity()
        ) {

            return false;
        }

        if (method.value === 'shipping') {

            for (const field of fields) {

                if (!field.reportValidity()) {

                    return false;
                }
            }
        }

        return true;
    }

    // ======================================
    // SECURE CHECKOUT API REQUEST
    // ======================================

    async function request(data) {

        if (!authorized) {

            throw new Error(
                'Studio authorization required.'
            );
        }

        const headers = {

            'Content-Type': 'application/json'
        };

        if (adminTest) {

            headers['X-CSRF-Token'] = csrf;
        }

        const response = await fetch(

            endpoint,

            {

                method: 'POST',

                credentials: 'same-origin',

                cache: 'no-store',

                headers,

                body: JSON.stringify(data)
            }
        );

        let result;

        try {

            result = await response.json();

        } catch {

            throw new Error(

                'Checkout returned an invalid response.'
            );
        }

        if (!response.ok || !result.ok) {

            throw new Error(

                result.error ||
                'Checkout is temporarily unavailable.'
            );
        }

        return result;
    }

    // ======================================
    // DISPLAY SHIPPING OPTIONS
    // ======================================

    function renderShippingOptions(options) {

        shippingContainer.replaceChildren();

        for (const option of options) {

            const label =
                document.createElement('label');

            label.className = 'sh-shipping-option';

            const radio =
                document.createElement('input');

            radio.type = 'radio';

            radio.name = 'sh-shipping-service';

            radio.value = option.id;

            const description =
                document.createElement('span');

            const name =
                document.createElement('strong');

            name.textContent =

                `${option.name} — ${money(
                    option.shippingCents
                )}`;

            const details =
                document.createElement('small');

            details.textContent = option.tracked

                ? 'USPS tracking included'

                : 'No shipment tracking';

            description.append(

                name,

                document.createElement('br'),

                details
            );

            radio.addEventListener(

                'change',

                () => {

                    invalidateQuote();

                    feedback.textContent =

                        'Delivery selected. Calculate your order total.';
                }
            );

            label.append(radio, description);

            shippingContainer.append(label);
        }

        const first =

            shippingContainer.querySelector(
                'input[type="radio"]'
            );

        if (first) first.checked = true;
    }

    // ======================================
    // REQUEST LIVE SHIPPING OPTIONS
    // ======================================

    shippingButton.addEventListener(

        'click',

        async () => {

            if (
                busy ||
                !authorized ||
                !production
            ) return;

            if (!validateFields()) return;

            invalidateShipping();

            busy = true;

            refreshButtons();

            feedback.textContent =

                'Finding available shipping options...';

            try {

                const key = shippingContext();

                const requestRevision = revision;

                const result = await request({

                    ...current(),

                    action: 'shipping_options'
                });

                if (
                    revision !== requestRevision ||
                    shippingContext() !== key
                ) {

                    throw new Error(

                        'Cart or address changed. Find shipping again.'
                    );
                }

                if (
                    !Array.isArray(
                        result.shippingOptions
                    ) ||

                    !result.shippingOptions.length
                ) {

                    throw new Error(

                        'No delivery options are available.'
                    );
                }

                shippingOptions =
                    result.shippingOptions;

                shippingSnapshot = key;

                renderShippingOptions(
                    shippingOptions
                );

                feedback.textContent =

                    'Select your preferred shipping method.';

            } catch (error) {

                invalidateShipping();

                feedback.textContent =
                    error.message;

            } finally {

                busy = false;

                refreshButtons();
            }
        }
    );

    // ======================================
    // DISPLAY VERIFIED ORDER TOTAL
    // ======================================

    function renderQuote(quote) {

        summary.replaceChildren();

        const rows = [

            [
                'Merchandise',
                money(quote.subtotalCents)
            ],

            [
                'Shipping',
                money(quote.shippingCents)
            ],

            [
                `Sales tax (${quote.taxRatePercent}%)`,
                money(quote.taxCents)
            ],

            [
                'Total',
                money(quote.totalCents)
            ]
        ];

        for (const [label, value] of rows) {

            const row =
                document.createElement('div');

            const left =
                document.createElement('span');

            const right =
                document.createElement('strong');

            left.textContent = label;

            right.textContent = value;

            row.append(left, right);

            if (label === 'Total') {

                row.className = 'sh-final-total';
            }

            summary.append(row);
        }

        summary.hidden = false;
    }

    // ======================================
    // CALCULATE SHIPPING + TAX + TOTAL
    // ======================================

    quoteButton.addEventListener(

        'click',

        async () => {

            if (busy || !authorized) return;

            if (!validateFields()) return;

            invalidateQuote();

            if (
                production &&
                method.value === 'shipping'
            ) {

                try {

                    if (
                        !selectedShipping() ||

                        shippingSnapshot !==
                            shippingContext()
                    ) {

                        throw new Error(

                            'Find and select your shipping method first.'
                        );
                    }

                } catch (error) {

                    feedback.textContent =
                        error.message;

                    return;
                }
            }

            busy = true;

            refreshButtons();

            feedback.textContent =

                'Calculating your order total...';

            try {

                const data = current();

                const key = JSON.stringify(data);

                const requestRevision = revision;

                const result = await request({

                    ...data,

                    action: 'quote'
                });

                if (
                    revision !== requestRevision ||
                    JSON.stringify(current()) !== key
                ) {

                    throw new Error(

                        'Order changed. Calculate again.'
                    );
                }

                const quote = result.quote;

                if (
                    !quote ||
                    !result.quoteKey ||
                    !Number.isInteger(
                        quote.subtotalCents
                    ) ||
                    !Number.isInteger(
                        quote.shippingCents
                    ) ||
                    !Number.isInteger(
                        quote.taxCents
                    ) ||
                    !Number.isInteger(
                        quote.totalCents
                    ) ||
                    quote.subtotalCents < 0 ||
                    quote.shippingCents < 0 ||
                    quote.taxCents < 0 ||
                    quote.totalCents !==

                        quote.subtotalCents +

                        quote.shippingCents +

                        quote.taxCents
                ) {

                    throw new Error(
                        'Invalid order total.'
                    );
                }

                if (
                    production &&
                    quote.shippingService !==
                        data.shippingService
                ) {

                    throw new Error(
                        'Shipping selection changed.'
                    );
                }

                quoteKey = result.quoteKey;

                snapshot = key;

                renderQuote(quote);

                feedback.textContent = sandbox

                    ? 'Sandbox quote ready.'

                    : 'Your order total is ready.';

            } catch (error) {

                invalidateQuote();

                feedback.textContent =
                    error.message;

            } finally {

                busy = false;

                refreshButtons();
            }
        }
    );

    // ======================================
    // CONTINUE TO SQUARE
    // ======================================

    pay.addEventListener(

        'click',

        async event => {

            event.preventDefault();

            event.stopImmediatePropagation();

            if (
                busy ||
                !authorized ||
                !quoteKey
            ) return;

            if (!validateFields(true)) return;

            if (adminTest) {

                const approved = window.confirm(

                    'This is a REAL Square production checkout. ' +

                    'A payment completed here will charge real money. ' +

                    'Continue?'
                );

                if (!approved) return;
            }

            busy = true;

            refreshButtons();

            feedback.textContent =

                'Preparing secure Square checkout...';

            try {

                const data = current();

                const key = JSON.stringify(data);

                const approvedQuote = quoteKey;

                const requestRevision = revision;

                if (key !== snapshot) {

                    throw new Error(

                        'Order changed. Calculate again.'
                    );
                }

                const result = await request({

                    ...data,

                    action: 'checkout',

                    quoteKey: approvedQuote
                });

                if (
                    revision !== requestRevision ||
                    JSON.stringify(current()) !== key
                ) {

                    throw new Error(

                        'Order changed. Calculate again.'
                    );
                }

                const url = new URL(
                    result.checkoutUrl
                );

                const expectedHost = sandbox

                    ? 'sandbox.square.link'

                    : 'square.link';

                if (

                    url.protocol !== 'https:' ||

                    url.hostname !== expectedHost ||

                    url.username !== '' ||

                    url.password !== '' ||

                    url.port !== ''

                ) {

                    throw new Error(

                        'Unexpected Square checkout address.'
                    );
                }

                window.location.assign(url.href);

            } catch (error) {

                invalidateShipping();

                feedback.textContent =
                    error.message;

                busy = false;

                refreshButtons();
            }
        },

        true
    );

    // ======================================
    // PRIVATE STUDIO AUTHORIZATION
    // ======================================

    async function initialize() {

        updateMethod();

        if (!adminTest) {

            refreshButtons();

            return;
        }

        feedback.textContent =

            'Verifying Studio authorization...';

        try {

            const response = await fetch(

                '/api/admin.php?action=session',

                {

                    credentials: 'same-origin',

                    cache: 'no-store'
                }
            );

            const session = await response.json();

            if (
                !response.ok ||
                !session.ok ||
                typeof session.csrf !== 'string' ||
                !session.csrf
            ) {

                throw new Error(

                    'Sign in to Studio before testing production checkout.'
                );
            }

            csrf = session.csrf;

            authorized = true;

            feedback.textContent =

                'Studio authorized. Production testing enabled.';

        } catch (error) {

            authorized = false;

            feedback.textContent =
                error.message;

        } finally {

            refreshButtons();
        }
    }

    initialize();

})();