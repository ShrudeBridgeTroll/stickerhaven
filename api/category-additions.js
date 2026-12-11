
/* StickerHaven category additions */

(() => {
  "use strict";

  const additions = [
    "Political",
    "90s",
    "HomeSchool",
    "Pride"
  ];

  // Update category dropdowns in the Shop and Studio.
  const selectors = [
    "#category-filter",
    "#quick-category",
    '#product-editor select[name="category"]'
  ];

  for (const selector of selectors) {
    const select = document.querySelector(selector);
    if (!select) continue;

    // Rename X-Mas visually, preserving the original value.
    for (const option of select.options) {
      if (option.value === "X-Mas") {
        option.textContent = "Christmas";
      }
    }

    const other = [...select.options].find(
      option => option.value === "Other"
    );

    for (const name of additions) {
      if ([...select.options].some(
        option => option.value === name
      )) continue;

      const option = document.createElement("option");
      option.value = name;
      option.textContent = name;

      select.insertBefore(option, other || null);
    }
  }

  // Update optional additional-category checkboxes.
  const containers = document.querySelectorAll(
    "#quick-extras .category-options, " +
    "#editor-extras .category-options"
  );

  for (const container of containers) {
    const example = container.querySelector(
      'label.category-chip input[type="checkbox"]'
    );

    if (!example) continue;

    for (const input of container.querySelectorAll(
      'input[type="checkbox"]'
    )) {
      if (input.value === "X-Mas") {
        const caption = input.closest("label")
          ?.querySelector("span");

        if (caption) {
          caption.textContent = "Christmas";
        }
      }
    }

    const other = [
      ...container.querySelectorAll("label.category-chip")
    ].find(label =>
      label.querySelector("input")?.value === "Other"
    );

    for (const name of additions) {
      if ([...container.querySelectorAll(
        'input[type="checkbox"]'
      )].some(input => input.value === name)) continue;

      const label = document.createElement("label");
      label.className = "category-chip";

      const checkbox = document.createElement("input");
      checkbox.type = "checkbox";
      checkbox.name = example.name;
      checkbox.value = name;

      const caption = document.createElement("span");
      caption.textContent = name;

      label.append(checkbox, " ", caption);

      container.insertBefore(label, other || null);
    }
  }

  // Show Christmas instead of X-Mas on product listings.
  // Does not change saved inventory.
  function watchLabels(root, selector) {
    if (!root) return;

    function update() {
      for (const element of root.querySelectorAll(selector)) {
        if (element.textContent.includes("X-Mas")) {
          element.textContent =
            element.textContent.replaceAll(
              "X-Mas",
              "Christmas"
            );
        }
      }
    }

    new MutationObserver(update).observe(root, {
      childList: true,
      subtree: true
    });

    update();
  }

  watchLabels(
    document.querySelector("#product-grid"),
    ".product-category"
  );

  watchLabels(
    document.querySelector("#product-modal"),
    "#dialog-category"
  );

  watchLabels(
    document.querySelector("#inventory-list"),
    ".inventory-item-info p"
  );
})();
