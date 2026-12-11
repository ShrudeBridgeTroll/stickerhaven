
/*
 * StickerHaven Shopping Cart — Phase 1
 * Payment integration will be connected to Square later.
 */
(() => {
  "use strict";

  const STORAGE_KEY = "stickerhaven_cart_v1";
  const $ = id => document.getElementById(id);

  const drawer = $("cart-drawer");
  const backdrop = $("cart-backdrop");
  const count = $("cart-count");

  const currency = cents =>
    (cents / 100).toLocaleString("en-US", {
      style: "currency",
      currency: "USD"
    });

  let products = new Map();
  let lastFocus = null;
  let lastOverflow = "";
  let cart = [];

  // Restore saved cart items.
  try {
    const saved = JSON.parse(
      localStorage.getItem(STORAGE_KEY) || "[]"
    );

    if (Array.isArray(saved)) {
      cart = saved.filter(item =>
        /^PR-[A-F0-9]{12}$/.test(item.id) &&
        Number.isInteger(item.qty) &&
        item.qty > 0 &&
        item.qty <= 500
      ).slice(0, 100);
    }
  } catch {
    cart = [];
  }

  function save() {
    try {
      localStorage.setItem(
        STORAGE_KEY,
        JSON.stringify(cart)
      );
    } catch {}

    updateCounter();
  }

  function updateCounter() {
    count.textContent = String(
      cart.reduce((total, item) => total + item.qty, 0)
    );
  }

  function clamp(product, quantity) {
    return Math.max(
      1,
      Math.min(
        quantity,
        product.stock === null ? 500 : Number(product.stock)
      )
    );
  }

  function productValid(product) {
    return product &&
      product.stock !== 0 &&
      Number.isSafeInteger(Number(product.priceCents)) &&
      Number(product.priceCents) > 0;
  }

  // Retrieve current products and prices from SiteGround.
  async function refreshCatalog() {
    const response = await fetch("api/products.php", {
      cache: "no-store"
    });

    const data = await response.json();

    if (
      !response.ok ||
      !data.ok ||
      !Array.isArray(data.products)
    ) {
      throw new Error("Could not refresh products.");
    }

    products = new Map(
      data.products.map(product => [
        product.id,
        product
      ])
    );

    // Remove unavailable products and respect stock levels.
    cart = cart
      .filter(item =>
        productValid(products.get(item.id))
      )
      .map(item => ({
        id: item.id,
        qty: clamp(products.get(item.id), item.qty)
      }));

    save();
    render();
  }

  function open() {
    lastFocus = document.activeElement;
    lastOverflow = document.body.style.overflow;

    drawer.hidden = false;
    backdrop.hidden = false;
    document.body.style.overflow = "hidden";

    $("cart-close").focus();

    refreshCatalog().catch(error => {
      $("cart-feedback").textContent =
        error.message + " Please try again.";
    });
  }

  function close() {
    drawer.hidden = true;
    backdrop.hidden = true;
    document.body.style.overflow = lastOverflow;

    if (lastFocus && lastFocus.isConnected) {
      lastFocus.focus();
    }
  }

  function add(product) {
    if (!productValid(product)) return;

    const item = cart.find(row =>
      row.id === product.id
    );

    if (item) {
      if (
        product.stock !== null &&
        item.qty >= product.stock
      ) {
        open();
        return;
      }

      item.qty = clamp(product, item.qty + 1);
    } else {
      cart.push({
        id: product.id,
        qty: 1
      });
    }

    products.set(product.id, product);

    save();
    render();
    open();
  }

  function change(id, delta) {
    const product = products.get(id);
    const item = cart.find(row => row.id === id);

    if (!product || !item) return;

    if (item.qty + delta <= 0) {
      cart = cart.filter(row => row.id !== id);
    } else {
      item.qty = clamp(product, item.qty + delta);
    }

    save();
    render();
  }

  function remove(id) {
    cart = cart.filter(item => item.id !== id);
    save();
    render();
  }

  function render() {
    const target = $("cart-lines");
    target.replaceChildren();

    if (!cart.length) {
      const empty = document.createElement("p");
      empty.className = "cart-empty";
      empty.textContent =
        "Your cart is empty. Browse Lindsey's shop " +
        "and add a few favorites!";

      target.append(empty);
    }

    let subtotal = 0;

    for (const item of cart) {
      const product = products.get(item.id);
      if (!productValid(product)) continue;

      subtotal += product.priceCents * item.qty;

      const line = document.createElement("section");
      line.className = "cart-line";

      const image = document.createElement("img");
      image.src = product.imageUrl;
      image.alt = product.title + " sticker";
      image.loading = "lazy";

      const details = document.createElement("div");

      const title = document.createElement("h3");
      title.textContent = product.title;

      const price = document.createElement("p");
      price.className = "cart-line-price";
      price.textContent =
        currency(product.priceCents) + " each";

      const controls = document.createElement("div");
      controls.className = "cart-line-controls";

      const minus = document.createElement("button");
      minus.type = "button";
      minus.textContent = "-";
      minus.setAttribute(
        "aria-label",
        "Remove one " + product.title
      );
      minus.onclick = () => change(product.id, -1);

      const quantity = document.createElement("strong");
      quantity.textContent = item.qty;

      const plus = document.createElement("button");
      plus.type = "button";
      plus.textContent = "+";
      plus.disabled =
        product.stock !== null &&
        item.qty >= product.stock;
      plus.setAttribute(
        "aria-label",
        "Add one " + product.title
      );
      plus.onclick = () => change(product.id, 1);

      const removeButton = document.createElement("button");
      removeButton.type = "button";
      removeButton.className = "cart-remove";
      removeButton.textContent = "Remove";
      removeButton.onclick = () => remove(product.id);

      controls.append(
        minus,
        quantity,
        plus,
        removeButton
      );

      details.append(title, price, controls);
      line.append(image, details);
      target.append(line);
    }

    $("cart-subtotal").textContent = currency(subtotal);
  }

  $("cart-open").addEventListener("click", open);
  $("cart-close").addEventListener("click", close);

  backdrop.addEventListener("click", close);

  document.addEventListener("keydown", event => {
    if (drawer.hidden) return;

    if (event.key === "Escape") {
      event.preventDefault();
      close();
    }

    if (event.key === "Tab") {
      const focusable = [
        ...drawer.querySelectorAll(
          "button:not(:disabled), a[href]"
        )
      ];

      if (!focusable.length) return;

      const first = focusable[0];
      const last = focusable[focusable.length - 1];

      if (
        event.shiftKey &&
        document.activeElement === first
      ) {
        event.preventDefault();
        last.focus();
      } else if (
        !event.shiftKey &&
        document.activeElement === last
      ) {
        event.preventDefault();
        first.focus();
      }
    }
  });

  // Called by shop.html when Add to Cart is clicked.
  window.StickerHavenCart = { add };

  updateCounter();
  render();
})();
