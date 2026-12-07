/**
 * New supplier wizard: step 1 picks the supplier, step 2 sends the credentials
 * to the server and follows the connection check. Steps 3–5 follow the catalog
 * download on the server, then choose categories, brand margins and fields.
 *
 * On a saved supplier's page the same steps are tabs (settings.tabs), next to
 * Cijene and, on Business, the margin per article: each one saves on its own
 * and the page stays open.
 */
(function () {
  "use strict";

  const form = document.getElementById("cbc-wizard-form");
  const settings = window.cbcWizard || {};
  const texts = settings.texts || {};
  const tabs = settings.tabs || null;

  if (!form) {
    return;
  }

  const POLL_EVERY = 2000;
  const POLL_SLOW = 15000;
  const POLL_LIMIT = 70 * 60 * 1000;

  const panels = form.querySelectorAll(".cdc-wizard-panel");
  const stepEls = document.querySelectorAll(".cdc-wizard-step");
  const supplierNotice = document.getElementById("cbc-supplier-notice");
  const errorNotice = document.getElementById("cbc-connection-error");
  const successNotice = document.getElementById("cbc-connection-success");
  const busyEl = document.getElementById("cbc-wizard-busy");
  const busyStatus = document.getElementById("cbc-wizard-busy-status");
  const busyFill = document.getElementById("cbc-wizard-busy-fill");
  const busyPct = document.getElementById("cbc-wizard-busy-pct");
  const step2Main = form.querySelector(
    ".cdc-wizard-panel.step-2 .cdc-wizard-main",
  );
  const catalogError = document.getElementById("cbc-catalog-error");
  const catalogSuccess = document.getElementById("cbc-catalog-success");
  const brandsError = document.getElementById("cbc-brands-error");
  const saveError = document.getElementById("cbc-save-error");
  const saveSuccess = document.getElementById("cbc-save-success");

  let currentTab = tabs ? tabs.tab : "";
  let customBrand = null;
  let busy = false;
  let saving = false;
  let busyRaf = 0;
  let busyStart = 0;
  let displayPct = 0;
  let finishing = false;
  let serverPct = 0;
  let tracked = false;
  let pollTimer = 0;
  let waitUntil = 0;
  let waitTimer = 0;

  form.addEventListener("submit", function (e) {
    e.preventDefault();
  });

  // ---------------------------------------------------------------------------
  // Steps
  // ---------------------------------------------------------------------------

  function currentStep() {
    const active = form.querySelector(".cdc-wizard-panel.is-active");

    return active ? parseInt(active.dataset.step, 10) : 1;
  }

  function goToStep(step) {
    panels.forEach(function (panel) {
      panel.classList.toggle(
        "is-active",
        parseInt(panel.dataset.step, 10) === step,
      );
    });

    const order = [1, 5, 3, 6, 7];
    const rank = function (value) {
      const shown = 2 === value ? 1 : value;
      const index = order.indexOf(shown);

      return index < 0 ? 0 : index;
    };
    const current = rank(step);

    stepEls.forEach(function (el) {
      const place = rank(parseInt(el.dataset.step, 10));

      el.classList.toggle("is-done", place < current);
      el.classList.toggle("is-active", place === current);
    });

    form.querySelectorAll("[data-footer-step]").forEach(function (el) {
      el.classList.toggle(
        "is-active",
        parseInt(el.dataset.footerStep, 10) === step,
      );
    });

    closeWooMenu();

    if (4 === step) {
      loadBrands();
    }

    if (step >= 3) {
      syncSummary();
    }

    if (2 === step) {
      loadWait();
    }

    window.scrollTo({ top: 0, behavior: "smooth" });
  }

  function adoptSupplier(connection, supplier) {
    const id =
      connection && connection.supplier ? String(connection.supplier) : "";

    if (!isCustom(id) || id === supplier) {
      return supplier;
    }

    const input = document.getElementById("cbc-custom-id");

    if (input) {
      input.value = id;
    }

    return id;
  }

	function customId() {
    const input = document.getElementById("cbc-custom-id");

    if (!input) {
      return "";
    }

    if (!input.value) {
      const bytes = new Uint8Array(4);

      crypto.getRandomValues(bytes);
      input.value =
        "c" +
        Array.from(bytes, function (byte) {
          return byte.toString(16).padStart(2, "0");
        }).join("");
    }

    return input.value;
  }

  function isCustom(slug) {
    return /^c[a-f0-9]{8}$/.test(slug);
  }

  function fieldSlug(slug) {
    return isCustom(slug) ? "custom" : slug;
  }

  function selectedSupplier() {
    if (tabs) {
      return settings.resume || "";
    }

    const checked = form.querySelector('input[name="cbc_supplier"]:checked');

    if (checked && "custom" === checked.value) {
      return customId();
    }

    return checked ? checked.value : "";
  }

  function fieldsBlock(slug) {
    return slug
      ? form.querySelector('[data-supplier-fields="' + fieldSlug(slug) + '"]')
      : null;
  }

  function activeBlock() {
    return fieldsBlock(selectedSupplier());
  }

  function next(step) {
    if (1 === step) {
      if (!activeBlock()) {
        if (supplierNotice) {
          supplierNotice.style.display = "flex";
          supplierNotice.scrollIntoView({
            behavior: "smooth",
            block: "center",
          });
        }

        return;
      }

      if (supplierNotice) {
        supplierNotice.style.display = "none";
      }

      goToStep(2);
    }

    if (3 === step) {
      if (catalog.partial) {
        showError(catalogError, texts.catalogWait, false);
        return;
      }

      if (!catalog.loaded || 0 === selection().products) {
        showError(catalogError, texts.noCategories, false);
        return;
      }

      hideNotice(catalogError);
      goToStep(6);
    }

    if (5 === step) {
      if (!fieldsReady()) {
        return;
      }

      goToStep(3);
    }

    if (6 === step) {
      goToStep(7);
    }
  }

  // A custom catalog with no brand column skips the brand step, the same way Starter does.
  function brandStep() {
    if (!settings.brandMargin) {
      return false;
    }

    return null === customBrand || "" !== customBrand;
  }

  function syncBrandStep() {
    const hide = settings.brandMargin && null !== customBrand && "" === customBrand;

    document
      .querySelectorAll('.navigation [data-cbc-tab="brands"]')
      .forEach(function (link) {
        const item = link.closest(".navigation__item");

        if (item) {
          item.hidden = hide;
        }
      });
  }

  function rememberBrand(value) {
    customBrand = value || "";
    syncBrandStep();
  }

  function previous(step) {
    const order = [1, 2, 5, 3, 6, 7];
    const index = order.indexOf(step);

    if (index <= 0) {
      return 1;
    }

    return order[index - 1];
  }

  // ---------------------------------------------------------------------------
  // Tabs on the supplier page
  // ---------------------------------------------------------------------------

  function showTab(tab) {
    currentTab = tab;

    document
      .querySelectorAll("#cbc-supplier-page [data-tab]")
      .forEach(function (panel) {
        if (panel.classList.contains("cdc-wizard-panel")) {
          panel.classList.toggle("is-active", panel.dataset.tab === tab);
        } else {
          panel.hidden = panel.dataset.tab !== tab;
        }
      });

    document
      .querySelectorAll(".navigation [data-cbc-tab]")
      .forEach(function (link) {
        link
          .closest(".navigation__item")
          .classList.toggle("active", link.dataset.cbcTab === tab);
      });

    closeWooMenu();

    if ("brands" === tab) {
      loadBrands();
    }

    if ("articles" === tab) {
      syncArticleHints();
    }

    syncSummary();

    if (window.history && window.history.replaceState) {
      const url = new URL(window.location.href);

      if ("overview" === tab) {
        url.searchParams.delete("tab");
      } else {
        url.searchParams.set("tab", tab);
      }

      window.history.replaceState(null, "", url.toString());
    }
  }

  document.addEventListener("click", function (e) {
    const link = tabs && e.target.closest("[data-cbc-tab]");

    if (!link || e.metaKey || e.ctrlKey || e.shiftKey || 0 !== e.button) {
      return;
    }

    e.preventDefault();
    showTab(link.dataset.cbcTab);
  });

  document.addEventListener("click", function (e) {
    if (busy || saving) {
      return;
    }

    if (e.target.closest('[data-wizard="next"]')) {
      next(currentStep());
    }

    if (e.target.closest('[data-wizard="prev"]') && currentStep() > 1) {
      goToStep(previous(currentStep()));
    }

    if (e.target.closest('[data-wizard="catalog-retry"]')) {
      loadCatalog(catalog.redownload);
    }

    if (e.target.closest('[data-wizard="source-continue"]')) {
      const supplier = selectedSupplier();

      if (!supplier) {
        return;
      }

      hideSourceContinue();
      hideNotice(errorNotice);
      startBusy(supplier);

      const body = new FormData();

      body.set("action", "cbc_source_continue");
      body.set("cbc_supplier", supplier);

      post(body)
        .then(function (result) {
          handle(result, supplier, Date.now());
        })
        .catch(function () {
          fail(texts.network);
        });
    }

    const saveButton = e.target.closest('[data-wizard="save"]');

    if (saveButton) {
      save("1" === saveButton.getAttribute("data-skip-import"));
    }

    const stepEl = e.target.closest(".cdc-wizard-step.is-done");

    if (stepEl) {
      goToStep(parseInt(stepEl.dataset.step, 10));
    }

    const close = e.target.closest(".cdc-notice__close");

    if (close) {
      close.closest(".cdc-notice").style.display = "none";
    }

    if (e.target.closest('[data-wizard="connect"]')) {
      clearStaleNotices();

      if (window.cbcSyncSources && !window.cbcSyncSources()) {
        return;
      }

      if (waitUntil > Date.now()) {
        showWait();
        return;
      }

      connect();
    }
  });

  // ---------------------------------------------------------------------------
  // Supplier cards, search and credential fields
  // ---------------------------------------------------------------------------

  function syncSupplierFields() {
    const slug = fieldSlug(selectedSupplier());

    form.querySelectorAll("[data-supplier-fields]").forEach(function (block) {
      block.hidden = block.dataset.supplierFields !== slug;
    });

    form.querySelectorAll("[data-supplier-logo]").forEach(function (logo) {
      logo.hidden = logo.dataset.supplierLogo !== slug;
    });

    form.querySelectorAll("[data-supplier-help]").forEach(function (help) {
      help.hidden = help.dataset.supplierHelp !== slug;
    });

    syncToggleGroups();
  }

  function showWhenMatches(when, values) {
    if (!when) {
      return true;
    }

    return when.split(",").some(function (part) {
      return -1 !== values.indexOf(part.trim());
    });
  }

  function syncToggleGroups() {
    form.querySelectorAll("[data-supplier-fields]").forEach(function (block) {
      const groups = Array.from(block.querySelectorAll("[data-toggle-group]"));
      let values = [];

      for (let pass = 0; pass < 5; pass++) {
        const next = [];

        groups.forEach(function (group) {
          const row = group.closest(".cdc-form-row");
          const when = row && row.dataset.showWhen ? row.dataset.showWhen : "";

          if (!showWhenMatches(when, values)) {
            return;
          }

          const chosen = group.querySelector('input[type="radio"]:checked');

          if (chosen && chosen.dataset.toggleValue) {
            next.push(chosen.dataset.toggleValue);
          }
        });

        const same =
          next.length === values.length &&
          next.every(function (value, index) {
            return value === values[index];
          });

        values = next;

        if (same && pass > 0) {
          break;
        }
      }

      groups.forEach(function (group) {
        const chosen = group.querySelector('input[type="radio"]:checked');

        group.querySelectorAll("label").forEach(function (label) {
          label.classList.toggle(
            "is-selected",
            !!chosen && label.contains(chosen),
          );
        });
      });

      block.querySelectorAll("[data-show-when]").forEach(function (row) {
        if (row.classList.contains("cdc-source-driven")) {
          row.hidden = true;
          return;
        }

        row.hidden = !showWhenMatches(row.dataset.showWhen, values);
      });
    });
  }

  form.addEventListener("change", function (e) {
    if ("cbc_supplier" === e.target.name) {
      syncSupplierFields();
      hideNotices();
    }

    if (undefined !== e.target.dataset.toggleValue) {
      syncToggleGroups();
    }

    const row = e.target.closest(".cdc-form-row.has-error");

    if (row) {
      row.classList.remove("has-error");
    }
  });

  form.addEventListener("input", function (e) {
    if (undefined !== e.target.dataset.supplierSearch) {
      const term = e.target.value.trim().toLowerCase();

      form.querySelectorAll("[data-supplier-card]").forEach(function (card) {
        card.hidden =
          "" !== term && -1 === card.dataset.supplierCard.indexOf(term);
      });
    }
  });

  form.addEventListener("click", function (e) {
    const toggle = e.target.closest(".cdc-form-input-toggle");
    const input = toggle && toggle.parentElement.querySelector("input");

    if (!input) {
      return;
    }

    const reveal = "password" === input.type;
    const icon = toggle.querySelector(".dashicons");

    if (reveal && "1" === input.dataset.secretSaved && "" === input.value) {
      revealSecret(input).then(function (value) {
        if (null === value) {
          return;
        }

        input.value = value;
        input.dataset.secretSaved = "0";
        input.type = "text";

        if (icon) {
          icon.classList.toggle("dashicons-visibility", false);
          icon.classList.toggle("dashicons-hidden", true);
        }
      });

      return;
    }

    input.type = reveal ? "text" : "password";

    if (icon) {
      icon.classList.toggle("dashicons-visibility", !reveal);
      icon.classList.toggle("dashicons-hidden", reveal);
    }
  });

  function validate(block) {
    let valid = true;

    block.querySelectorAll("[data-cbc-required]").forEach(function (input) {
      const row = input.closest(".cdc-form-row");
      const empty = !(row && row.hidden) && "" === input.value.trim() && "1" !== input.dataset.secretSaved;

      if (row) {
        row.classList.toggle("has-error", empty);
      }

      if (empty) {
        valid = false;
      }
    });

    return valid;
  }

  // ---------------------------------------------------------------------------
  // Notices and the busy overlay
  // ---------------------------------------------------------------------------

  function showNotice(notice, message) {
    if (!notice) {
      return;
    }

    const text = notice.querySelector(
      "[data-cbc-error-text], [data-cbc-success-text]",
    );

    if (text) {
      text.textContent = message;
    }

    notice.style.display = "flex";
    notice.scrollIntoView({ behavior: "smooth", block: "center" });
  }

  function hideNotices() {
    [errorNotice, successNotice].forEach(hideNotice);
  }

  function hideNotice(notice) {
    if (notice) {
      notice.style.display = "none";
    }
  }

  // A retry button, when the notice has one, shows only for errors a new download can fix.
  function showError(notice, message, retry) {
    const button =
      notice && notice.querySelector('[data-wizard="catalog-retry"]');

    if (button) {
      button.style.display = retry ? "" : "none";
    }

    showNotice(notice, message || texts.network);
  }

  function setBusyPct(pct) {
    const shown = Math.max(0, Math.min(100, Math.round(pct)));

    if (busyFill) {
      busyFill.style.width = shown + "%";
    }

    if (busyPct) {
      busyPct.textContent = shown + "%";
    }
  }

  function setBusyText(text) {
    if (busyStatus && text) {
      busyStatus.textContent = text;
    }
  }

  // Named suppliers ease towards 90 % while the short check runs. A custom
  // connection follows the percent the hub reports, and only creeps to the
  // first step until that number arrives. Success always runs to 100 %.
  function tickBusy(now) {
    if (finishing) {
      displayPct += (100 - displayPct) * 0.22;

      if (displayPct > 99.2) {
        displayPct = 100;
      }
    } else if (serverPct > displayPct) {
      displayPct += (serverPct - displayPct) * 0.2;

      if (serverPct - displayPct < 0.4) {
        displayPct = serverPct;
      }
    }

    if (serverPct > 0 || finishing) {
      setBusyPct(displayPct);
    } else if (busyPct) {
      busyPct.textContent = "";
    }

    if (busyFill && serverPct <= 0 && !finishing) {
      busyFill.style.width = "0%";
    }

    busyRaf = displayPct >= 100 ? 0 : requestAnimationFrame(tickBusy);
  }

  function startBusy(supplier) {
    busy = true;
    finishing = false;
    displayPct = 1;
    serverPct = 0;
    tracked = true;
    busyStart = performance.now();

    if (busyEl) {
      busyEl.hidden = false;
    }

    if (step2Main) {
      step2Main.classList.add("is-busy");
      step2Main.setAttribute("aria-busy", "true");
    }

    setBusyText(texts.sending);

    if (busyPct) {
      busyPct.textContent = "";
    }

    if (busyFill) {
      busyFill.style.width = "0%";
    }
    toggleButtons(true);

    if (busyRaf) {
      cancelAnimationFrame(busyRaf);
    }

    busyRaf = requestAnimationFrame(tickBusy);
  }

  function stopBusy(success) {
    const unlock = function () {
      if (busyRaf) {
        cancelAnimationFrame(busyRaf);
        busyRaf = 0;
      }

      if (busyEl) {
        busyEl.hidden = true;
      }

      if (step2Main) {
        step2Main.classList.remove("is-busy");
        step2Main.removeAttribute("aria-busy");
      }

      toggleButtons(false);
      busy = false;
    };

    if (pollTimer) {
      clearTimeout(pollTimer);
      pollTimer = 0;
    }

    if (success) {
      finishing = true;

      if (!busyRaf) {
        busyRaf = requestAnimationFrame(tickBusy);
      }

      window.setTimeout(unlock, 420);
    } else {
      unlock();
    }
  }

  function toggleButtons(disabled) {
    form
      .querySelectorAll(".cdc-wizard-panel.step-2 .cdc-wizard-footer button")
      .forEach(function (btn) {
        btn.disabled = disabled;
      });
  }

  // ---------------------------------------------------------------------------
  // Connect and follow the check
  // ---------------------------------------------------------------------------

  function revealSecret(input) {
    const field = input.dataset.secretField || "";
    const supplierInput = form.querySelector('[name="cbc_supplier"]');
    const supplier = supplierInput ? supplierInput.value : "";
    const body = new FormData();

    body.set("action", "cbc_reveal_secret");
    body.set("cbc_supplier", supplier);
    body.set("field", field);

    return post(body)
      .then(function (result) {
        if (!result || !result.success || !result.data) {
          return null;
        }

        return String(result.data.value || "");
      })
      .catch(function () {
        return null;
      });
  }

  function post(body) {
    body.set("nonce", settings.nonce);

    return fetch(settings.ajaxUrl, {
      method: "POST",
      body: body,
      credentials: "same-origin",
    }).then(function (response) {
      return response.json();
    });
  }

  function fail(message) {
    stopBusy(false);
    hideSourceContinue();
    showNotice(errorNotice, message || texts.network);
  }

  function sourcesReady(connection) {
    return !!(connection && connection.sources_ready && !connection.source_hold);
  }

  function hideSourceContinue() {
    const button = errorNotice && errorNotice.querySelector('[data-wizard="source-continue"]');

    if (button) {
      button.hidden = true;
    }
  }

  function showHold(message) {
    stopBusy(false);

    const button = errorNotice && errorNotice.querySelector('[data-wizard="source-continue"]');

    if (button) {
      button.hidden = false;
    }

    showNotice(errorNotice, message);
  }

  function followConnection(supplier) {
    goToStep(2);
    hideSourceContinue();
    startBusy(supplier);

    const body = new FormData();

    body.set("action", "cbc_connection_status");
    body.set("cbc_supplier", supplier);

    post(body)
      .then(function (result) {
        handle(result, supplier, Date.now());
      })
      .catch(function () {
        fail(texts.network);
      });
  }

  function handle(result, supplier, started) {
    if (!result || !result.success) {
      fail(result && result.data && result.data.message);
      return;
    }

    const connection = result.data;

    if (connection.source_hold) {
      showHold(connection.source_hold);
      return;
    }

    hideSourceContinue();

    if ("connected" === connection.status && sourcesReady(connection)) {
      const proceed = function () {
        stopBusy(true);

        if (!tabs) {
          enterCatalog(supplier, connection.message);
          return;
        }

        showNotice(successNotice, connection.message);

        if (!catalog.loaded) {
          loadCatalog(false);
        }
      };

      const flush = window.cbcFlushSources
        ? window.cbcFlushSources(supplier)
        : Promise.resolve();

      flush.then(proceed).catch(function (error) {
        fail(error && error.message ? error.message : texts.network);
      });

      return;
    }

    if (
      connection.retry_at > Math.floor(Date.now() / 1000) &&
      ("failed" === connection.status || "checking" === connection.status)
    ) {
      stopBusy(false);
      applyWait(connection.retry_at, connection.message);
      pollTimer = window.setTimeout(function () {
        const body = new FormData();

        body.set("action", "cbc_connection_status");
        body.set("cbc_supplier", supplier);

        post(body)
          .then(function (next) {
            handle(next, supplier, started);
          })
          .catch(function () {
            fail(texts.network);
          });
      }, Math.min(15000, Math.max(1000, connection.retry_at * 1000 - Date.now())));
      return;
    }

    if ("failed" === connection.status) {
      fail(connection.message);
      return;
    }

    if (Date.now() - started > POLL_LIMIT) {
      fail(connection.message || texts.timeout);
      return;
    }

    setBusyText(connection.message || texts.checking);

    if (connection.progress > 0) {
      serverPct = connection.progress;
    }

    const waited = Date.now() - started;

    pollTimer = window.setTimeout(
      function () {
        const body = new FormData();

        body.set("action", "cbc_connection_status");
        body.set("cbc_supplier", supplier);

        post(body)
          .then(function (next) {
            handle(next, supplier, started);
          })
          .catch(function () {
            fail(texts.network);
          });
      },
      waited > 5 * 60 * 1000 ? POLL_SLOW : waited < 15000 ? 400 : POLL_EVERY,
    );
  }

  function waitMinutes() {
    return Math.max(1, Math.ceil((waitUntil - Date.now()) / 60000));
  }

  function waitClock() {
    const left = Math.max(0, Math.ceil((waitUntil - Date.now()) / 1000));

    if (left < 60) {
      return left + " s";
    }

    const minutes = Math.floor(left / 60);
    const seconds = left % 60;

    return seconds > 0 ? minutes + " min " + seconds + " s" : minutes + " min";
  }

  function showWait(message) {
    const text =
      message ||
      (texts.alsoWait || "Pokušajte ponovo za %d min.").replace(
        "%d",
        String(waitMinutes()),
      );
    const clock = waitUntil > Date.now() ? "Sljedeći pokušaj za " + waitClock() + "." : "";

    showNotice(errorNotice, clock ? text + " " + clock : text);
  }

  function connectButtons() {
    return form.querySelectorAll('[data-wizard="connect"]');
  }

  function applyWait(until, message) {
    waitUntil = until > Math.floor(Date.now() / 1000) ? until * 1000 : 0;

    if (waitTimer) {
      clearInterval(waitTimer);
      waitTimer = 0;
    }

    connectButtons().forEach(function (button) {
      button.disabled = waitUntil > Date.now();
    });

    if (!waitUntil) {
      connectButtons().forEach(function (button) {
        button.disabled = false;
      });

      return;
    }

    showWait(message);

    waitTimer = window.setInterval(function () {
      if (Date.now() >= waitUntil) {
        clearInterval(waitTimer);
        waitTimer = 0;
        waitUntil = 0;
        connectButtons().forEach(function (button) {
          button.disabled = false;
        });
        hideNotices();

        return;
      }

      if (errorNotice && "none" !== errorNotice.style.display) {
        showWait(message);
      }
    }, 15000);
  }

  function loadWait() {
    const supplier = selectedSupplier();

    if (!supplier) {
      applyWait(0);
      return;
    }

    const body = new FormData();

    body.set("action", "cbc_connection_status");
    body.set("cbc_supplier", supplier);

    post(body)
      .then(function (result) {
        const data = result && result.success ? result.data : null;

        applyWait(
          data ? data.retry_at || 0 : 0,
          data ? data.message || "" : "",
        );
      })
      .catch(function () {});
  }

  function clearStaleNotices() {
    document.querySelectorAll(".cdc-notice--success").forEach(function (notice) {
      if (notice.id) {
        return;
      }

      notice.hidden = true;
    });
  }

  function connect() {
    if (waitUntil > Date.now()) {
      showWait();
      return;
    }

    const block = activeBlock();
    const supplier = selectedSupplier();

    hideNotices();

    if (!block) {
      goToStep(1);
      return;
    }

    if (!validate(block)) {
      showNotice(errorNotice, texts.required);
      return;
    }

    const body = new FormData(form);
    const label = block
      ? block.querySelector('[name="credentials[custom][label]"]')
      : null;

    if (label && label.value) {
      block.dataset.supplierLabel = label.value;
    }

    body.set("action", "cbc_connect_supplier");
    body.set("cbc_supplier", supplier);

    startBusy(supplier);

    post(body)
      .then(function (result) {
        const next =
          result && result.success && result.data
            ? adoptSupplier(result.data, supplier)
            : supplier;

        handle(result, next, Date.now());
      })
      .catch(function () {
        fail(texts.network);
      });
  }

  // ---------------------------------------------------------------------------
  // Catalog: follow the download on the server
  // ---------------------------------------------------------------------------

  const CATALOG_POLL = 2000;
  const CATALOG_WAIT_POLL = 2000;
  const CATALOG_SLOW = 3 * 60 * 1000;
  const CATALOG_LIMIT = 45 * 60 * 1000;

  const CHEVRON =
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"></polyline></svg>';

  const numbers = new Intl.NumberFormat("hr-HR");
  const dates = new Intl.DateTimeFormat("hr-HR", {
    dateStyle: "medium",
    timeStyle: "short",
  });
  const collator = new Intl.Collator("hr", {
    sensitivity: "base",
    numeric: true,
  });

  const catalogMain = document.getElementById("cbc-categories-main");
  const catalogBusy = document.getElementById("cbc-catalog-busy");
  const catalogStatus = document.getElementById("cbc-catalog-status");
  const catalogFill = document.getElementById("cbc-catalog-fill");
  const catalogPct = document.getElementById("cbc-catalog-pct");
  const catalogNote = document.getElementById("cbc-catalog-note");
  const catRows = document.getElementById("cbc-category-rows");
  const catSearch = document.getElementById("cbc-cat-search");
  const catEmpty = document.getElementById("cbc-cat-empty");
  const catCheckAll = document.getElementById("cbc-cat-check-all");
  const catCount = document.getElementById("cbc-cat-count");
  const brandRows = document.getElementById("cbc-brand-rows");
  const brandSearch = document.getElementById("cbc-brand-search");
  const brandCount = document.getElementById("cbc-brand-count");
  const articleWrap = document.getElementById("cbc-article-search-wrap");
  const articleSearch = document.getElementById("cbc-article-search");
  const articleMenu = document.getElementById("cbc-article-results");
  const articleRows = document.getElementById("cbc-article-rows");
  const articleCount = document.getElementById("cbc-article-count");
  const fieldRows = document.getElementById("cbc-field-rows");
  const fieldCount = document.getElementById("cbc-field-count");
  const pricingCard = document.getElementById("cbc-supplier-pricing");
  const brandCols = settings.brandMargin ? 4 : 3;

  const wooCategories = settings.wooCategories || [];
  const wooTargets = settings.wooTargets || [];
  const wooNames = Object.create(null);
  const wooByName = Object.create(null);

  function emptyVariations() {
    return {
      list: "",
      parent: "",
      fallback: "",
      sku: "",
      price: "",
      stock: "",
      attributes: {},
    };
  }

  function copyVariations(raw) {
    const next = emptyVariations();

    if (!raw) {
      return next;
    }

    ["list", "parent", "fallback", "sku", "price", "stock"].forEach(function (key) {
      next[key] = raw[key] || "";
    });
    Object.keys(raw.attributes || {}).forEach(function (key) {
      next.attributes[key] = raw.attributes[key] || "";
    });

    return next;
  }

  const catalog = {
    supplier: "",
    label: "",
    state: null,
    loaded: false,
    nodes: new Map(),
    order: [],
    roots: [],
    expanded: new Set(),
    opened: new Set(),
    collapsed: new Set(),
    selected: new Set(),
    excluded: new Set(),
    followAll: false,
    partial: false,
    woo: {},
    extraRows: [],
    catMargins: {},
    categoryViews: {},
    categoryToken: 0,
    categoryWarning: "",
    brandMargins: {},
    brandCatMargins: {},
    brandOpen: new Set(),
    brandCatOpen: new Map(),
    articleMargins: {},
    articles: new Map(),
    articleList: [],
    brands: [],
    brandsKey: "",
    brandsReady: false,
    fields: [],
    available: [],
    suggestions: [],
    gaps: [],
    savedMap: null,
    needs: null,
    targets: {},
    importStock: settings.importStock,
    importImages: settings.importImages,
    importGallery: settings.importGallery,
    discovery: "kept",
    source: "",
    variations: emptyVariations(),
    locked: new Set(),
    timer: 0,
    started: 0,
    refreshed: false,
    redownload: false,
    request: 0,
    brandRequest: 0,
  };

  let wooMenu = null;
  let wooNode = null;

  function esc(value) {
    return String(null === value || undefined === value ? "" : value).replace(
      /[&<>"']/g,
      function (c) {
        return {
          "&": "&amp;",
          "<": "&lt;",
          ">": "&gt;",
          '"': "&quot;",
          "'": "&#39;",
        }[c];
      },
    );
  }

  function count(n) {
    return numbers.format(n || 0);
  }

  // Croatian plural: 1 kategorija, 2 kategorije, 5 kategorija.
  function plural(n, one, few, many) {
    const ten = n % 10;
    const hundred = n % 100;

    if (1 === ten && 11 !== hundred) {
      return one;
    }

    return ten >= 2 && ten <= 4 && (hundred < 12 || hundred > 14) ? few : many;
  }

  function stockHint(available, requested) {
    return (
      count(available) +
      " " +
      texts.available +
      " · " +
      count(requested) +
      " " +
      texts.on_request
    );
  }

  function withStock(n, available, requested) {
    return count(n) + " (" + stockHint(available, requested) + ")";
  }

  function normalize(text) {
    return String(text)
      .toLowerCase()
      .normalize("NFD")
      .replace(/[\u0300-\u036f]/g, "")
      .replace(/đ/g, "d");
  }

  function indexWooCategories() {
    Object.keys(wooNames).forEach(function (id) {
      delete wooNames[id];
    });
    Object.keys(wooByName).forEach(function (key) {
      delete wooByName[key];
    });

    const stack = [];

    wooCategories.forEach(function (row) {
      const id = row[0];
      const depth = row[1];
      const name = row[2];

      while (stack.length > depth) {
        stack.pop();
      }

      const parentId =
        depth > 0 && stack.length ? Number(stack[stack.length - 1]) : 0;
      const key = normalize(name);

      stack[depth] = id;
      wooNames[id] = name;

      if (!wooByName[key]) {
        wooByName[key] = [];
      }

      wooByName[key].push({
        id: Number(id),
        parentId: parentId,
        depth: depth,
      });
    });
  }

  function wooMatch(node) {
    const hits = wooByName[normalize(node.name)] || [];

    if (!hits.length) {
      return 0;
    }

    if (1 === hits.length) {
      return hits[0].id;
    }

    const parentName = node.parent ? normalize(node.parent.name) : "";
    let i;

    for (i = 0; i < hits.length; i++) {
      const parentWoo = hits[i].parentId
        ? normalize(wooNames[hits[i].parentId] || "")
        : "";

      if (parentName && parentWoo === parentName) {
        return hits[i].id;
      }

      if (!parentName && 0 === hits[i].depth) {
        return hits[i].id;
      }
    }

    return hits[0].id;
  }

  function assignWooMatch(node) {
    if (catalog.woo[node.id]) {
      return;
    }

    const match = wooMatch(node);

    if (match) {
      catalog.woo[node.id] = match;
    }
  }

  indexWooCategories();

  function emptyRow(cols, text) {
    return (
      '<tr class="cdc-categories__empty-row"><td colspan="' +
      cols +
      '">' +
      esc(text) +
      "</td></tr>"
    );
  }

  const fieldsPreview = document.getElementById("cbc-catalog-preview-open");

  if (fieldsPreview) {
    fieldsPreview.addEventListener("click", function () {
      openCatalogPreview(
        (catalog.fields || []).map(function (field) {
          return { key: field.key, value: field.sample || "" };
        }),
        catalog.source,
      );
    });
  }

  function syncCatalogPreview() {
    const wrap = document.getElementById("cbc-catalog-preview-open-wrap");

    if (!wrap) {
      return;
    }

    wrap.hidden = !(
      isCustom(catalog.supplier) &&
      (catalog.source ||
        (catalog.fields || []).some(function (field) {
          return field.sample;
        }))
    );
  }

  function highlightSource(line, kind) {
    const text = esc(line);

    if ("xml" === kind) {
      return text
        .replace(
          /(&lt;\/?)([A-Za-z0-9_.:-]+)/g,
          '$1<span class="is-tag">$2</span>',
        )
        .replace(
          /([A-Za-z0-9_.:-]+)=(&quot;.*?&quot;)/g,
          '<span class="is-attr">$1</span>=<span class="is-string">$2</span>',
        );
    }

    if ("json" === kind) {
      return text
        .replace(
          /(&quot;(?:\\.|[^&])*?&quot;)(\s*:)/g,
          '<span class="is-key">$1</span>$2',
        )
        .replace(
          /:\s*(&quot;(?:\\.|[^&])*?&quot;)/g,
          ': <span class="is-string">$1</span>',
        );
    }

    return text;
  }

  function sourceHtml(text) {
    const trimmed = String(text || "").trim();
    const kind =
      "<" === trimmed.charAt(0) ? "xml" : "{" === trimmed.charAt(0) || "[" === trimmed.charAt(0) ? "json" : "";
    const lines = String(text).replace(/\r\n/g, "\n").split("\n");

    return (
      '<ol class="cdc-catalog-source">' +
      lines
        .map(function (line) {
          return "<li>" + (highlightSource(line, kind) || " ") + "</li>";
        })
        .join("") +
      "</ol>"
    );
  }

  function openCatalogPreview(rows, source) {
    const dialog = document.getElementById("cbc-catalog-preview");
    const body = document.getElementById("cbc-catalog-preview-rows");
    const scroll = dialog ? dialog.querySelector(".cdc-catalog-preview__scroll") : null;
    const list = (rows || []).filter(function (row) {
      return row && row.key;
    });
    const raw = String(source || "");

    if (!dialog || !scroll || typeof dialog.showModal !== "function") {
      return;
    }

    if (!raw && !list.length) {
      return;
    }

    if (raw) {
      scroll.innerHTML = sourceHtml(raw);
    } else if (body) {
      scroll.innerHTML =
        '<table><thead><tr><th scope="col">Ključ</th><th scope="col">Vrijednost</th></tr></thead><tbody>' +
        list
          .map(function (row) {
            return (
              "<tr><th scope=\"row\">" +
              esc(row.key) +
              "</th><td>" +
              esc(row.value || "—") +
              "</td></tr>"
            );
          })
          .join("") +
        "</tbody></table>";
    }

    if (!dialog.open) {
      dialog.showModal();
    }
  }

  const catalogPreview = document.getElementById("cbc-catalog-preview");

  if (catalogPreview) {
    catalogPreview
      .querySelectorAll("[data-catalog-preview-close]")
      .forEach(function (button) {
        button.addEventListener("click", function () {
          catalogPreview.close();
        });
      });
  }

  function enterCatalog(supplier, message) {
    clearStaleNotices();

    const block = fieldsBlock(supplier);

    if (catalog.supplier !== supplier) {
      catalog.loaded = false;
      catalog.brandsReady = false;
      catalog.brandsKey = "";
      catalog.variations = emptyVariations();
      catalog.source = "";
    }

    catalog.supplier = supplier;
    catalog.label = block ? block.dataset.supplierLabel || supplier : supplier;

    rememberSupplier(supplier);
    goToStep(5);

    if (message) {
      showNotice(catalogSuccess, message);
    }

    loadCatalog(false);
  }

  // A reload opens the wizard at the categories again.
  function rememberSupplier(supplier) {
    if (!window.history || !window.history.replaceState) {
      return;
    }

    const url = new URL(window.location.href);

    url.searchParams.set("supplier", supplier);
    url.searchParams.delete("cbc_slots");
    url.searchParams.delete("cbc_slots_error");
    url.searchParams.delete("cbc_label");
    url.searchParams.delete("cbc_count");
    window.history.replaceState(null, "", url.toString());
  }

  function loadCatalog(refresh) {
    if (catalog.timer) {
      window.clearTimeout(catalog.timer);
      catalog.timer = 0;
    }

    hideNotice(catalogError);

    catalog.started = Date.now();
    catalog.refreshed = refresh;

    if (!catalog.loaded) {
      showCatalogBusy({ progress: 0, message: "" }, false);
    }

    requestCatalog(refresh);
  }

  function requestCatalog(refresh) {
    const body = new FormData();
    const ticket = ++catalog.request;

    body.set("action", "cbc_catalog");
    body.set("cbc_supplier", catalog.supplier);

    if (refresh) {
      body.set("refresh", "1");
    }

    post(body)
      .then(function (result) {
        if (ticket === catalog.request) {
          handleCatalog(result);
        }
      })
      .catch(function (error) {
        if (ticket === catalog.request) {
          catalogFailed(texts.network);
        }
      });
  }

  function handleCatalog(result) {
    if (!result || !result.success) {
      catalogFailed(result && result.data && result.data.message);
      return;
    }

    const data = result.data;
    const state = data.catalog || {};

    catalog.state = state;
    catalog.partial = !(state.refreshed_at > 0);

    if (data.categories && data.categories.length) {
      if (!catalog.loaded) {
        applyCatalog(data);
      } else {
        mergeTree(data);
      }

      if (!catalog.partial) {
        catalog.followAll = false;
        hideCatalogBusy();
        syncSummary();
        return;
      }
    }

    if ("failed" === state.status) {
      catalogFailed(state.message, true);
      return;
    }

    if ("none" === state.status) {
      hideCatalogBusy();
      return;
    }

    const waited = Date.now() - catalog.started;

    if (waited > CATALOG_LIMIT) {
      catalogFailed(texts.catalogSlow);
      return;
    }

    showCatalogBusy(state, waited > CATALOG_SLOW);

    catalog.timer = window.setTimeout(
      function () {
        catalog.timer = 0;
        requestCatalog(false);
      },
      "waiting" === state.status ? CATALOG_WAIT_POLL : CATALOG_POLL,
    );
  }

  // Only a failed download is fetched again from the supplier; other errors just ask the server again.
  function catalogFailed(message, redownload) {
    const label = catalogError.querySelector("[data-cbc-retry-text]");

    catalog.redownload = !!redownload;

    if (label) {
      label.textContent = redownload ? texts.redownload : texts.retry;
    }

    hideCatalogBusy();
    showError(catalogError, message, true);
  }

  function showCatalogBusy(state, slow) {
    const measured = Math.round(state.progress || 0);
    const pct = measured > 0 ? Math.max(0, Math.min(100, measured)) : 0;

    catalogMain.classList.add("is-loading");
    catalogBusy.hidden = false;
    catalogStatus.textContent = state.message || texts.catalogQueued;
    catalogFill.style.width = pct + "%";
    catalogPct.textContent = pct > 0 ? pct + "%" : "";
    catalogNote.hidden = !slow && !catalog.partial;
    catalogNote.textContent = catalog.partial
      ? texts.catalogPartial
      : slow
        ? texts.catalogSlow
        : "";
  }

  function hideCatalogBusy() {
    catalogMain.classList.remove("is-loading");
    catalogBusy.hidden = true;
  }

  function mergeTree(data) {
    const selected = new Set(catalog.selected);
    const woo = Object.assign({}, catalog.woo);

    buildTree(data.categories || []);

    if (catalog.followAll) {
      catalog.nodes.forEach(function (node) {
        if (!catalog.excluded.has(node.id)) {
          selected.add(node.id);
        }
      });
    }

    catalog.selected = selected;
    catalog.woo = woo;

    if (data.available && data.available.length) {
      const before = (catalog.available || []).length;

      catalog.available = data.available;
      catalog.suggestions = data.suggestions || catalog.suggestions;
      catalog.gaps = data.gaps || [];
      catalog.discovery = data.discovery === "ready" ? "ready" : catalog.discovery;

      if (!catalog.savedMap && data.available.length !== before) {
        catalog.featuresReady = false;
        applyFieldTargets(null);
      } else {
        renderFields();
      }
    } else if (data.fields && data.fields.length) {
      catalog.fields = data.fields;
      renderFields();
    }

    renderCategories();
    syncSummary();
  }

  function applyCatalog(data) {
    const saved = data.settings || null;

    if (data.wooCategories) {
      replaceWooCategories(data.wooCategories);
    }

    buildTree(data.categories || []);

    catalog.selected = new Set(
      saved
        ? saved.categories.filter(function (id) {
            return catalog.nodes.has(id);
          })
        : [],
    );
    catalog.woo = {};
    catalog.fields = data.fields || [];
    catalog.available = data.available || [];
    catalog.suggestions = data.suggestions || [];
    catalog.gaps = data.gaps || [];
    catalog.savedMap = saved && saved.fields && Object.keys(saved.fields).length ? saved.fields : null;
    catalog.discovery = data.discovery === "ready" ? "ready" : "kept";
    catalog.source = data.source || "";
    catalog.needs = data.needs || null;
    catalog.expanded = new Set();
    catalog.opened = new Set();
    catalog.collapsed = new Set();

    if (saved && saved.woo) {
      Object.keys(saved.woo).forEach(function (id) {
        if (catalog.nodes.has(id) && wooNames[saved.woo[id]]) {
          catalog.woo[id] = Number(saved.woo[id]);
        }
      });
    }

    catalog.selected.forEach(function (id) {
      const node = catalog.nodes.get(id);

      if (node) {
        assignWooMatch(node);
      }
    });

    catalog.variations = copyVariations(saved && saved.variations);
    applyFieldTargets(saved ? saved.fields : null);
    applyMargins(data.margins || {});
    applyArticles(data.articles || []);

    catalog.loaded = true;

    renderCategories();
    renderFields();
    syncCatalogPreview();

    const baseline = proposedCategorySource();

    if (baseline && !catalog.categoryViews[baseline]) {
      rememberCategoryView(baseline);
    }

    if ("brands" === currentTab) {
      loadBrands();
    }
  }

  // Margins stay in the shop; the server knows only the choice.
  function applyMargins(margins) {
    const pricing = margins.pricing || {};

    const split =
      margins.brand_categories && "object" === typeof margins.brand_categories
        ? margins.brand_categories
        : {};

    catalog.catMargins = textMap(margins.categories);
    catalog.brandMargins = textMap(margins.brands);
    catalog.articleMargins = textMap(margins.articles);
    catalog.brandCatMargins = {};

    Object.keys(split).forEach(function (brand) {
      catalog.brandCatMargins[brand] = textMap(split[brand]);
    });

    // A brand with margins in its categories starts open down to them, so they show.
    catalog.brandOpen = new Set(Object.keys(catalog.brandCatMargins));
    catalog.brandCatOpen = new Map();

    catalog.brandOpen.forEach(function (brand) {
      const open = new Set();

      Object.keys(catalog.brandCatMargins[brand]).forEach(function (id) {
        for (let at = catalog.nodes.get(id); at && at.parent; at = at.parent) {
          open.add(at.parent.id);
        }
      });

      catalog.brandCatOpen.set(brand, open);
    });

    pricingCard
      .querySelectorAll("[data-cbc-pricing]")
      .forEach(function (input) {
        const value = pricing[input.dataset.cbcPricing];

        input.value =
          null === value || undefined === value ? "" : String(value);
      });

    setRounding(pricing.rounding || "");
  }

  function textMap(values) {
    const out = {};

    Object.keys(values && "object" === typeof values ? values : {}).forEach(
      function (key) {
        out[key] = String(values[key]);
      },
    );

    return out;
  }

  function setRounding(value) {
    const dropdown = pricingCard.querySelector(".cdc-dropdown");
    const input = dropdown.querySelector('input[type="hidden"]');
    const text = dropdown.querySelector(".cdc-dropdown__trigger-text");
    let chosen = null;

    dropdown
      .querySelectorAll(".cdc-dropdown__option")
      .forEach(function (option) {
        const on = option.dataset.value === value;

        option.classList.toggle("is-selected", on);
        option.setAttribute("aria-selected", on ? "true" : "false");
        chosen = on ? option : chosen;
      });

    input.value = chosen ? value : "";
    text.textContent = (
      chosen || dropdown.querySelector(".cdc-dropdown__option")
    ).textContent.trim();
  }

  function pricingValue(key) {
    const input = pricingCard.querySelector('[data-cbc-pricing="' + key + '"]');

    return input ? input.value.trim() : "";
  }

  // The margin a category without its own takes: its parent's, or the supplier's, or the one from Postavke.
  function defaultMargin() {
    const own = pricingValue("margin");

    return "" !== own
      ? { value: own, from: texts.fromSupplier }
      : { value: String(settings.margin || 0), from: texts.fromSettings };
  }

  function syncMarginHints() {
    const base = defaultMargin().value;

    catalog.order.forEach(function (node) {
      const parent = node.parent ? node.parent.margin : base;
      const own = catalog.catMargins[node.id];

      node.margin = undefined !== own ? own : parent;

      if (node.marginInput) {
        node.marginInput.placeholder = parent;
      }
    });
  }

  function knownCategories(map) {
    const out = {};

    Object.keys(map).forEach(function (id) {
      if (catalog.nodes.has(id)) {
        out[id] = map[id];
      }
    });

    return out;
  }

  function marginsForSave() {
    const brands = {};
    const brandCategories = {};

    Object.keys(catalog.brandMargins).forEach(function (brand) {
      brands[brand] = catalog.brandMargins[brand];
    });

    Object.keys(catalog.brandCatMargins).forEach(function (brand) {
      const kept = knownCategories(catalog.brandCatMargins[brand]);

      if (Object.keys(kept).length) {
        brandCategories[brand] = kept;
      }
    });

    return {
      pricing: {
        margin: pricingValue("margin"),
        min_profit: pricingValue("min_profit"),
        vat: pricingValue("vat"),
        rounding: pricingCard.querySelector("#cbc_supplier_rounding").value,
      },
      categories: knownCategories(catalog.catMargins),
      brands: brands,
      brand_categories: brandCategories,
      articles: Object.assign({}, catalog.articleMargins),
    };
  }

  function setMargin(map, key, value) {
    const text = String(value).trim();

    if ("" === text) {
      delete map[key];
    } else {
      map[key] = text;
    }
  }

  pricingCard.addEventListener("input", function (e) {
    if (e.target.matches('[data-cbc-pricing="margin"]') && catalog.loaded) {
      syncMarginHints();
    }

    syncSummary();
  });

  pricingCard.addEventListener("click", function (e) {
    if (!e.target.closest(".cdc-dropdown__option")) {
      return;
    }

    window.setTimeout(syncSummary, 0);
  });

  // ---------------------------------------------------------------------------
  // Step 3: category tree
  // ---------------------------------------------------------------------------

  function buildTree(rows) {
    const nodes = new Map();
    const roots = [];
    const order = [];
    const seen = new Set();

    rows.forEach(function (row) {
      nodes.set(row[0], {
        id: row[0],
        parentId: row[1],
        name: row[2],
        key: normalize(row[2]),
        own: row[3],
        ownAvail: row[4],
        ownRequested: row[5] || 0,
        total: row[3],
        avail: row[4],
        requested: row[5] || 0,
        children: [],
        parent: null,
        depth: 0,
      });
    });

    nodes.forEach(function (node) {
      const parent = node.parentId ? nodes.get(node.parentId) : null;

      if (parent && parent !== node) {
        parent.children.push(node);
      } else {
        roots.push(node);
      }
    });

    function walk(list, depth, parent) {
      list.sort(function (a, b) {
        return collator.compare(a.name, b.name);
      });

      list.forEach(function (node) {
        if (seen.has(node)) {
          return;
        }

        seen.add(node);
        node.depth = depth;
        node.parent = parent;
        order.push(node);
        walk(node.children, depth + 1, node);
      });
    }

    walk(roots, 0, null);

    // Categories caught in a parent loop never hang under a root; they become roots.
    nodes.forEach(function (node) {
      if (!seen.has(node)) {
        node.children = node.children.filter(function (child) {
          return !seen.has(child);
        });
        roots.push(node);
        walk([node], 0, null);
      }
    });

    for (let i = order.length - 1; i >= 0; i--) {
      const node = order[i];

      if (node.parent) {
        node.parent.total += node.total;
        node.parent.avail += node.avail;
        node.parent.requested += node.requested;
      }
    }

    catalog.nodes = nodes;
    catalog.order = order;
    catalog.roots = roots.filter(function (node) {
      return null === node.parent;
    });
  }

  function treeToggle(branch, open, labels) {
    return branch
      ? '<button type="button" class="cdc-tree-toggle" aria-expanded="' +
          (open ? "true" : "false") +
          '" aria-label="' +
          esc(open ? labels[1] : labels[0]) +
          '">' +
          CHEVRON +
          "</button>"
      : '<span class="cdc-tree-toggle is-leaf" aria-hidden="true"></span>';
  }

  function categoryRow(node) {
    const branch = node.children.length > 0;
    const toggle = treeToggle(branch, false, [texts.open, texts.close]);

    return (
      '<tr data-cat-id="' +
      esc(node.id) +
      '" data-depth="' +
      node.depth +
      '" class="' +
      (branch ? "is-tree-branch" : "is-tree-leaf") +
      '" hidden>' +
      '<td class="cdc-data-table__checkbox"><input type="checkbox" data-cat-check aria-label="' +
      esc(node.name) +
      '"></td>' +
      '<td class="cdc-data-table__name"><div class="cdc-tree-cell" style="--cdc-depth: ' +
      node.depth +
      '">' +
      toggle +
      '<span class="cdc-tree-label">' +
      esc(node.name) +
      "</span></div></td>" +
      '<td class="cdc-data-table__products">' +
      (catalog.partial
        ? esc(texts.catalogCounting)
        : count(node.total) +
          (node.total > 0
            ? '<span class="cdc-category-table__avail">' +
              count(node.avail) +
              " " +
              esc(texts.available) +
              "</span>"
            : "")) +
      "</td>" +
      '<td class="cdc-data-table__type"><div class="cdc-dropdown" data-woo-picker hidden>' +
      '<button type="button" class="cdc-dropdown__trigger is-empty" aria-haspopup="listbox" aria-expanded="false">' +
      '<span class="cdc-dropdown__trigger-text">' +
      esc(texts.auto) +
      "</span>" +
      CHEVRON +
      "</button></div></td>" +
      '<td class="cdc-data-table__mapping">' +
      marginInput(
        "data-cat-margin",
        catalog.catMargins[node.id],
        node.name,
        true,
      ) +
      "</td>" +
      "</tr>"
    );
  }

  function marginInput(attribute, value, name, hidden) {
    return (
      '<div class="cdc-form-input-group"' +
      (hidden ? " hidden" : "") +
      ">" +
      '<input type="number" class="cdc-form-input" min="0" step="any" ' +
      attribute +
      ' value="' +
      esc(undefined === value ? "" : value) +
      '" aria-label="' +
      esc(texts.margin + ": " + name) +
      '">' +
      '<span class="cdc-form-input-suffix">%</span></div>'
    );
  }

  function categoryGuess() {
    const suggestion = (catalog.suggestions || []).filter(function (item) {
      return "category" === item.target && "matched" === item.status;
    })[0];

    if (suggestion) {
      return suggestion.field;
    }

    const guess = sourceChoices().filter(function (field) {
      return /categor|kategor|group|grupa|tree/i.test((field.key || "") + " " + (field.label || ""));
    })[0];

    return guess ? guess.key : "";
  }

  function proposedCategorySource() {
    const current = sourceForTarget("category");

    if (current) {
      return current.stored || current.key;
    }

    return categoryGuess();
  }

  function categoryOption(field, current) {
    const stored = current && (field.key === current.stored || foldKey(field.key) === foldKey(current.stored));
    const value = stored ? current.stored : field.key;

    return '<li class="cdc-dropdown__option' + (stored ? " is-selected" : "") + '" role="option" tabindex="-1" data-category-value="' + esc(value) + '"><span class="cdc-field-option__name">' + esc(field.label || field.key) + "</span>" + (field.sample ? '<span class="cdc-field-option__sample">' + esc(field.sample) + "</span>" : "") + "</li>";
  }

  function renderCategorySource() {
    const mount = document.getElementById("cbc-category-source-field");
    const sample = document.getElementById("cbc-category-source-sample");

    if (!mount) {
      return;
    }

    const current = sourceForTarget("category");
    const selected = proposedCategorySource();

    if (!current && selected && !catalog.categorySeeded) {
      catalog.categorySeeded = true;
      catalog.targets[selected] = "category";
    }

    const chosen = sourceForTarget("category");
    const label = chosen ? chosen.label : "Odaberi polje";
    let menu = '<li class="cdc-dropdown__search"><input type="search" data-category-search placeholder="Traži polje" aria-label="Traži polje"></li>';

    menu += groupedFieldMenu("category", function (field) {
      return categoryOption(field, chosen);
    });

    mount.innerHTML =
      '<div class="cdc-dropdown' + (chosen ? "" : " is-empty") + '" data-category-picker>' +
      '<button type="button" class="cdc-dropdown__trigger' + (chosen ? "" : " is-empty") + '" aria-haspopup="listbox" aria-expanded="false" aria-label="Izvor kategorija">' +
      '<span class="cdc-dropdown__trigger-text">' + esc(label) + "</span>" + CHEVRON +
      '</button><ul class="cdc-dropdown__menu" role="listbox">' + menu + "</ul></div>";

    if (sample) {
      sample.textContent = chosen && chosen.sample ? chosen.sample : "";
    }

    const empty = catalog.loaded && !catalog.order.length;

    setCategoryNote(catalog.categoryWarning || (empty ? "Dobavljač nema kategorije. Svi proizvodi mogu ući u jednu WooCommerce kategoriju." : ""));
  }

  function setCategoryNote(text) {
    const note = document.getElementById("cbc-category-source-note");

    if (!note) {
      return;
    }

    note.hidden = !text;
    note.textContent = text || "";
  }

  function rememberCategoryView(field) {
    if (!field) {
      return;
    }

    const names = {};
    const rows = [];

    catalog.nodes.forEach(function (node) {
      names[node.id] = node.name;
      rows.push([node.id, node.parentId || "", node.name, node.own, node.ownAvail, node.ownRequested || 0]);
    });

    catalog.categoryViews[field] = {
      rows: rows,
      selected: Array.from(catalog.selected),
      woo: Object.assign({}, catalog.woo),
      margins: Object.assign({}, catalog.catMargins),
      names: names,
    };
  }

  function restoreCategoryView(field) {
    const saved = catalog.categoryViews[field];

    if (!saved) {
      return;
    }

    buildTree(saved.rows || []);
    catalog.selected = new Set((saved.selected || []).filter(function (id) {
      return catalog.nodes.has(id);
    }));
    catalog.woo = Object.assign({}, saved.woo || {});
    catalog.catMargins = Object.assign({}, saved.margins || {});
    catalog.categoryWarning = "";
    renderCategories();
    syncSummary();
  }

  function showCategoryBusy() {
    if (!catalogBusy || !catalogMain) {
      return;
    }

    catalogMain.classList.add("is-loading");
    catalogBusy.hidden = false;

    if (catalogStatus) {
      catalogStatus.textContent = "Pripremam kategorije…";
    }

    if (catalogFill) {
      catalogFill.style.width = "40%";
    }

    if (catalogPct) {
      catalogPct.textContent = "";
    }
  }

  function adoptCategoryField(field, rows, previous) {
    const before = catalog.categoryViews[previous] || null;
    const byName = new Map();

    buildTree(rows || []);
    catalog.selected = new Set();

    catalog.nodes.forEach(function (node) {
      const key = normalize(node.name);

      if (!byName.has(key)) {
        byName.set(key, []);
      }

      byName.get(key).push(node);
    });

    const nextWoo = {};
    const nextMargins = {};
    let ambiguous = false;

    function keep(from, to) {
      catalog.selected.add(to);

      if (before.woo[from]) {
        nextWoo[to] = before.woo[from];
      }

      if (undefined !== before.margins[from] && "" !== before.margins[from]) {
        nextMargins[to] = before.margins[from];
      }
    }

    if (before) {
      before.selected.forEach(function (id) {
        if (catalog.nodes.has(id)) {
          keep(id, id);
          return;
        }

        const hits = byName.get(normalize(before.names[id] || "")) || [];

        if (1 === hits.length) {
          keep(id, hits[0].id);
        } else {
          ambiguous = true;
        }
      });
    }

    catalog.woo = nextWoo;
    catalog.catMargins = nextMargins;
    catalog.categoryWarning = ambiguous
      ? "Nove kategorije se ne poklapaju jednoznačno s postojećim odabirom. Provjeri odabir i marže prije spremanja."
      : "";
    renderCategories();
    syncSummary();
  }

  function selectCategoryField(next) {
    const current = sourceForTarget("category");
    const previous = current ? current.stored || current.key : "";

    if (!next || next === previous) {
      return;
    }

    rememberCategoryView(previous || proposedCategorySource());
    applyGuidedChoice("category", next);

    const token = ++catalog.categoryToken;

    if (catalog.categoryViews[next] && catalog.categoryViews[next].rows) {
      hideCatalogBusy();
      restoreCategoryView(next);
      return;
    }

    catalog.categoryWarning = "";
    renderCategorySource();
    showCategoryBusy();

    const body = new FormData();
    body.set("action", "cbc_category_field");
    body.set("cbc_supplier", catalog.supplier);
    body.set("field", next);

    post(body).then(function (result) {
      if (token !== catalog.categoryToken) {
        return;
      }

      hideCatalogBusy();

      if (!result || !result.success) {
        catalog.categoryWarning = (result && result.data && result.data.message) || "Kategorije ovog polja nisu spremne.";
        applyGuidedChoice("category", previous);
        renderCategorySource();
        return;
      }

      adoptCategoryField(next, result.data.categories || [], previous);

      if (!catalog.order.length) {
        catalog.categoryWarning = result.data.empty ? "" : "Kategorije ovog polja nisu spremne.";
        renderCategorySource();
      }
    }).catch(function () {
      if (token !== catalog.categoryToken) {
        return;
      }

      hideCatalogBusy();
      catalog.categoryWarning = "Kategorije ovog polja nisu spremne.";
      applyGuidedChoice("category", previous);
      renderCategorySource();
    });
  }

  function renderCategories() {
    closeWooMenu();
    renderCategorySource();

    if (!catalog.order.length) {
      catRows.innerHTML = emptyRow(5, catalog.loaded ? "Nema kategorija dobavljača. Svi proizvodi ulaze u odabranu WooCommerce kategoriju." : texts.noMatches);
      updateCatCount();
      return;
    }

    catRows.innerHTML =
      catalog.order.map(categoryRow).join("") +
      '<tr class="cdc-categories__empty-row" data-cat-empty hidden><td colspan="5">' +
      esc(texts.noMatches) +
      "</td></tr>";

    const rows = catRows.querySelectorAll("tr[data-cat-id]");

    catalog.order.forEach(function (node, i) {
      node.row = rows[i];
      node.check = rows[i].querySelector("[data-cat-check]");
      node.toggle = rows[i].querySelector("button.cdc-tree-toggle");
      node.picker = rows[i].querySelector("[data-woo-picker]");
      node.trigger = node.picker.querySelector(".cdc-dropdown__trigger");
      node.triggerText = node.picker.querySelector(
        ".cdc-dropdown__trigger-text",
      );
      node.marginInput = rows[i].querySelector("[data-cat-margin]");
      node.marginBox = node.marginInput.parentNode;
      node.visible = false;
    });

    syncMarginHints();
    applyVisibility();
    syncChecks();
  }

  function nodeOf(el) {
    const row = el.closest("tr[data-cat-id]");

    return row ? catalog.nodes.get(row.dataset.catId) : null;
  }

  function searchTerm() {
    return normalize(catSearch.value.trim());
  }

  // Matches and their ancestors, so every hit shows with its full path.
  function matchPath(term, showEmpty) {
    const path = new Set();

    catalog.order.forEach(function (node) {
      if ((showEmpty || node.total > 0) && -1 !== node.key.indexOf(term)) {
        for (let at = node; at && !path.has(at); at = at.parent) {
          path.add(at);
        }
      }
    });

    return path;
  }

  function applyVisibility() {
    const showEmpty = catEmpty.checked;
    const term = searchTerm();
    const path = term ? matchPath(term, showEmpty) : null;
    const open = term ? catalog.opened : catalog.expanded;
    let shown = 0;

    catalog.order.forEach(function (node) {
      const parent = node.parent;
      const parentOpen = !!parent && parent.visible && open.has(parent.id);
      let visible = showEmpty || node.total > 0;

      if (visible && path) {
        visible =
          (path.has(node) && !(parent && catalog.collapsed.has(parent.id))) ||
          parentOpen;
      } else if (visible) {
        visible = !parent || parentOpen;
      }

      node.visible = visible;

      if (node.row.hidden === visible) {
        node.row.hidden = !visible;
      }

      if (visible) {
        shown++;
      }
    });

    catalog.order.forEach(function (node) {
      if (!node.toggle) {
        return;
      }

      const hasKids = node.children.some(function (child) {
        return showEmpty || child.total > 0;
      });
      const open = node.children.some(function (child) {
        return child.visible;
      });

      node.toggle.classList.toggle("is-leaf", !hasKids);
      node.toggle.setAttribute("aria-expanded", open ? "true" : "false");
      node.toggle.setAttribute("aria-label", open ? texts.close : texts.open);
    });

    const empty = catRows.querySelector("[data-cat-empty]");

    if (empty) {
      empty.hidden = shown > 0;
    }
  }

  function toggleNode(node) {
    const open = node.children.some(function (child) {
      return child.visible;
    });

    if (!searchTerm()) {
      catalog.expanded[open ? "delete" : "add"](node.id);
    } else if (open) {
      catalog.opened.delete(node.id);
      catalog.collapsed.add(node.id);
    } else {
      catalog.opened.add(node.id);
      catalog.collapsed.delete(node.id);
    }

    applyVisibility();
  }

  function trackExclusion(node, on) {
    if (!catalog.followAll) {
      return;
    }

    const stack = [node];

    while (stack.length) {
      const at = stack.pop();

      if (on) {
        catalog.excluded.delete(at.id);
      } else {
        catalog.excluded.add(at.id);
      }

      Array.prototype.push.apply(stack, at.children);
    }
  }

  function setSubtree(node, on) {
    const stack = [node];

    while (stack.length) {
      const at = stack.pop();

      if (on) {
        catalog.selected.add(at.id);
        assignWooMatch(at);
      } else {
        catalog.selected.delete(at.id);
      }

      Array.prototype.push.apply(stack, at.children);
    }
  }

  // A category counts as fully chosen when every category with products under it is chosen.
  function fullySelected(node) {
    return node.cnt > 0 ? node.sel === node.cnt : node.allSel === node.allN;
  }

  function syncChecks() {
    const order = catalog.order;
    let total = 0;
    let chosen = 0;

    for (let i = order.length - 1; i >= 0; i--) {
      const node = order[i];
      const mine = catalog.selected.has(node.id);

      node.cnt = node.own > 0 ? 1 : 0;
      node.sel = node.own > 0 && mine ? 1 : 0;
      node.allN = 1;
      node.allSel = mine ? 1 : 0;

      node.children.forEach(function (child) {
        node.cnt += child.cnt;
        node.sel += child.sel;
        node.allN += child.allN;
        node.allSel += child.allSel;
      });

      // A branch without own products is chosen exactly when all of its products are.
      if (0 === node.own && node.cnt > 0 && (node.sel === node.cnt) !== mine) {
        if (mine) {
          catalog.selected.delete(node.id);
          node.allSel--;
        } else {
          catalog.selected.add(node.id);
          node.allSel++;
        }
      }
    }

    order.forEach(function (node) {
      const full = fullySelected(node);
      const some = node.cnt > 0 ? node.sel > 0 : node.allSel > 0;

      node.check.checked = full;
      node.check.indeterminate = !full && some;
      node.row.classList.toggle("is-selected", some);
      node.picker.hidden = !some;
      node.marginBox.hidden = !some;

      if (some) {
        syncWooTrigger(node);
      } else if (wooNode === node) {
        closeWooMenu();
      }
    });

    catalog.roots.forEach(function (node) {
      total += node.cnt;
      chosen += node.sel;
    });

    catCheckAll.checked = total > 0 && chosen === total;
    catCheckAll.indeterminate = chosen > 0 && chosen < total;

    updateCatCount();
    syncSummary();
  }

  function selection() {
    const out = { categories: 0, products: 0, available: 0, requested: 0 };

    catalog.selected.forEach(function (id) {
      const node = catalog.nodes.get(id);

      if (node && node.own > 0) {
        out.categories++;
        out.products += node.own;
        out.available += node.ownAvail;
        out.requested += node.ownRequested;
      }
    });

    return out;
  }

  function updateCatCount() {
    const chosen = selection();

    catCount.textContent = catalog.partial
      ? "Odabrano: " +
        count(chosen.categories || catalog.selected.size) +
        " " +
        plural(
          catalog.selected.size,
          "kategorija",
          "kategorije",
          "kategorija",
        ) +
        " · " +
        texts.catalogCounting
      : "Odabrano: " +
        count(chosen.categories) +
        " " +
        plural(chosen.categories, "kategorija", "kategorije", "kategorija") +
        " · " +
        count(chosen.products) +
        " " +
        plural(chosen.products, "artikl", "artikla", "artikala") +
        " (" +
        stockHint(chosen.available, chosen.requested) +
        ")";
  }

  catRows.addEventListener("click", function (e) {
    const toggle = e.target.closest("button.cdc-tree-toggle");
    const node = nodeOf(e.target);

    if (!node) {
      return;
    }

    if (toggle && !toggle.classList.contains("is-leaf")) {
      e.preventDefault();
      toggleNode(node);
      return;
    }

    if (e.target.closest("[data-woo-picker] .cdc-dropdown__trigger")) {
      e.preventDefault();
      openWooMenu(node);
    }
  });

  catRows.addEventListener("input", function (e) {
    const node = e.target.matches("[data-cat-margin]")
      ? nodeOf(e.target)
      : null;

    if (node) {
      setMargin(catalog.catMargins, node.id, e.target.value);
      syncMarginHints();
      syncSummary();
    }
  });

  catRows.addEventListener("change", function (e) {
    if (!e.target.matches("[data-cat-check]")) {
      return;
    }

    const node = nodeOf(e.target);

    if (node) {
      const on = !fullySelected(node);

      setSubtree(node, on);
      trackExclusion(node, on);
      syncChecks();
    }
  });

  catCheckAll.addEventListener("change", function () {
    const term = searchTerm();
    const targets = term
      ? catalog.order.filter(function (node) {
          return node.visible && -1 !== node.key.indexOf(term);
        })
      : catalog.roots;
    const on = !targets.every(fullySelected);

    catalog.followAll = on && catalog.partial && "" === term;

    if (!catalog.followAll) {
      catalog.excluded.clear();
    }

    targets.forEach(function (node) {
      setSubtree(node, on);
      trackExclusion(node, on);
    });

    syncChecks();
  });

  catSearch.addEventListener("input", function () {
    catalog.opened.clear();
    catalog.collapsed.clear();

    if (catalog.loaded) {
      applyVisibility();
    }
  });

  catEmpty.addEventListener("change", function () {
    if (catalog.loaded) {
      applyVisibility();
    }
  });

  const categorySource = document.getElementById("cbc-category-source");

  if (categorySource) {
    categorySource.addEventListener("click", function (e) {
      const dropdown = categorySource.querySelector("[data-category-picker]");
      const trigger = e.target.closest(".cdc-dropdown__trigger");
      const option = e.target.closest("[data-category-value]");

      if (!dropdown) {
        return;
      }

      if (trigger) {
        e.preventDefault();
        e.stopPropagation();
        const wasOpen = dropdown.classList.contains("is-open");

        closeFieldMenus();
        closeWooMenu();

        if (window.cbcDropdown) {
          window.cbcDropdown.close(dropdown);
        }

        if (!wasOpen) {
          dropdown.classList.add("is-open");
          trigger.setAttribute("aria-expanded", "true");

          if (window.cbcDropdown) {
            window.cbcDropdown.place(dropdown);
          }

          const search = dropdown.querySelector("[data-category-search]");

          if (search) {
            search.focus();
          }
        }

        return;
      }

      if (!option || option.classList.contains("is-header")) {
        return;
      }

      e.preventDefault();

      if (window.cbcDropdown) {
        window.cbcDropdown.close(dropdown);
      }

      selectCategoryField(option.getAttribute("data-category-value") || "");
    });

    categorySource.addEventListener("input", function (e) {
      if (!e.target.matches("[data-category-search]")) {
        return;
      }

      const query = e.target.value.trim().toLowerCase();
      const menu = e.target.closest(".cdc-dropdown__menu");

      if (!menu) {
        return;
      }

      menu.querySelectorAll(".cdc-dropdown__option").forEach(function (option) {
        if (option.classList.contains("is-header")) {
          return;
        }

        option.hidden = !!query && (option.textContent || "").toLowerCase().indexOf(query) < 0;
      });

      menu.querySelectorAll(".cdc-dropdown__option.is-header").forEach(function (header) {
        let next = header.nextElementSibling;
        let visible = false;

        while (next && !next.classList.contains("is-header")) {
          if (!next.hidden && next.classList.contains("cdc-dropdown__option")) {
            visible = true;
          }

          next = next.nextElementSibling;
        }

        header.hidden = !visible;
      });
    });
  }

  // ---------------------------------------------------------------------------
  // Step 3: one WooCommerce category menu, moved into the row that opens it
  // ---------------------------------------------------------------------------

  function replaceWooCategories(rows) {
    wooCategories.splice(0, wooCategories.length);

    rows.forEach(function (row) {
      wooCategories.push(row);
    });

    indexWooCategories();
    wooMenu = null;
  }

  function wooOptionChildren(parentId) {
    return Array.prototype.slice.call(
      wooMenu.querySelectorAll(
        '.cdc-dropdown__option[data-parent="' + parentId + '"]',
      ),
    );
  }

  function setWooBranch(option, open) {
    const toggle = option.querySelector("button.cdc-tree-toggle");
    const id = option.dataset.value;

    if (!toggle || !id) {
      return;
    }

    toggle.setAttribute("aria-expanded", open ? "true" : "false");
    toggle.setAttribute("aria-label", open ? texts.close : texts.open);

    wooOptionChildren(id).forEach(function (child) {
      child.hidden = !open;

      if (!open && child.classList.contains("is-tree-branch")) {
        setWooBranch(child, false);
      }
    });
  }

  function collapseWooTree() {
    if (!wooMenu) {
      return;
    }

    wooMenu
      .querySelectorAll(".cdc-dropdown__option[data-depth]")
      .forEach(function (option) {
        option.hidden = parseInt(option.dataset.depth, 10) > 0;

        if (option.classList.contains("is-tree-branch")) {
          const toggle = option.querySelector("button.cdc-tree-toggle");

          if (toggle) {
            toggle.setAttribute("aria-expanded", "false");
            toggle.setAttribute("aria-label", texts.open);
          }
        }
      });
  }

  function expandWooPath(value) {
    const selected = wooMenu.querySelector(
      '.cdc-dropdown__option[data-value="' + value + '"]',
    );

    if (!selected) {
      return;
    }

    const path = [];
    let parent = selected.dataset.parent;

    while (parent) {
      const option = wooMenu.querySelector(
        '.cdc-dropdown__option[data-value="' + parent + '"]',
      );

      if (!option) {
        break;
      }

      path.unshift(option);
      parent = option.dataset.parent;
    }

    path.forEach(function (option) {
      setWooBranch(option, true);
    });
  }

  function placeWooMenu() {
    if (wooNode && window.cbcDropdown) {
      window.cbcDropdown.place(wooNode.picker);
    }
  }

  function wooSearchInput() {
    return wooMenu
      ? wooMenu.querySelector(".cdc-dropdown__search input")
      : null;
  }

  function wooSearchTerm() {
    const input = wooSearchInput();

    return input ? normalize(input.value.trim()) : "";
  }

  function wooOptionLabel(option) {
    const label = option.querySelector(".cdc-dropdown__option-label");

    return normalize((label ? label.textContent : option.textContent).trim());
  }

  // A query shows each hit with its parents. An empty query restores the closed tree.
  function applyWooSearch() {
    if (!wooMenu || !wooNode) {
      return;
    }

    const term = wooSearchTerm();
    const empty = wooMenu.querySelector(".cdc-dropdown__empty");
    const auto = wooMenu.querySelector('.cdc-dropdown__option[data-value="0"]');
    const options = Array.prototype.slice.call(
      wooMenu.querySelectorAll(".cdc-dropdown__option[data-depth]"),
    );

    if (!term) {
      if (empty) {
        empty.hidden = true;
      }

      collapseWooTree();

      if (auto) {
        auto.hidden = !!wooMatch(wooNode);
      }

      const value = String(catalog.woo[wooNode.id] || 0);

      if ("0" !== value) {
        expandWooPath(value);
      }

      return;
    }

    const hits = new Set();

    options.forEach(function (option) {
      if (-1 !== wooOptionLabel(option).indexOf(term)) {
        hits.add(option.dataset.value);
      }
    });

    const shown = new Set(hits);

    options.forEach(function (option) {
      if (!hits.has(option.dataset.value)) {
        return;
      }

      let parent = option.dataset.parent;

      while (parent && !shown.has(parent)) {
        shown.add(parent);

        const ancestor = wooMenu.querySelector(
          '.cdc-dropdown__option[data-value="' + parent + '"]',
        );

        parent = ancestor ? ancestor.dataset.parent : "";
      }
    });

    options.forEach(function (option) {
      const on = shown.has(option.dataset.value);

      option.hidden = !on;

      if (!option.classList.contains("is-tree-branch")) {
        return;
      }

      const toggle = option.querySelector("button.cdc-tree-toggle");
      const open =
        on &&
        wooOptionChildren(option.dataset.value).some(function (child) {
          return shown.has(child.dataset.value);
        });

      if (toggle) {
        toggle.setAttribute("aria-expanded", open ? "true" : "false");
        toggle.setAttribute("aria-label", open ? texts.close : texts.open);
      }
    });

    if (auto) {
      auto.hidden = true;
    }

    if (empty) {
      empty.hidden = hits.size > 0;
    }
  }

  function buildWooMenu() {
    const menu = document.createElement("ul");
    const stack = [];
    let html =
      '<li class="cdc-dropdown__search" role="presentation">' +
      '<div class="cdc-search">' +
      '<input type="search" placeholder="Pretraži kategorije..." autocomplete="off" aria-label="Pretraži kategorije">' +
      '<button type="button" class="cdc-button" tabindex="-1" aria-hidden="true">' +
      '<svg viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">' +
      '<path d="M15.7955 15.8111L21 21M18 10.5C18 14.6421 14.6421 18 10.5 18C6.35786 18 3 14.6421 3 10.5C3 6.35786 6.35786 3 10.5 3C14.6421 3 18 6.35786 18 10.5Z" stroke="#000000" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"></path>' +
      "</svg></button></div></li>" +
      '<li class="cdc-dropdown__empty" hidden>Nema kategorija.</li>' +
      '<li class="cdc-dropdown__option is-parent" role="option" data-value="0" title="' +
      esc(texts.autoHint) +
      '">' +
      esc(texts.auto) +
      "</li>";

    wooCategories.forEach(function (row, i) {
      const id = row[0];
      const depth = row[1];
      const next = wooCategories[i + 1];
      const branch = !!(next && next[1] > depth);
      const kind = branch ? "is-tree-branch" : "is-tree-leaf";

      while (stack.length > depth) {
        stack.pop();
      }

      const parent = depth > 0 && stack.length ? stack[stack.length - 1] : "";

      stack[depth] = id;

      html +=
        '<li class="cdc-dropdown__option ' +
        kind +
        (depth > 0 ? " is-child" : "") +
        '" role="option" data-value="' +
        id +
        '" data-depth="' +
        depth +
        '"' +
        (parent ? ' data-parent="' + parent + '"' : "") +
        ' style="--cdc-depth: ' +
        depth +
        '"' +
        (depth > 0 ? " hidden" : "") +
        ">" +
        treeToggle(branch, false, [texts.open, texts.close]) +
        '<span class="cdc-dropdown__option-label">' +
        esc(row[2]) +
        "</span></li>";
    });

    menu.className = "cdc-dropdown__menu";
    menu.setAttribute("role", "listbox");
    menu.innerHTML = html;

    const search = menu.querySelector(".cdc-dropdown__search input");

    if (search) {
      search.addEventListener("input", function () {
        applyWooSearch();
        placeWooMenu();
      });
      search.addEventListener("keydown", function (e) {
        if ("Escape" === e.key) {
          return;
        }

        e.stopPropagation();

        if ("Enter" === e.key) {
          e.preventDefault();
        }
      });
      search.addEventListener("click", function (e) {
        e.stopPropagation();
      });
    }

    menu.addEventListener("click", function (e) {
      if (e.target.closest(".cdc-dropdown__search")) {
        return;
      }

      const toggle = e.target.closest("button.cdc-tree-toggle");
      const option = e.target.closest(".cdc-dropdown__option");

      if (!option || !wooNode) {
        return;
      }

      e.preventDefault();
      e.stopPropagation();

      if (toggle && !toggle.classList.contains("is-leaf")) {
        if (!wooSearchTerm()) {
          setWooBranch(option, toggle.getAttribute("aria-expanded") !== "true");
        }

        placeWooMenu();
        return;
      }

      const node = wooNode;
      const value = parseInt(option.dataset.value, 10) || 0;

      if (value) {
        catalog.woo[node.id] = value;
      } else {
        delete catalog.woo[node.id];
      }

      closeWooMenu();
      syncWooTrigger(node);
    });

    return menu;
  }

  function openWooMenu(node) {
    const again = wooNode === node;

    closeWooMenu();
    closeFieldMenus();

    if (again) {
      return;
    }

    const value = String(catalog.woo[node.id] || 0);

    wooMenu = wooMenu || buildWooMenu();

    const search = wooSearchInput();

    if (search) {
      search.value = "";
    }

    const empty = wooMenu.querySelector(".cdc-dropdown__empty");

    if (empty) {
      empty.hidden = true;
    }

    collapseWooTree();

    const auto = wooMenu.querySelector('.cdc-dropdown__option[data-value="0"]');

    if (auto) {
      auto.hidden = !!wooMatch(node);
    }

    wooMenu
      .querySelectorAll(".cdc-dropdown__option")
      .forEach(function (option) {
        const on = option.dataset.value === value;

        option.classList.toggle("is-selected", on);
        option.setAttribute("aria-selected", on ? "true" : "false");
      });

    if ("0" !== value) {
      expandWooPath(value);
    }

    node.picker.appendChild(wooMenu);
    node.picker.classList.add("is-open");
    node.trigger.setAttribute("aria-expanded", "true");
    wooNode = node;

    placeWooMenu();

    const selected = wooMenu.querySelector(".cdc-dropdown__option.is-selected");

    if (selected) {
      selected.scrollIntoView({ block: "nearest" });
    }

    if (search && "function" === typeof search.focus) {
      search.focus({ preventScroll: true });
    }
  }

  function closeWooMenu() {
    if (!wooNode) {
      return;
    }

    if (window.cbcDropdown) {
      window.cbcDropdown.close(wooNode.picker);
    } else {
      wooNode.picker.classList.remove("is-open");
      wooNode.trigger.setAttribute("aria-expanded", "false");
    }

    if (wooMenu && wooMenu.parentNode) {
      wooMenu.parentNode.removeChild(wooMenu);
    }

    wooNode = null;
  }

  function syncWooTrigger(node) {
    const term = catalog.woo[node.id] || 0;
    const text = term ? wooNames[term] : texts.auto;

    node.trigger.classList.toggle("is-empty", !term);
    node.trigger.title = term ? text : texts.autoHint;

    if (node.triggerText.textContent !== text) {
      node.triggerText.textContent = text;
    }
  }

  document.addEventListener("click", function (e) {
    if (wooNode && !e.target.closest("[data-woo-picker]")) {
      closeWooMenu();
    }

    if (!e.target.closest("[data-field-picker], [data-extra-source], [data-extra-target]")) {
      closeFieldMenus();
    }

    if (!e.target.closest("[data-category-picker]") && window.cbcDropdown) {
      const categoryPicker = document.querySelector("[data-category-picker].is-open");

      if (categoryPicker) {
        window.cbcDropdown.close(categoryPicker);
      }
    }

  });

  document.addEventListener("keydown", function (e) {
    const openMenu = fieldRows ? fieldRows.querySelector(".cdc-dropdown.is-open") : null;

    if (openMenu && ("ArrowDown" === e.key || "ArrowUp" === e.key || "Enter" === e.key)) {
      const options = Array.from(openMenu.querySelectorAll(".cdc-dropdown__option")).filter(function (option) {
        return !option.hidden && !option.classList.contains("is-header");
      });

      if ("Enter" === e.key) {
        const active = openMenu.querySelector(".cdc-dropdown__option.is-active");

        e.preventDefault();

        if (active) {
          active.click();
        }

        return;
      }

      if (!options.length) {
        return;
      }

      e.preventDefault();
      let index = options.findIndex(function (option) {
        return option.classList.contains("is-active");
      });

      index = "ArrowDown" === e.key ? Math.min(options.length - 1, index + 1) : Math.max(0, index - 1);
      options.forEach(function (option) {
        option.classList.remove("is-active");
      });
      options[index].classList.add("is-active");
      options[index].scrollIntoView({ block: "nearest" });
      return;
    }

    if ("Escape" !== e.key) {
      return;
    }

    if (wooNode) {
      const trigger = wooNode.trigger;

      closeWooMenu();
      trigger.focus();
      return;
    }

    closeFieldMenus();

    const categoryPicker = document.querySelector("[data-category-picker].is-open");

    if (categoryPicker && window.cbcDropdown) {
      window.cbcDropdown.close(categoryPicker);
    }
  });

  // Only chosen branches keep their WooCommerce category.
  function wooForSelection() {
    const out = {};

    Object.keys(catalog.woo).forEach(function (id) {
      const node = catalog.nodes.get(id);

      if (node && (node.sel > 0 || node.allSel > 0)) {
        out[id] = catalog.woo[id];
      }
    });

    return out;
  }

  // ---------------------------------------------------------------------------
  // Step 4: brands in the chosen categories
  // ---------------------------------------------------------------------------

  function loadBrands() {
    if (!catalog.loaded) {
      return;
    }

    const ids = [];

    catalog.selected.forEach(function (id) {
      const node = catalog.nodes.get(id);

      if (node && node.own > 0) {
        ids.push(id);
      }
    });

    const key = ids.slice().sort().join(",");

    if (catalog.brandsReady && key === catalog.brandsKey) {
      renderBrands();
      return;
    }

    const body = new FormData();
    const ticket = ++catalog.brandRequest;

    catalog.brandsReady = false;
    brandRows.innerHTML = emptyRow(brandCols, texts.loadingBrands);
    hideNotice(brandsError);
    updateBrandCount();

    body.set("action", "cbc_catalog_brands");
    body.set("cbc_supplier", catalog.supplier);
    body.set("categories", JSON.stringify(ids));

    post(body)
      .then(function (result) {
        if (ticket !== catalog.brandRequest) {
          return;
        }

        if (!result || !result.success) {
          brandRows.innerHTML = emptyRow(brandCols, "");
          showError(
            brandsError,
            result && result.data && result.data.message,
            false,
          );
          return;
        }

        catalog.brands = (result.data.brands || []).filter(function (brand) {
          return "" !== String(brand[0] || "").trim();
        });
        catalog.brandsKey = key;
        catalog.brandsReady = true;
        renderBrands();
      })
      .catch(function () {
        if (ticket === catalog.brandRequest) {
          brandRows.innerHTML = emptyRow(brandCols, "");
          showError(brandsError, texts.network, false);
        }
      });
  }

  function renderBrands() {
    if (!catalog.brands.length) {
      brandRows.innerHTML = emptyRow(brandCols, texts.noCategories);
      updateBrandCount();
      return;
    }

    brandRows.innerHTML =
      catalog.brands
        .map(function (brand, i) {
          const name = brand[0] || texts.noBrand;
          const branch = splitsByCategory(brand);
          const open = branch && catalog.brandOpen.has(brand[0]);

          return (
            '<tr data-brand-index="' +
            i +
            '" data-depth="0" class="' +
            (branch ? "is-tree-branch" : "is-tree-leaf") +
            '">' +
            '<td class="cdc-data-table__name"><div class="cdc-tree-cell">' +
            treeToggle(branch, open, [texts.openBrand, texts.closeBrand]) +
            '<span class="cdc-tree-label">' +
            esc(name) +
            "</span></div></td>" +
            '<td class="cdc-data-table__products">' +
            count(brand[1]) +
            "</td>" +
            '<td class="cdc-data-table__products">' +
            count(brand[2]) +
            "</td>" +
            (settings.brandMargin
              ? '<td class="cdc-data-table__mapping">' +
                marginInput(
                  "data-brand-margin",
                  catalog.brandMargins[brand[0]],
                  name,
                  false,
                ) +
                "</td>"
              : "") +
            "</tr>" +
            (open ? brandCategoryRows(brand, i) : "")
          );
        })
        .join("") +
      '<tr class="cdc-categories__empty-row" data-brand-empty hidden><td colspan="' +
      brandCols +
      '">' +
      esc(texts.noBrandMatches) +
      "</td></tr>";

    syncBrandHints();
    filterBrands();
    updateBrandCount();
  }

  function brandSplits(brand) {
    return Array.isArray(brand[4])
      ? brand[4]
      : Array.isArray(brand[3])
        ? brand[3]
        : [];
  }

  function brandRequested(brand) {
    return Array.isArray(brand[3]) ? 0 : brand[3] || 0;
  }

  function splitsByCategory(brand) {
    return !!settings.brandMargin && brandSplits(brand).length > 0;
  }

  // The brand's categories with their parents, in tree order, each with the brand's products under it.
  function brandTree(brand) {
    const counts = new Map();

    brandSplits(brand).forEach(function (part) {
      for (let node = catalog.nodes.get(part[0]); node; node = node.parent) {
        const at = counts.get(node.id) || [0, 0];

        at[0] += part[1];
        at[1] += part[2];
        counts.set(node.id, at);
      }
    });

    return catalog.order
      .filter(function (node) {
        return counts.has(node.id);
      })
      .map(function (node) {
        return {
          node: node,
          products: counts.get(node.id)[0],
          available: counts.get(node.id)[1],
        };
      });
  }

  // Like the categories tab: a brand opens on its top categories, each parent opens on its own.
  function brandCategoryRows(brand, index) {
    const own = catalog.brandCatMargins[brand[0]] || {};
    const name = brand[0] || texts.noBrand;
    const open = brandCatOpen(brand[0]);
    const items = brandTree(brand);
    const parents = new Set();

    items.forEach(function (item) {
      if (item.node.parent) {
        parents.add(item.node.parent.id);
      }
    });

    return items
      .map(function (item) {
        const branch = parents.has(item.node.id);

        return (
          '<tr data-brand-of="' +
          index +
          '" data-brand-cat="' +
          esc(item.node.id) +
          '" class="cdc-brand-table__category ' +
          (branch ? "is-tree-branch" : "is-tree-leaf") +
          '"' +
          (brandCatShown(item.node, open) ? "" : " hidden") +
          ">" +
          '<td class="cdc-data-table__name"><div class="cdc-tree-cell" style="--cdc-depth: ' +
          (item.node.depth + 1) +
          '">' +
          treeToggle(branch, open.has(item.node.id), [
            texts.open,
            texts.close,
          ]) +
          '<span class="cdc-tree-label">' +
          esc(item.node.name) +
          "</span></div></td>" +
          '<td class="cdc-data-table__products">' +
          count(item.products) +
          "</td>" +
          '<td class="cdc-data-table__products">' +
          count(item.available) +
          "</td>" +
          '<td class="cdc-data-table__mapping">' +
          marginInput(
            "data-brand-cat-margin",
            own[item.node.id],
            name + " · " + item.node.name,
            false,
          ) +
          "</td>" +
          "</tr>"
        );
      })
      .join("");
  }

  function brandCatOpen(brand) {
    if (!catalog.brandCatOpen.has(brand)) {
      catalog.brandCatOpen.set(brand, new Set());
    }

    return catalog.brandCatOpen.get(brand);
  }

  function brandCatShown(node, open) {
    for (let at = node.parent; at; at = at.parent) {
      if (!open.has(at.id)) {
        return false;
      }
    }

    return true;
  }

  function syncBrandCategories(index) {
    const brandRow = brandRows.querySelector(
      'tr[data-brand-index="' + index + '"]',
    );
    const open = brandCatOpen(catalog.brands[index][0]);

    brandRows
      .querySelectorAll('tr[data-brand-of="' + index + '"]')
      .forEach(function (row) {
        const node = catalog.nodes.get(row.dataset.brandCat);
        const toggle = row.querySelector("button.cdc-tree-toggle");

        row.hidden = brandRow.hidden || !node || !brandCatShown(node, open);

        if (toggle) {
          const on = open.has(row.dataset.brandCat);

          toggle.setAttribute("aria-expanded", on ? "true" : "false");
          toggle.setAttribute("aria-label", on ? texts.close : texts.open);
        }
      });
  }

  function toggleBrandCategory(row) {
    const open = brandCatOpen(catalog.brands[row.dataset.brandOf][0]);
    const id = row.dataset.brandCat;

    open[open.has(id) ? "delete" : "add"](id);
    syncBrandCategories(row.dataset.brandOf);
  }

  // What the brand gets in a category while its field is empty: the brand's margin in a parent
  // category, the brand's own margin, or the margin of the category itself.
  function brandHint(brand, node) {
    const own = catalog.brandCatMargins[brand] || {};

    for (let at = node.parent; at; at = at.parent) {
      if (undefined !== own[at.id]) {
        return own[at.id];
      }
    }

    if (undefined !== catalog.brandMargins[brand]) {
      return catalog.brandMargins[brand];
    }

    return undefined !== node.margin ? node.margin : defaultMargin().value;
  }

  function syncBrandHints() {
    brandRows
      .querySelectorAll("[data-brand-cat-margin]")
      .forEach(function (input) {
        const row = input.closest("tr");
        const node = catalog.nodes.get(row.dataset.brandCat);

        if (node) {
          input.placeholder = brandHint(
            catalog.brands[row.dataset.brandOf][0],
            node,
          );
        }
      });
  }

  function toggleBrand(row) {
    const index = row.dataset.brandIndex;
    const brand = catalog.brands[index];
    const open = !catalog.brandOpen.has(brand[0]);
    const toggle = row.querySelector("button.cdc-tree-toggle");

    catalog.brandOpen[open ? "add" : "delete"](brand[0]);

    brandRows
      .querySelectorAll('tr[data-brand-of="' + index + '"]')
      .forEach(function (child) {
        child.remove();
      });

    if (open) {
      row.insertAdjacentHTML("afterend", brandCategoryRows(brand, index));
      syncBrandHints();
    }

    toggle.setAttribute("aria-expanded", open ? "true" : "false");
    toggle.setAttribute(
      "aria-label",
      open ? texts.closeBrand : texts.openBrand,
    );
  }

  function brandRowsList() {
    return Array.prototype.slice.call(
      brandRows.querySelectorAll("tr[data-brand-index]"),
    );
  }

  function filterBrands() {
    const term = normalize(brandSearch.value.trim());
    let shown = 0;

    brandRowsList().forEach(function (row) {
      const brand = catalog.brands[row.dataset.brandIndex];
      const visible =
        !term || -1 !== normalize(brand[0] || texts.noBrand).indexOf(term);

      row.hidden = !visible;

      if (visible) {
        shown++;
      }
    });

    catalog.brands.forEach(function (brand, index) {
      if (catalog.brandOpen.has(brand[0])) {
        syncBrandCategories(index);
      }
    });

    const empty = brandRows.querySelector("[data-brand-empty]");

    if (empty) {
      empty.hidden = shown > 0;
    }
  }

  function brandSelection() {
    const out = { brands: 0, products: 0, available: 0, requested: 0 };

    catalog.brands.forEach(function (brand) {
      if (brand[1] > 0) {
        out.brands++;
        out.products += brand[1];
        out.available += brand[2];
        out.requested += brandRequested(brand);
      }
    });

    return out;
  }

  function updateBrandCount() {
    if (!brandCount) {
      return;
    }
    const all = brandSelection();

    brandCount.textContent = catalog.brandsReady
      ? count(all.brands) +
        " " +
        plural(all.brands, "brend", "brenda", "brendova") +
        " · " +
        count(all.products) +
        " " +
        plural(all.products, "artikl", "artikla", "artikala") +
        " (" +
        stockHint(all.available, all.requested) +
        ")"
      : "";

    syncSummary();
  }

  if (brandRows) {
    brandRows.addEventListener("input", function (e) {
      const row = e.target.closest("tr");

      if (e.target.matches("[data-brand-margin]")) {
        setMargin(
          catalog.brandMargins,
          catalog.brands[row.dataset.brandIndex][0],
          e.target.value,
        );
      } else if (e.target.matches("[data-brand-cat-margin]")) {
        const brand = catalog.brands[row.dataset.brandOf][0];
        const own = catalog.brandCatMargins[brand] || {};

        setMargin(own, row.dataset.brandCat, e.target.value);

        if (Object.keys(own).length) {
          catalog.brandCatMargins[brand] = own;
        } else {
          delete catalog.brandCatMargins[brand];
        }
      } else {
        return;
      }

      syncBrandHints();
      syncSummary();
    });

    brandRows.addEventListener("click", function (e) {
      const toggle = e.target.closest("button.cdc-tree-toggle");
      const row = toggle && toggle.closest("tr");

      if (!row) {
        return;
      }

      e.preventDefault();

      if (undefined !== row.dataset.brandIndex) {
        toggleBrand(row);
      } else if (undefined !== row.dataset.brandCat) {
        toggleBrandCategory(row);
      }
    });
  }

  if (brandSearch) {
    brandSearch.addEventListener("input", filterBrands);
  }

  // ---------------------------------------------------------------------------
  // Tab Marža po artiklu (Business)
  // ---------------------------------------------------------------------------

  const articleHits = new Map();
  let articleTimer = 0;
  let articleTicket = 0;

  // Saved margins in name order; an article added now goes on top.
  function applyArticles(rows) {
    catalog.articles = new Map();

    rows.forEach(function (row) {
      catalog.articles.set(row.sku, row);
    });

    catalog.articleList = Object.keys(catalog.articleMargins).sort(
      function (a, b) {
        return collator.compare(articleName(a), articleName(b));
      },
    );

    renderArticles();
  }

  function articleName(sku) {
    const info = catalog.articles.get(sku);

    return info ? info.name : sku;
  }

  function renderArticles() {
    if (!articleRows) {
      return;
    }

    articleRows.innerHTML = catalog.articleList.length
      ? catalog.articleList.map(articleRow).join("")
      : emptyRow(3, texts.noArticles);

    syncArticleHints();
    updateArticleCount();
  }

  function articleRow(sku) {
    const name = articleName(sku);

    return (
      '<tr data-article="' +
      esc(sku) +
      '">' +
      '<td class="cbc-article-product"><span class="cbc-article-hit">' +
      articleHit(catalog.articles.get(sku), sku, true, "") +
      "</span></td>" +
      '<td class="cdc-data-table__mapping">' +
      marginInput(
        "data-article-margin",
        catalog.articleMargins[sku],
        name,
        false,
      ) +
      "</td>" +
      '<td class="cbc-article-actions"><button type="button" class="cbc-article-remove" data-article-remove data-tooltip="' +
      esc(texts.removeArticle) +
      '" aria-label="' +
      esc(texts.removeArticle + ": " + name) +
      '">' +
      '<span class="dashicons dashicons-trash" aria-hidden="true"></span></button></td>' +
      "</tr>"
    );
  }

  // Photo, name and a line with the SKU, brand and category; in the table the name opens the product.
  function articleHit(info, sku, linked, note) {
    if (!info) {
      return (
        '<span class="cbc-article-hit__photo"></span><span class="cbc-article-hit__text"><strong>' +
        esc(sku) +
        "</strong><span>" +
        esc(texts.articleAway) +
        "</span></span>"
      );
    }

    const node = deepestNode(info.path);
    const line = [info.sku];

    if (info.brand) {
      line.push(info.brand);
    }

    if (node) {
      line.push(node.name);
    }

    if (note) {
      line.push(note);
    }

    const photo = info.image
      ? '<img src="' + esc(info.image) + '" alt="" loading="lazy">'
      : '<span class="cbc-article-hit__photo"></span>';
    const name =
      linked && info.url
        ? '<a href="' +
          esc(info.url) +
          '" target="_blank" rel="noopener">' +
          esc(info.name) +
          "</a>"
        : esc(info.name);

    return (
      photo +
      '<span class="cbc-article-hit__text"><strong>' +
      name +
      "</strong><span>" +
      esc(line.join(" · ")) +
      "</span></span>"
    );
  }

  function deepestNode(path) {
    for (let i = path.length - 1; i >= 0; i--) {
      if (catalog.nodes.has(path[i])) {
        return catalog.nodes.get(path[i]);
      }
    }

    return null;
  }

  // What the article gets while its field is empty, in the order the shop works prices out.
  function articleHint(info) {
    let margin = defaultMargin().value;

    if (!info) {
      return margin;
    }

    info.path.forEach(function (id) {
      if (undefined !== catalog.catMargins[id]) {
        margin = catalog.catMargins[id];
      }
    });

    if (settings.brandMargin) {
      const own = catalog.brandCatMargins[info.brand] || {};

      if (undefined !== catalog.brandMargins[info.brand]) {
        margin = catalog.brandMargins[info.brand];
      }

      info.path.forEach(function (id) {
        if (undefined !== own[id]) {
          margin = own[id];
        }
      });
    }

    return margin;
  }

  function syncArticleHints() {
    if (!articleRows) {
      return;
    }

    articleRows
      .querySelectorAll("[data-article-margin]")
      .forEach(function (input) {
        input.placeholder = articleHint(
          catalog.articles.get(input.closest("tr").dataset.article),
        );
      });
  }

  function updateArticleCount() {
    const n = Object.keys(catalog.articleMargins).length;

    articleCount.textContent =
      count(n) + " " + plural(n, "artikl", "artikla", "artikala") + " s maržom";
    syncSummary();
  }

  function articleNote(text) {
    return '<li class="cdc-dropdown__option is-note">' + esc(text) + "</li>";
  }

  function openArticleMenu(html) {
    articleMenu.innerHTML = html;
    articleWrap.classList.add("is-open");
  }

  function closeArticleMenu() {
    articleWrap.classList.remove("is-open");
    articleMenu.innerHTML = "";
  }

  function searchArticles(query) {
    const ticket = ++articleTicket;
    const body = new FormData();

    body.set("action", "cbc_article_search");
    body.set("cbc_supplier", catalog.supplier);
    body.set("query", query);

    openArticleMenu(articleNote(texts.searching));

    post(body)
      .then(function (result) {
        if (ticket !== articleTicket) {
          return;
        }

        if (!result || !result.success) {
          openArticleMenu(
            articleNote(
              (result && result.data && result.data.message) || texts.network,
            ),
          );
          return;
        }

        const hits = result.data.articles || [];

        articleHits.clear();
        hits.forEach(function (hit) {
          articleHits.set(hit.sku, hit);
        });

        openArticleMenu(
          hits.length
            ? hits
                .map(function (hit) {
                  const added = -1 !== catalog.articleList.indexOf(hit.sku);

                  return (
                    '<li><button type="button" class="cdc-dropdown__option cbc-article-hit" data-article-pick="' +
                    esc(hit.sku) +
                    '">' +
                    articleHit(
                      hit,
                      hit.sku,
                      false,
                      added ? texts.articleAdded : "",
                    ) +
                    "</button></li>"
                  );
                })
                .join("")
            : articleNote(texts.noHits),
        );
      })
      .catch(function () {
        if (ticket === articleTicket) {
          openArticleMenu(articleNote(texts.network));
        }
      });
  }

  function articleRowOf(sku) {
    return Array.prototype.find.call(
      articleRows.querySelectorAll("tr[data-article]"),
      function (row) {
        return row.dataset.article === sku;
      },
    );
  }

  function addArticle(sku) {
    const hit = articleHits.get(sku);

    if (!hit) {
      return;
    }

    catalog.articles.set(sku, hit);

    if (-1 === catalog.articleList.indexOf(sku)) {
      catalog.articleList.unshift(sku);
      renderArticles();
    }

    articleSearch.value = "";
    closeArticleMenu();

    const row = articleRowOf(sku);

    if (row) {
      row.querySelector("[data-article-margin]").focus();
    }
  }

  function removeArticle(row) {
    const sku = row.dataset.article;

    delete catalog.articleMargins[sku];
    catalog.articleList = catalog.articleList.filter(function (item) {
      return item !== sku;
    });

    renderArticles();
  }

  if (articleRows) {
    articleSearch.addEventListener("input", function () {
      const query = articleSearch.value.trim();

      window.clearTimeout(articleTimer);
      articleTicket++;

      if (query.length < (settings.articleTerm || 2)) {
        closeArticleMenu();
        return;
      }

      articleTimer = window.setTimeout(function () {
        searchArticles(query);
      }, 250);
    });

    articleSearch.addEventListener("keydown", function (e) {
      if ("Escape" === e.key) {
        closeArticleMenu();
      } else if ("Enter" === e.key) {
        const first = articleMenu.querySelector("[data-article-pick]");

        e.preventDefault();

        if (first) {
          addArticle(first.dataset.articlePick);
        }
      }
    });

    articleMenu.addEventListener("click", function (e) {
      const pick = e.target.closest("[data-article-pick]");

      if (pick) {
        e.preventDefault();
        addArticle(pick.dataset.articlePick);
      }
    });

    document.addEventListener("click", function (e) {
      if (!articleWrap.contains(e.target)) {
        closeArticleMenu();
      }
    });

    articleRows.addEventListener("input", function (e) {
      if (e.target.matches("[data-article-margin]")) {
        setMargin(
          catalog.articleMargins,
          e.target.closest("tr").dataset.article,
          e.target.value,
        );
        updateArticleCount();
      }
    });

    articleRows.addEventListener("click", function (e) {
      const button = e.target.closest("[data-article-remove]");

      if (button) {
        e.preventDefault();
        removeArticle(button.closest("tr"));
      }
    });
  }

  // ---------------------------------------------------------------------------
  // Step 5: fields
  // ---------------------------------------------------------------------------

  function applyFieldTargets(saved) {
    const valid = new Set(
      wooTargets.map(function (target) {
        return target[0];
      }),
    );
    const keys = catalog.fields.map(function (field) {
      return field.key;
    });
    const stockKey =
      -1 !== keys.indexOf("stock")
        ? "stock"
        : -1 !== keys.indexOf("availability")
          ? "availability"
          : "";

    catalog.targets = {};
    catalog.extraRows = [];
    catalog.locked = catalog.needs
      ? new Set()
      : new Set((settings.required || []).concat(stockKey ? [stockKey] : []));

    if (!catalog.needs && -1 !== keys.indexOf("sku")) {
      catalog.locked.add("sku");
    }

    catalog.fields.forEach(function (field) {
      let target = field.target;

      const legacy =
        catalog.needs &&
        saved &&
        !keys.includes("sku") &&
        (Object.prototype.hasOwnProperty.call(saved, "sku") ||
          Object.prototype.hasOwnProperty.call(saved, "name"));

      if (
        saved &&
        Object.prototype.hasOwnProperty.call(saved, field.key) &&
        !(legacy && !saved[field.key])
      ) {
        target = saved[field.key];
      }

      const list = Array.isArray(target) ? target : [target];
      let primary = list.length ? String(list[0] || "") : "";

      if (
        "ready" === catalog.discovery &&
        catalog.available &&
        catalog.available.length &&
        !catalog.savedMap &&
        !choiceHas(field.key)
      ) {
        primary = "";
      }

      catalog.targets[field.key] = valid.has(primary) ? primary : "";

      list.slice(1).forEach(function (item) {
        const extra = String(item || "");

        if (extraAllowed(extra) && valid.has(extra)) {
          catalog.extraRows.push({
            id: "x" + ++extraSeq,
            source: field.key,
            target: extra,
          });
        }
      });
    });

    rememberSavedSources(saved, valid);
    deriveFeatures();
  }

  // Discovered field ids are not on the legacy field list. A saved choice still has to come back,
  // including a photo mapping kept while its toggle is off.
  function rememberSavedSources(saved, valid) {
    if (!saved) {
      return;
    }

    const legacy = {};

    catalog.fields.forEach(function (field) {
      legacy[field.key] = true;
    });

    Object.keys(saved).forEach(function (key) {
      if (legacy[key]) {
        return;
      }

      const field = sourceChoices().filter(function (item) {
        return item.key === key || item.id === key;
      })[0];

      if (!field) {
        return;
      }

      const list = Array.isArray(saved[key]) ? saved[key] : [saved[key]];
      const primary = String(list[0] || "");

      if (!valid.has(primary)) {
        return;
      }

      if ("gallery" !== primary) {
        Object.keys(catalog.targets).forEach(function (other) {
          if (catalog.targets[other] === primary) {
            catalog.targets[other] = "";
          }
        });
      }

      catalog.targets[field.key] = primary;

      list.slice(1).forEach(function (item) {
        const extra = String(item || "");

        if (extraAllowed(extra) && valid.has(extra)) {
          catalog.extraRows.push({
            id: "x" + ++extraSeq,
            source: field.key,
            target: extra,
          });
        }
      });
    });
  }

  function guided() {
    return (catalog.available && catalog.available.length) || (catalog.suggestions && catalog.suggestions.length);
  }

  function mappedTarget(target) {
    let found = false;

    Object.keys(catalog.targets).forEach(function (key) {
      if (catalog.targets[key] === target) {
        found = true;
      }
    });

    (catalog.extraRows || []).forEach(function (row) {
      if (row.source && row.target === target) {
        found = true;
      }
    });

    return found;
  }

  function offersFeature(kind) {
    if ("ready" !== catalog.discovery) {
      return true;
    }

    if ("stock" === kind && mappedTarget("stock")) {
      return true;
    }

    if ("images" === kind && (mappedTarget("images") || mappedTarget("gallery"))) {
      return true;
    }

    const text = function (field) {
      return (field.key || "") + " " + (field.label || "");
    };

    if ("stock" === kind) {
      return sourceChoices().some(function (field) {
        return /stock|zaloga|qty|quantity|avail|dostup|kolic/i.test(text(field));
      });
    }

    if ("images" === kind) {
      return sourceChoices().some(function (field) {
        return /image|slika|photo|picture|galer/i.test(text(field));
      });
    }

    const photos = sourceChoices().filter(function (field) {
      return /image|slika|photo|picture|galer/i.test(text(field));
    });

    return photos.some(function (field) {
      return field.many;
    }) || photos.length > 1;
  }

  // wp_localize_script stringifies top-level booleans: true becomes "1", false becomes "".
  function explicitFlag(value) {
    if (true === value || 1 === value || "1" === value) {
      return true;
    }

    if (false === value || 0 === value || "0" === value || "" === value) {
      return false;
    }

    return null;
  }

  function deriveFeatures() {
    if (catalog.featuresReady) {
      return;
    }

    catalog.featuresReady = true;

    const fresh = !mappedTarget("sku") && !mappedTarget("name") && !mappedTarget("regular_price") && !mappedTarget("images") && !mappedTarget("stock");
    const stockFlag = explicitFlag(catalog.importStock);
    const imageFlag = explicitFlag(catalog.importImages);
    const galleryFlag = explicitFlag(catalog.importGallery);

    if (null !== stockFlag) {
      catalog.importStock = stockFlag;
    } else if (fresh && "ready" === catalog.discovery) {
      catalog.importStock = offersFeature("stock");
    } else {
      catalog.importStock = mappedTarget("stock");
    }

    if (null !== imageFlag) {
      catalog.importImages = imageFlag;
    } else if (fresh && "ready" === catalog.discovery) {
      catalog.importImages = offersFeature("images");
    } else {
      catalog.importImages = mappedTarget("images") || mappedTarget("gallery");
    }

    if (null !== galleryFlag) {
      catalog.importGallery = galleryFlag;
    } else if (fresh && "ready" === catalog.discovery) {
      catalog.importGallery = false;
    } else {
      catalog.importGallery = mappedTarget("gallery");
    }

    if (!catalog.savedMap && "ready" === catalog.discovery) {
      autoMap(true);
    }
  }

  function choiceHas(key) {
    return aliasHits(key).length > 0 && aliasHits(key).every(function (field) {
      return identifies(field, key);
    });
  }

  let extraSeq = 0;

  function extraAllowed(target) {
    if (!target) {
      return false;
    }

    let i;

    for (i = 0; i < wooTargets.length; i++) {
      if (wooTargets[i][0] !== target) {
        continue;
      }

      return (
        "attribute" === wooTargets[i][2] ||
        "taxonomy" === wooTargets[i][2] ||
        "acf" === wooTargets[i][2] ||
        -1 !==
          [
            "description",
            "short_description",
            "global_unique_id",
            "brand",
            "tags",
          ].indexOf(target)
      );
    }

    return false;
  }

  function extraTargetsOf(source) {
    return catalog.extraRows
      .filter(function (row) {
        return row.source === source && row.target;
      })
      .map(function (row) {
        return row.target;
      });
  }

  function requiredTarget(value) {
    return !!(
      value &&
      catalog.needs &&
      catalog.needs.targets &&
      catalog.needs.targets.indexOf(value) >= 0
    );
  }

  function targetLabel(value) {
    if ("variations" === value) {
      return texts.useVariations || "Koristi varijacije";
    }

    if ("variation_parent" === value) {
      return texts.parentSku || "Šifra roditelja";
    }

    if ("variation_attribute" === value) {
      return texts.variationAttr || "Atribut izvedbe";
    }

    if (!value) {
      return texts.skip;
    }

    let i;
    let label = value;

    for (i = 0; i < wooTargets.length; i++) {
      if (wooTargets[i][0] === value) {
        label = wooTargets[i][1];
        break;
      }
    }

    return requiredTarget(value) ? label + " *" : label;
  }

  function fieldMenuHtml(key) {
    const chosen = variationRole(key) || catalog.targets[key] || "";
    const held = Object.create(null);

    Object.keys(catalog.targets).forEach(function (other) {
      if (other !== key && catalog.targets[other]) {
        held[catalog.targets[other]] = true;
      }
    });

    catalog.extraRows.forEach(function (row) {
      if (row.target) {
        held[row.target] = true;
      }
    });

    function option(target) {
      const taken = !!held[target[0]] && target[0] !== chosen;
      const on = target[0] === chosen;

      const star = requiredTarget(target[0])
        ? ' <span class="cdc-required">*</span>'
        : "";

      return (
        '<li class="cdc-dropdown__option' +
        (on ? " is-selected" : "") +
        (taken ? " is-taken" : "") +
        '" role="option" data-value="' +
        esc(target[0]) +
        '" aria-selected="' +
        (on ? "true" : "false") +
        '">' +
        esc(target[1]) +
        star +
        "</li>"
      );
    }

    const product = wooTargets.filter(function (target) {
      return "product" === target[2] && (catalog.needs || "sku" !== target[0]);
    });
    const attribute = wooTargets.filter(function (target) {
      return "attribute" === target[2];
    });
    const taxonomy = wooTargets.filter(function (target) {
      return "taxonomy" === target[2];
    });
    const acf = wooTargets.filter(function (target) {
      return "acf" === target[2];
    });

    let html =
      '<li class="cdc-dropdown__option' +
      (chosen ? "" : " is-selected") +
      '" role="option" data-value="" aria-selected="' +
      (chosen ? "false" : "true") +
      '">' +
      esc(texts.skip) +
      "</li>";

    html +=
      '<li class="cdc-dropdown__option is-header" role="presentation">' +
      esc(texts.productFields) +
      "</li>";
    html += product.map(option).join("");

    if (attribute.length) {
      html +=
        '<li class="cdc-dropdown__option is-header" role="presentation">' +
        esc(texts.attributes) +
        "</li>";
      html += attribute.map(option).join("");
    }

    html += taxonomyGroupHtml(taxonomy, option);

    if (acf.length) {
      html +=
        '<li class="cdc-dropdown__option is-header" role="presentation">' +
        esc(texts.acf) +
        "</li>";
      html += acf.map(option).join("");
    }

    const field = fieldByKey(key);
    const variation = [];

    if (field && (field.inside || []).length) {
      variation.push(["variations", texts.useVariations || "Koristi varijacije"]);
    }

    if (!field || !(field.inside || []).length) {
      variation.push(["variation_parent", texts.parentSku || "Šifra roditelja"]);
      variation.push(["variation_attribute", texts.variationAttr || "Atribut izvedbe"]);
    }

    if (variation.length && isCustom(catalog.supplier)) {
      html +=
        '<li class="cdc-dropdown__option is-header" role="presentation">' +
        esc(texts.variations || "Varijacije") +
        "</li>";
      html += variation
        .map(function (target) {
          const role = variationRole(key);
          const on = role === target[0];

          return (
            '<li class="cdc-dropdown__option' +
            (on ? " is-selected" : "") +
            '" role="option" data-value="' +
            esc(target[0]) +
            '" aria-selected="' +
            (on ? "true" : "false") +
            '">' +
            esc(target[1]) +
            "</li>"
          );
        })
        .join("");
    }

    return html;
  }

  function fieldByKey(key) {
    let found = null;

    (catalog.fields || []).forEach(function (field) {
      if (field.key === key) {
        found = field;
      }
    });

    return found;
  }

  function variationRole(key) {
    if (catalog.variations.list === key) {
      return "variations";
    }

    if (catalog.variations.parent === key) {
      return "variation_parent";
    }

    if (Object.prototype.hasOwnProperty.call(catalog.variations.attributes, key)) {
      return "variation_attribute";
    }

    return "";
  }

  function clearVariationRole(key) {
    if (catalog.variations.list === key) {
      catalog.variations.list = "";
      catalog.variations.sku = "";
      catalog.variations.price = "";
      catalog.variations.stock = "";
      catalog.variations.fallback = "";

      const kept = {};

      Object.keys(catalog.variations.attributes).forEach(function (name) {
        if (fieldByKey(name)) {
          kept[name] = catalog.variations.attributes[name];
        }
      });

      catalog.variations.attributes = kept;
    }

    if (catalog.variations.parent === key) {
      catalog.variations.parent = "";
    }

    delete catalog.variations.attributes[key];
  }

  function closeFieldMenus() {
    if (!fieldRows) {
      return;
    }

    fieldRows
      .querySelectorAll(".cdc-dropdown.is-open")
      .forEach(function (dropdown) {
        if (window.cbcDropdown) {
          window.cbcDropdown.close(dropdown);
        } else {
          dropdown.classList.remove("is-open");
          const trigger = dropdown.querySelector(".cdc-dropdown__trigger");

          if (trigger) {
            trigger.setAttribute("aria-expanded", "false");
          }
        }
      });
  }

  function syncFieldTrigger(row, value) {
    const dropdown = row.querySelector("[data-field-picker]");
    const trigger =
      dropdown && dropdown.querySelector(".cdc-dropdown__trigger");
    const text =
      dropdown && dropdown.querySelector(".cdc-dropdown__trigger-text");

    if (!dropdown || !trigger || !text) {
      return;
    }

    text.textContent = targetLabel(value);
    trigger.classList.toggle("is-empty", !value);
    dropdown
      .querySelectorAll(".cdc-dropdown__option[data-value]")
      .forEach(function (option) {
        const on = (option.dataset.value || "") === value;

        option.classList.toggle("is-selected", on);
        option.setAttribute("aria-selected", on ? "true" : "false");
      });
  }

  function sourceLabel(key) {
    const choices = sourceChoices();
    let i;

    for (i = 0; i < choices.length; i++) {
      if (choices[i].key === key || foldKey(choices[i].key) === foldKey(key)) {
        return choices[i].label || key;
      }
    }

    return key;
  }

  function lockedDefault(target) {
    let i;

    for (i = 0; i < catalog.fields.length; i++) {
      const field = catalog.fields[i];

      if (catalog.locked.has(field.key) && field.target === target) {
        return field.key;
      }
    }

    return "";
  }

  function refreshTaken() {
    if (!fieldRows) {
      return;
    }

    fieldRows.querySelectorAll("tr[data-field-key]").forEach(function (row) {
      const menu = row.querySelector(".cdc-dropdown__menu");

      if (menu) {
        menu.innerHTML = fieldMenuHtml(row.dataset.fieldKey);
      }
    });
  }

  function setFieldTarget(key, target, force) {
    if (
      "variations" === target ||
      "variation_parent" === target ||
      "variation_attribute" === target
    ) {
      setVariationRole(key, target);
      return;
    }

    clearVariationRole(key);
    const was = catalog.targets[key] || "";

    if (target) {
      Object.keys(catalog.targets).forEach(function (other) {
        if (
          other !== key &&
          catalog.targets[other] === target &&
          (force || !catalog.locked.has(other))
        ) {
          catalog.targets[other] = "";

          const otherRow = fieldRows.querySelector(
            'tr[data-field-key="' + other + '"]',
          );

          if (otherRow) {
            syncFieldTrigger(otherRow, "");
          }
        }
      });
    }

    catalog.targets[key] = target;

    if (target) {
      catalog.extraRows.forEach(function (row) {
        if (row.target === target) {
          row.target = "";
        }
      });
    }

    if (!target && was) {
      const owner = lockedDefault(was);

      if (owner && owner !== key && !catalog.targets[owner]) {
        catalog.targets[owner] = was;

        const ownerRow = fieldRows.querySelector(
          'tr[data-field-key="' + owner + '"]',
        );

        if (ownerRow) {
          syncFieldTrigger(ownerRow, was);
        }
      }
    }

    const row = fieldRows.querySelector('tr[data-field-key="' + key + '"]');

    if (row) {
      syncFieldTrigger(row, target);
    }

    refreshTaken();
    renderExtraRows();
    updateFieldCount();
  }

  function fieldsReady() {
    if (guided()) {
      const mapped = Object.keys(catalog.targets).map(function (key) {
        return catalog.targets[key];
      });

      if (mapped.indexOf("sku") < 0 || mapped.indexOf("name") < 0 || mapped.indexOf("regular_price") < 0) {
        showError(saveError, texts.fieldsRequired, false);
        return false;
      }

      if (offersFeature("stock") && !mappedTarget("stock")) {
        showError(saveError, "Dostupnost proizvoda treba izvor.", false);
        return false;
      }

      if (settings.availabilityHold && !catalog.availabilityConfirm) {
        showError(saveError, "Potvrdi sinkronizaciju statusa dostupnosti. Ručno upravljane zalihe se ne mijenjaju bez toga.", false);
        return false;
      }

      if ("codes" === availabilityState().mode) {
        const rules = availabilityState().rules;
        const seen = {};
        let invalid = !rules.length;

        rules.forEach(function (rule, index) {
          const value = String(rule.value || "").trim().toLowerCase();

          if (!value || ("instock" !== rule.status && "outofstock" !== rule.status) || seen[value]) {
            invalid = true;
          }

          if (value) {
            seen[value] = true;
          }

          if (ruleProblem(rule, index)) {
            invalid = true;
          }
        });

        if (invalid) {
          showError(saveError, "Svaka oznaka treba vrijednost i odabran status. Prazna, duplicirana i nepotvrđena pravila se ne spremaju.", false);
          return false;
        }
      }

      if (catalog.importImages && !mappedTarget("images")) {
        showError(saveError, "Uključena glavna fotografija treba izvor.", false);
        return false;
      }

      if (catalog.importGallery && !validGallery()) {
        showError(saveError, galleryHint() || "Uključena galerija treba izvor fotografija.", false);
        return false;
      }
    }

    if (!catalog.needs) {
      return true;
    }

    const values = Object.keys(catalog.targets).map(function (key) {
      return catalog.targets[key];
    });

    if (
      values.indexOf("sku") < 0 ||
      values.indexOf("name") < 0 ||
      values.indexOf("regular_price") < 0
    ) {
      showError(saveError, texts.fieldsRequired, false);
      return false;
    }

    if (
      catalog.needs.stock &&
      catalog.targets[catalog.needs.stock] !== "stock"
    ) {
      showError(saveError, texts.stockRequired, false);
      return false;
    }

    if (!variationReady()) {
      return false;
    }

    return true;
  }

  function variationReady() {
    if (!isCustom(catalog.supplier)) {
      return true;
    }

    const map = catalog.variations;
    const attributes = Object.keys(map.attributes || {});

    if (map.list && (!map.sku || !attributes.length)) {
      showError(saveError, texts.variationNeed, false);
      return false;
    }

    if (!map.list && map.parent && !attributes.length) {
      showError(saveError, texts.parentNeed, false);
      return false;
    }

    if (!map.list && !map.parent && attributes.length) {
      showError(saveError, texts.attrNeed, false);
      return false;
    }

    return true;
  }

  function setVariationRole(key, role) {
    const previous = copyVariations(catalog.variations);

    catalog.targets[key] = "";
    catalog.extraRows = catalog.extraRows.filter(function (row) {
      return row.source !== key;
    });

    if ("variations" === role) {
      if (catalog.variations.list !== key) {
        if (catalog.variations.list) {
          clearVariationRole(catalog.variations.list);
        }

        catalog.variations.list = key;
        catalog.variations.sku = "";
        catalog.variations.price = "";
        catalog.variations.stock = "";
      }

      openVariationModal(key, previous);
    } else {
      clearVariationRole(key);

      if ("variation_parent" === role) {
        catalog.variations.parent = key;
      } else if ("variation_attribute" === role) {
        catalog.variations.attributes[key] = catalog.variations.attributes[key] || "";
      }
    }

    renderFields();
  }

  function openVariationModal(key, previous) {
    const dialog = document.getElementById("cbc-variation-map");
    const body = document.getElementById("cbc-variation-map-rows");
    const text = document.getElementById("cbc-variation-map-text");
    const error = document.getElementById("cbc-variation-map-error");
    const fallback = document.getElementById("cbc-variation-fallback");
    const field = fieldByKey(key);

    if (!dialog || !body || !fallback || typeof dialog.showModal !== "function") {
      return;
    }

    const inside = (field && field.inside) || [];
    const saved = catalog.variations.list === key;

    if (text) {
      text.textContent = key;
    }

    if (error) {
      error.hidden = true;
      error.textContent = "";
    }

    body.innerHTML = inside
      .map(function (row) {
        let selected = "";

        if (saved && catalog.variations.sku === row.key) {
          selected = "sku";
        } else if (saved && catalog.variations.price === row.key) {
          selected = "price";
        } else if (saved && catalog.variations.stock === row.key) {
          selected = "stock";
        } else if (
          saved &&
          Object.prototype.hasOwnProperty.call(catalog.variations.attributes, row.key)
        ) {
          selected = catalog.variations.attributes[row.key] || "attribute";
        }

        return (
          "<tr data-inner-key=\"" +
          esc(row.key) +
          "\"><th scope=\"row\">" +
          esc(row.key) +
          "</th><td>" +
          esc(row.sample || "—") +
          '</td><td class="cdc-variation-role">' +
          variationPicker(selected) +
          "</td></tr>"
        );
      })
      .join("");

    const skuKey = Object.keys(catalog.targets).filter(function (name) {
      return "sku" === catalog.targets[name];
    })[0] || "";
    const fallbackValue = catalog.variations.fallback || skuKey;
    const fallbackChoices = [{ value: "", label: texts.skip || "— Ne preuzimaj —" }].concat(
      (catalog.fields || [])
        .filter(function (item) {
          return item.key !== key && !(item.inside || []).length;
        })
        .map(function (item) {
          return { value: item.key, label: item.key };
        }),
    );

    fillVariationPicker(fallback, fallbackValue, fallbackChoices);

    dialog.dataset.previous = JSON.stringify(previous || emptyVariations());

    if (!dialog.open) {
      dialog.showModal();
    }
  }

  function variationChoices() {
    const choices = [
      { value: "", label: texts.skip || "— Ne preuzimaj —" },
      { value: "sku", label: texts.childSku || "Šifra izvedbe" },
      { value: "price", label: texts.price || "Cijena" },
      { value: "stock", label: texts.stock || "Zaliha" },
      { value: "attribute", label: texts.localAttr || "Atribut" },
    ];
    const globals = wooTargets.filter(function (target) {
      return "attribute" === target[2];
    });

    if (globals.length) {
      choices.push({ header: texts.attributes || "Atributi" });
      globals.forEach(function (target) {
        choices.push({ value: target[0], label: target[1] });
      });
    }

    return choices;
  }

  function variationLabel(value, choices) {
    let label = texts.skip || "— Ne preuzimaj —";

    (choices || variationChoices()).forEach(function (choice) {
      if (!choice.header && choice.value === value) {
        label = choice.label;
      }
    });

    return label;
  }

  function variationMenu(selected, choices) {
    return (choices || variationChoices())
      .map(function (choice) {
        if (choice.header) {
          return (
            '<li class="cdc-dropdown__option is-header" role="presentation">' +
            esc(choice.header) +
            "</li>"
          );
        }

        const on = choice.value === selected;

        return (
          '<li class="cdc-dropdown__option' +
          (on ? " is-selected" : "") +
          '" role="option" data-value="' +
          esc(choice.value) +
          '" aria-selected="' +
          (on ? "true" : "false") +
          '">' +
          esc(choice.label) +
          "</li>"
        );
      })
      .join("");
  }

  function variationPicker(selected) {
    const choices = variationChoices();
    const empty = !selected;

    return (
      '<div class="cdc-dropdown' +
      (empty ? " is-empty" : "") +
      '" data-inner-role data-value="' +
      esc(selected) +
      '">' +
      '<button type="button" class="cdc-dropdown__trigger' +
      (empty ? " is-empty" : "") +
      '" aria-haspopup="listbox" aria-expanded="false">' +
      '<span class="cdc-dropdown__trigger-text">' +
      esc(variationLabel(selected, choices)) +
      "</span>" +
      CHEVRON +
      "</button>" +
      '<ul class="cdc-dropdown__menu" role="listbox">' +
      variationMenu(selected, choices) +
      "</ul></div>"
    );
  }

  function fillVariationPicker(dropdown, selected, choices) {
    if (!dropdown) {
      return;
    }

    const menu = dropdown.querySelector(".cdc-dropdown__menu");
    const text = dropdown.querySelector(".cdc-dropdown__trigger-text");
    const trigger = dropdown.querySelector(".cdc-dropdown__trigger");
    const empty = !selected;

    dropdown.dataset.value = selected || "";
    dropdown.classList.toggle("is-empty", empty);

    if (menu) {
      menu.innerHTML = variationMenu(selected, choices);
    }

    if (text) {
      text.textContent = variationLabel(selected, choices);
    }

    if (trigger) {
      trigger.classList.toggle("is-empty", empty);
    }
  }

  function closeVariationMenus() {
    const dialog = document.getElementById("cbc-variation-map");

    if (!dialog) {
      return;
    }

    dialog.querySelectorAll(".cdc-dropdown.is-open").forEach(function (dropdown) {
      dropdown.classList.remove("is-open", "is-drop-up");

      const trigger = dropdown.querySelector(".cdc-dropdown__trigger");
      const menu = dropdown.querySelector(".cdc-dropdown__menu");

      if (trigger) {
        trigger.setAttribute("aria-expanded", "false");
      }

      if (menu) {
        menu.style.maxHeight = "";
      }
    });
  }

  function closeVariationModal(restore) {
    const dialog = document.getElementById("cbc-variation-map");

    if (!dialog) {
      return;
    }

    closeVariationMenus();

    if (restore && dialog.dataset.previous) {
      catalog.variations = copyVariations(JSON.parse(dialog.dataset.previous));
      renderFields();
    }

    if (dialog.open) {
      dialog.close();
    }
  }

  function saveVariationModal() {
    const dialog = document.getElementById("cbc-variation-map");
    const error = document.getElementById("cbc-variation-map-error");
    const fallback = document.getElementById("cbc-variation-fallback");
    const next = {
      sku: "",
      price: "",
      stock: "",
      attributes: {},
    };

    if (!dialog) {
      return;
    }

    dialog.querySelectorAll("tr[data-inner-key]").forEach(function (row) {
      const key = row.dataset.innerKey || "";
      const role = row.querySelector("[data-inner-role]");
      const value = role ? role.dataset.value || "" : "";

      if (!key || !value) {
        return;
      }

      if ("sku" === value) {
        next.sku = key;
      } else if ("price" === value) {
        next.price = key;
      } else if ("stock" === value) {
        next.stock = key;
      } else if ("attribute" === value) {
        next.attributes[key] = "";
      } else if (0 === value.indexOf("pa_")) {
        next.attributes[key] = value;
      }
    });

    if (!next.sku || !Object.keys(next.attributes).length) {
      if (error) {
        error.hidden = false;
        error.textContent = texts.variationNeed || "";
      }

      return;
    }

    const kept = {};

    Object.keys(catalog.variations.attributes).forEach(function (name) {
      if (fieldByKey(name)) {
        kept[name] = catalog.variations.attributes[name];
      }
    });

    catalog.variations.sku = next.sku;
    catalog.variations.price = next.price;
    catalog.variations.stock = next.stock;
    catalog.variations.attributes = Object.assign(kept, next.attributes);
    catalog.variations.fallback = fallback ? fallback.dataset.value || "" : "";
    closeVariationModal(false);
    renderFields();
  }

  const guidedGroups = [
    ["Osnovni podaci", [
      ["sku", "SKU"],
      ["name", "Naziv proizvoda"],
      ["regular_price", "Nabavna cijena"],
      ["global_unique_id", "EAN / GTIN"],
      ["brand", "Brend"],
      ["warranty", "Garancija"],
    ]],
    ["Dostupnost proizvoda", [["stock", "Dostupnost"]]],
    ["Sadržaj proizvoda", [
      ["short_description", "Kratki opis"],
      ["description", "Dugi opis"],
      ["specifications", "Tablica specifikacija"],
    ]],
    ["Fotografije", [
      ["images", "Glavna fotografija"],
      ["gallery", "Galerija fotografija"],
    ]],
  ];

  function sourceChoices() {
    return (catalog.available && catalog.available.length ? catalog.available : catalog.fields).filter(function (field) {
      return field && field.key;
    });
  }

  function foldKey(value) {
    return String(value || "").toLowerCase().replace(/[^a-z0-9]+/g, "");
  }

  function aliasHits(stored) {
    return sourceChoices().filter(function (field) {
      return field.key === stored || field.id === stored || field.path === stored || field.legacy === stored;
    });
  }

  function identifies(field, stored) {
    if (!stored || !field) {
      return false;
    }

    if (field.key === stored || field.id === stored) {
      return true;
    }

    const hits = aliasHits(stored);

    return 1 === hits.length && hits[0].key === field.key;
  }

  function sourceForTarget(target) {
    const choices = sourceChoices();
    let stored = "";

    Object.keys(catalog.targets).forEach(function (key) {
      if (catalog.targets[key] === target) {
        stored = key;
      }
    });

    if (!stored) {
      return null;
    }

    const matches = choices.filter(function (field) {
      return identifies(field, stored);
    });

    if (1 === matches.length) {
      return {
        key: matches[0].key,
        label: matches[0].choice || matches[0].label || matches[0].key,
        sample: matches[0].pending ? "" : matches[0].sample || "",
        values: matches[0].pending ? [] : matches[0].values || [],
        source: matches[0].source || "",
        stored: stored,
        pending: !!matches[0].pending,
        note: matches[0].note || "",
        gallery: !!matches[0].gallery,
      };
    }

    let known = "";

    catalog.fields.forEach(function (field) {
      if (field.key === stored && field.label) {
        known = field.label;
      }
    });

    return {
      key: stored,
      label: known || stored,
      sample: "",
      stored: stored,
      legacy: true,
    };
  }

  function guidedOption(target, field, current) {
    const stored = current && identifies(field, current.stored);
    const value = stored ? current.stored : field.key;
    const on = !!stored;

    const hint = field.pending && field.note ? field.note : field.sample || "";

    return '<li class="cdc-dropdown__option' + (on ? " is-selected" : "") + '" role="option" tabindex="-1" data-guided="' + esc(target) + '" data-value="' + esc(value) + '"><span class="cdc-field-option__name">' + esc(field.label || field.key) + "</span>" + (hint ? '<span class="cdc-field-option__sample' + (field.pending ? " is-pending" : "") + '">' + esc(hint) + "</span>" : "") + "</li>";
  }

  function fieldIdentity(field) {
    return (field && (field.id || field.key)) || "";
  }

  function groupedFieldMenu(target, renderOption) {
    const recommended = [];
    const rest = [];
    const seen = {};

    sourceChoices().forEach(function (field) {
      const id = fieldIdentity(field);

      if (!id || seen[id]) {
        return;
      }

      if (target && field.fit && field.fit.indexOf(target) !== -1) {
        seen[id] = true;
        recommended.push(field);
      }
    });

    sourceChoices().forEach(function (field) {
      const id = fieldIdentity(field);

      if (!id || seen[id]) {
        return;
      }

      seen[id] = true;
      rest.push(field);
    });

    let menu = "";

    if (recommended.length) {
      menu += '<li class="cdc-dropdown__option is-header" role="presentation">Preporučena polja</li>';
      recommended.forEach(function (field) {
        menu += renderOption(field);
      });
    }

    let last = "";

    rest.forEach(function (field) {
      const source = field.source || "";

      if (source !== last) {
        last = source;

        if (source) {
          menu += '<li class="cdc-dropdown__option is-header" role="presentation">' + esc(source) + "</li>";
        }
      }

      menu += renderOption(field);
    });

    return menu;
  }

  function guidedMenu(target, current, required) {
    let menu = '<li class="cdc-dropdown__search"><input type="search" data-field-search placeholder="Traži polje" aria-label="Traži polje"></li>';

    if (!required) {
      menu += '<li class="cdc-dropdown__option' + (current ? "" : " is-selected") + '" role="option" tabindex="-1" data-guided="' + esc(target) + '" data-value="">Ne preuzimaj</li>';
    }

    if (current && current.legacy) {
      menu += '<li class="cdc-dropdown__option is-selected" role="option" tabindex="-1" data-guided="' + esc(target) + '" data-value="' + esc(current.stored) + '"><span class="cdc-field-option__name">Spremljeno: ' + esc(current.label) + "</span></li>";
    }

    menu += groupedFieldMenu(target, function (field) {
      return guidedOption(target, field, current);
    });

    return menu;
  }

  function gallerySelections() {
    const choices = sourceChoices();
    const keys = [];

    Object.keys(catalog.targets).forEach(function (key) {
      if ("gallery" === catalog.targets[key]) {
        keys.push(key);
      }
    });

    (catalog.extraRows || []).forEach(function (row) {
      if (row.source && "gallery" === row.target && -1 === keys.indexOf(row.source)) {
        keys.push(row.source);
      }
    });

    return keys.map(function (stored) {
      const matches = choices.filter(function (field) {
        return identifies(field, stored);
      });

      if (1 === matches.length) {
        return {
          stored: stored,
          label: matches[0].label || matches[0].key,
          sample: matches[0].pending ? "" : matches[0].sample || "",
          pending: !!matches[0].pending,
          note: matches[0].note || "",
        };
      }

      return { stored: stored, label: stored, sample: "", legacy: true };
    });
  }

  function galleryOption(field, selected) {
    const hit = selected.filter(function (item) {
      return identifies(field, item.stored);
    })[0];
    const on = !!hit;
    const hint = field.pending && field.note ? field.note : field.sample || "";

    return '<li class="cdc-dropdown__option' + (on ? " is-selected" : "") + '" role="option" tabindex="-1" data-gallery-pick="1"' + (field.photo ? ' data-gallery="1"' : "") + ' data-value="' + esc(hit ? hit.stored : field.key) + '"><span class="cdc-field-option__name">' + esc(field.label || field.key) + "</span>" + (hint ? '<span class="cdc-field-option__sample' + (field.pending ? " is-pending" : "") + '">' + esc(hint) + "</span>" : "") + "</li>";
  }

  function galleryMenu() {
    const selected = gallerySelections();
    let menu = '<li class="cdc-dropdown__search"><input type="search" data-field-search placeholder="Traži polje" aria-label="Traži polje"></li>';

    menu += groupedFieldMenu("gallery", function (field) {
      return galleryOption(field, selected);
    });

    selected.forEach(function (item) {
      if (!item.legacy) {
        return;
      }

      menu += '<li class="cdc-dropdown__option is-selected" role="option" tabindex="-1" data-gallery-pick="1" data-value="' + esc(item.stored) + '"><span class="cdc-field-option__name">Spremljeno: ' + esc(item.label) + "</span></li>";
    });

    return menu;
  }

  function toggleGallery(source) {
    if (!source) {
      return;
    }

    const selected = gallerySelections().some(function (item) {
      return item.stored === source;
    });

    if (selected) {
      if ("gallery" === catalog.targets[source]) {
        delete catalog.targets[source];
      }

      catalog.extraRows = (catalog.extraRows || []).filter(function (row) {
        return !(row.source === source && "gallery" === row.target);
      });
    } else if (catalog.targets[source]) {
      catalog.extraRows.push({
        id: "x" + ++extraSeq,
        source: source,
        target: "gallery",
      });
    } else {
      catalog.targets[source] = "gallery";
    }

    const row = fieldRows.querySelector('[data-guided-target="gallery"]');
    const names = gallerySelections().map(function (item) {
      return item.legacy ? "Spremljeno: " + item.label : item.label;
    });
    const text = row ? row.querySelector(".cdc-dropdown__trigger-text") : null;

    if (text) {
      text.textContent = names.length ? names.join(", ") : "Odaberi polje";
    }

    if (row) {
      row.querySelectorAll("[data-gallery-pick]").forEach(function (option) {
        option.classList.toggle("is-selected", gallerySelections().some(function (item) {
          return item.stored === (option.dataset.value || "");
        }));
      });

      const sample = gallerySelections().map(function (item) {
        return item.sample;
      }).filter(Boolean)[0] || "";
      let note = row.querySelector(".cdc-field-sample");

      if (sample) {
        if (!note) {
          note = document.createElement("span");
          note.className = "cdc-field-sample";
          row.lastChild.appendChild(note);
        }

        note.textContent = sample;
        note.title = sample;
      } else if (note) {
        note.remove();
      }
    }

    updateFieldCount();
  }

  function guidedSwitch(label, attr, on, locked, note) {
    return '<tr class="cdc-field-switch"><td>' + esc(label) + (note ? '<p class="cdc-field-note">' + esc(note) + "</p>" : "") + '</td><td><label class="cdc-toggle"><input type="checkbox" ' + attr + (on ? " checked" : "") + (locked ? " disabled" : "") + '><span></span></label></td></tr>';
  }

  function availabilityState() {
    if (catalog.availability) {
      return catalog.availability;
    }

    const saved = settings.availability;

    if (saved && saved.mode) {
      catalog.availability = {
        mode: "codes" === saved.mode ? "codes" : "quantity",
        minimum: Number.isFinite(Number(saved.minimum)) ? Number(saved.minimum) : 1,
        rules: Array.isArray(saved.rules) ? saved.rules : [],
      };
    } else if ("msan" === catalog.supplier) {
      catalog.availability = {
        mode: "codes",
        minimum: 1,
        rules: [
          { value: "0", status: "outofstock" },
          { value: "1", status: "instock" },
          { value: "2", status: "instock" },
          { value: "3", status: "instock" },
          { value: "4", status: "instock" },
        ],
      };
    } else {
      catalog.availability = { mode: "quantity", minimum: 1, rules: [] };
    }

    return catalog.availability;
  }

  function discoveredCodes() {
    const found = sourceForTarget("stock");
    const values = found && Array.isArray(found.values) ? found.values : [];

    return values
      .map(function (value) {
        return String(value || "").trim();
      })
      .filter(function (value, index, all) {
        return value && all.indexOf(value) === index;
      });
  }

  function prepareCodeRows() {
    const state = availabilityState();

    if (state.codesPrepared) {
      return;
    }

    state.codesPrepared = true;
    const values = discoveredCodes();

    if (!values.length || values.length > 12) {
      return;
    }

    const seen = {};

    state.rules.forEach(function (rule) {
      seen[String(rule.value || "").trim().toLowerCase()] = true;
    });

    values.forEach(function (value) {
      const key = value.toLowerCase();

      if (seen[key]) {
        return;
      }

      seen[key] = true;
      state.rules.push({ value: value, status: "" });
    });
  }

  function ruleProblem(rule, index) {
    const value = String(rule.value || "").trim().toLowerCase();
    const state = availabilityState();

    if (!value) {
      return "empty";
    }

    if ("instock" !== rule.status && "outofstock" !== rule.status) {
      return "status";
    }

    return state.rules.some(function (other, otherIndex) {
      return otherIndex !== index && String(other.value || "").trim().toLowerCase() === value;
    })
      ? "duplicate"
      : "";
  }

  function availabilityHtml() {
    const state = availabilityState();
    const codes = "codes" === state.mode;
    let html = "";

    if (settings.availabilityHold) {
      html += '<tr class="cdc-field-switch"><td colspan="2"><p class="cdc-field-note">Uvoz zaliha je bio isključen. Spremanjem Connect sinkronizira samo status dostupnosti i ne upisuje količinu. Ručno upravljane zalihe ostaju dok ne potvrdiš.</p><label class="cdc-field-confirm"><input type="checkbox" data-availability-confirm' + (catalog.availabilityConfirm ? " checked" : "") + "> Potvrđujem sinkronizaciju statusa dostupnosti</label></td></tr>";
    }

    html += '<tr class="cdc-field-switch"><td>Vrsta podatka</td><td><select class="cdc-form-select" data-availability-mode><option value="quantity"' + (codes ? "" : " selected") + ">Brojčana količina</option><option value=\"codes\"" + (codes ? " selected" : "") + ">Oznake dostupnosti</option></select></td></tr>";

    if (!codes) {
      html += '<tr class="cdc-field-switch"><td>Minimalna količina za dostupnost</td><td><input class="cdc-form-input" type="number" min="0" step="1" data-availability-min value="' + esc(String(state.minimum)) + '"></td></tr>';
      return html;
    }

    prepareCodeRows();
    html += '<tr class="cdc-field-group"><td>Vrijednost dobavljača</td><td>Status</td></tr>';

    state.rules.forEach(function (rule, index) {
      const problem = ruleProblem(rule, index);
      const inStock = "instock" === rule.status;
      const outStock = "outofstock" === rule.status;

      html += '<tr class="cdc-availability-rule"><td><input class="cdc-form-input' + (problem === "empty" || problem === "duplicate" ? " is-invalid" : "") + '" type="text" data-availability-value data-index="' + index + '" value="' + esc(rule.value || "") + '" aria-label="Vrijednost dobavljača"></td>';
      html += '<td><div class="cdc-availability__status"><select class="cdc-form-select' + (problem === "status" ? " is-invalid" : "") + '" data-availability-status data-index="' + index + '" aria-label="Status">';
      html += '<option value=""' + (!inStock && !outStock ? " selected" : "") + ">Odaberi status</option>";
      html += '<option value="instock"' + (inStock ? " selected" : "") + ">Na zalihi</option>";
      html += '<option value="outofstock"' + (outStock ? " selected" : "") + ">Nema na zalihi</option></select>";
      html += '<button type="button" class="cdc-field-extra__remove" data-availability-remove data-index="' + index + '" aria-label="Ukloni"><span class="dashicons dashicons-no-alt" aria-hidden="true"></span></button></div></td></tr>';
    });

    html += '<tr class="cdc-availability-add"><td colspan="2"><button type="button" class="cdc-btn cdc-btn--ghost" data-availability-add>+ Dodaj pravilo</button></td></tr>';

    return html;
  }

  function gapText(target) {
    const hit = (catalog.gaps || []).filter(function (gap) {
      return gap.target === target;
    })[0];

    return hit ? hit.text : "";
  }

  function choiceByKey(key) {
    return sourceChoices().filter(function (field) {
      return identifies(field, key);
    })[0] || null;
  }

  function galleryCompatible(field) {
    return !!(field && (field.photo || (field.fit && field.fit.indexOf("gallery") !== -1)));
  }

  function validGallery() {
    return gallerySelections().some(function (item) {
      return !item.legacy && galleryCompatible(choiceByKey(item.stored));
    });
  }

  function galleryHint() {
    const compatible = sourceChoices().some(galleryCompatible);

    if (catalog.importGallery && !validGallery()) {
      const picked = gallerySelections().some(function (item) {
        return !item.legacy;
      });

      if (picked) {
        return "Odabrano polje nije izvor fotografija.";
      }

      return compatible ? "Odaberi polje galerije." : (gapText("gallery") || "Nema polja koje može biti galerija.");
    }

    if (!compatible) {
      return gapText("gallery") || "Izvor galerije nije prepoznat.";
    }

    return "";
  }

  function renderGuidedFields() {
    const table = document.querySelector(".cdc-field-table");
    const head = table ? table.querySelector("thead") : null;

    if (table) {
      table.classList.add("cdc-field-table--guided");
    }

    if (head) {
      head.innerHTML = '<tr><th class="cdc-field-table__woo">Odredišno polje</th><th class="cdc-field-table__source">Polje dobavljača</th></tr>';
    }

    let html = "";

    guidedGroups.forEach(function (group) {
      html += '<tr class="cdc-field-group"><td colspan="2">' + esc(group[0]) + "</td></tr>";

      if ("Dostupnost proizvoda" === group[0] && !offersFeature("stock")) {
        html += '<tr class="cdc-field-switch"><td colspan="2"><p class="cdc-field-note">Dobavljač ne šalje dostupnost. Novi proizvodi neće biti dostupni za kupnju dok izvor nije mapiran.</p></td></tr>';
      }

      if ("Fotografije" === group[0]) {
        html += guidedSwitch("Uvozi glavnu fotografiju", "data-import-images", !!catalog.importImages, false, "");
      }

      group[1].forEach(function (row) {
        if ("images" === row[0] && !catalog.importImages) {
          html += guidedSwitch("Uvozi galeriju", "data-import-gallery", !!catalog.importGallery, false, galleryHint());
          return;
        }

        if ("gallery" === row[0] && !catalog.importGallery) {
          return;
        }

        const current = sourceForTarget(row[0]);
        const required = "sku" === row[0] || "name" === row[0] || "regular_price" === row[0] || ("stock" === row[0] && offersFeature("stock")) || ("images" === row[0] && catalog.importImages) || ("gallery" === row[0] && catalog.importGallery);
        const disabled = false;
        const placeholder = required ? "Odaberi polje" : "Ne preuzimaj";
        const gallery = "gallery" === row[0] ? gallerySelections() : null;
        const label = gallery
          ? (gallery.length ? gallery.map(function (item) { return item.legacy ? "Spremljeno: " + item.label : item.label; }).join(", ") : "Odaberi polje")
          : (current ? (current.legacy ? "Spremljeno: " + current.label : current.label) : placeholder);
        const pendingNote = gallery
          ? ((gallery.filter(function (item) { return item.pending && item.note; })[0] || {}).note || "")
          : (current && current.pending && current.note ? current.note : (!current ? gapText(row[0]) : ""));
        const sample = pendingNote || (gallery ? ((gallery.filter(function (item) { return item.sample; })[0] || {}).sample || "") : (current && current.sample ? current.sample : ""));
        const menu = gallery ? galleryMenu() : guidedMenu(row[0], current, required);

        html += '<tr data-guided-target="' + esc(row[0]) + '"><td class="cdc-field-dest">' + esc(row[1]) + (required ? " *" : "") + '</td><td><div class="cdc-dropdown' + (disabled ? " is-disabled" : "") + '" data-field-picker><button type="button" class="cdc-dropdown__trigger' + (gallery ? (gallery.length ? "" : " is-empty") : (current ? "" : " is-empty")) + (required && !current && !(gallery && gallery.length) ? " is-invalid" : "") + '" aria-haspopup="listbox" aria-expanded="false"><span class="cdc-dropdown__trigger-text">' + esc(label) + "</span>" + CHEVRON + '</button><ul class="cdc-dropdown__menu" role="listbox">' + menu + '</ul></div><span class="cdc-field-sample' + (pendingNote ? " is-pending" : "") + '" title="' + esc(sample || "") + '">' + esc(sample || "") + "</span></td></tr>";

        if ("images" === row[0]) {
          html += guidedSwitch("Uvozi galeriju", "data-import-gallery", !!catalog.importGallery, false, galleryHint());
        }

        if ("stock" === row[0]) {
          html += availabilityHtml();
        }
      });
    });

    html += '<tr class="cdc-field-group"><td colspan="2">Dodatna mapiranja</td></tr>';
    fieldRows.innerHTML = html + guidedExtraHtml();
  }

  function guidedExtraHtml() {
    return (catalog.extraRows || []).map(function (row) {
      return '<tr class="cdc-field-extra" data-extra-id="' + esc(row.id) + '"><td>' + extraDropdown("target", row.target, row.target ? targetLabel(row.target) : "Odaberi odredište", extraTargetMenu(row)) + '</td><td><div class="cdc-field-extra__line">' + extraDropdown("source", row.source, row.source ? sourceLabel(row.source) : "Odaberi polje", extraSourceMenu(row)) + '<button type="button" class="cdc-field-extra__remove" data-extra-remove aria-label="Ukloni"><span class="dashicons dashicons-no-alt" aria-hidden="true"></span></button></div></td></tr>';
    }).join("");
  }

  function applyGuidedChoice(target, source) {
    Object.keys(catalog.targets).forEach(function (key) {
      if (catalog.targets[key] === target) {
        delete catalog.targets[key];
      }
    });

    if (source) {
      catalog.targets[source] = target;
    }

    renderFields();
  }

  function matchedSuggestion(target) {
    return (catalog.suggestions || []).filter(function (suggestion) {
      return suggestion && "matched" === suggestion.status && suggestion.field && suggestion.target === target;
    })[0] || null;
  }

  function choiceForSuggestion(suggestion) {
    if (!suggestion) {
      return null;
    }

    return sourceChoices().filter(function (field) {
      return field.key === suggestion.field || field.id === suggestion.field;
    })[0] || null;
  }

  function imageChoiceIsDefault() {
    const keys = Object.keys(catalog.targets).filter(function (key) {
      return "images" === catalog.targets[key];
    });

    if (!keys.length) {
      return true;
    }

    return keys.every(function (key) {
      return !sourceChoices().some(function (field) {
        return field.key === key;
      });
    });
  }

  function usePreparedImage() {
    if (catalog.savedMap || !imageChoiceIsDefault()) {
      return;
    }

    const field = choiceForSuggestion(matchedSuggestion("images"));

    if (!field || !field.prepared) {
      return;
    }

    Object.keys(catalog.targets).forEach(function (key) {
      if ("images" === catalog.targets[key]) {
        delete catalog.targets[key];
      }
    });

    catalog.targets[field.key] = "images";
  }

  function useRecommendedGallery() {
    if (sourceForTarget("gallery") || gallerySelections().length) {
      return;
    }

    const field = choiceForSuggestion(matchedSuggestion("gallery"));

    if (!field) {
      return;
    }

    catalog.targets[field.key] = "gallery";
  }

  function autoMap(fillEmptyOnly) {
    (catalog.suggestions || []).forEach(function (suggestion) {
      if (!suggestion || suggestion.status !== "matched" || !suggestion.field || !suggestion.target) {
        return;
      }

      if ("images" === suggestion.target && !catalog.importImages) {
        return;
      }

      if ("gallery" === suggestion.target && !catalog.importGallery) {
        return;
      }

      if (fillEmptyOnly && sourceForTarget(suggestion.target)) {
        if ("images" === suggestion.target) {
          usePreparedImage();
        }

        return;
      }

      applyGuidedChoice(suggestion.target, suggestion.field);
    });
  }

  function renderFields() {
    closeFieldMenus();

    if (guided()) {
      renderGuidedFields();
      updateFieldCount();
      return;
    }

    const plainTable = document.querySelector(".cdc-field-table");

    if (plainTable) {
      plainTable.classList.remove("cdc-field-table--guided");
    }

    if (!catalog.fields.length) {
      fieldRows.innerHTML = emptyRow(3, "");
      updateFieldCount();
      return;
    }

    fieldRows.innerHTML =
      catalog.fields
      .map(function (field) {
        const locked = catalog.locked.has(field.key);
        const chosen = variationRole(field.key) || catalog.targets[field.key] || "";
        const lines = (field.sample || "").indexOf("\n") !== -1;

        return (
          '<tr data-field-key="' +
          esc(field.key) +
          '"' +
          (locked ? ' class="is-locked"' : "") +
          ">" +
          '<td class="cdc-field-table__source"><span class="cdc-field-table__source-name">' +
          esc(field.label) +
          (locked
            ? '<span class="dashicons dashicons-lock" aria-hidden="true"></span>'
            : "") +
          "</span>" +
          (field.label === field.key
            ? ""
            : '<span class="cdc-field-table__source-path">' +
              esc(field.key) +
              "</span>") +
          "</td>" +
          '<td class="cdc-field-table__values"><span class="cdc-field-table__sample' +
          (lines ? " is-lines" : "") +
          '" title="' +
          esc(field.sample) +
          '">' +
          esc(field.sample || "—") +
          "</span></td>" +
          '<td class="cdc-field-table__woo"><div class="cdc-dropdown' +
          (locked ? " is-disabled" : "") +
          '" data-field-picker>' +
          '<button type="button" class="cdc-dropdown__trigger' +
          (chosen ? "" : " is-empty") +
          '" aria-haspopup="listbox" aria-expanded="false" aria-label="' +
          esc(field.label) +
          '"' +
          (locked ? " disabled" : "") +
          ">" +
          '<span class="cdc-dropdown__trigger-text">' +
          esc(targetLabel(chosen)) +
          "</span>" +
          CHEVRON +
          "</button>" +
          '<ul class="cdc-dropdown__menu" role="listbox">' +
          fieldMenuHtml(field.key) +
          "</ul></div></td>" +
          "</tr>"
        );
      })
      .join("") + extraRowsHtml();

    updateFieldCount();
  }

  function extraRowsHtml() {
    return (catalog.extraRows || [])
      .map(function (row) {
        const source = fieldByKey(row.source);
        const sample = source ? source.sample || "" : "";
        const lines = sample.indexOf("\n") !== -1;

        return (
          '<tr class="cdc-field-extra" data-extra-id="' +
          esc(row.id) +
          '">' +
          '<td class="cdc-field-table__source">' +
          extraDropdown(
            "source",
            row.source,
            row.source ? sourceLabel(row.source) : "Odaberi polje",
            extraSourceMenu(row),
          ) +
          "</td>" +
          '<td class="cdc-field-table__values"><span class="cdc-field-table__sample' +
          (lines ? " is-lines" : "") +
          '" title="' +
          esc(sample) +
          '">' +
          esc(sample || "—") +
          "</span></td>" +
          '<td class="cdc-field-table__woo"><div class="cdc-field-extra__target">' +
          extraDropdown(
            "target",
            row.target,
            row.target ? targetLabel(row.target) : "Odaberi odredište",
            extraTargetMenu(row),
          ) +
          '<button type="button" class="cdc-field-extra__remove" data-extra-remove aria-label="Ukloni">' +
          '<span class="dashicons dashicons-no-alt" aria-hidden="true"></span>' +
          "</button></div></td></tr>"
        );
      })
      .join("");
  }

  function extraDropdown(kind, value, label, menu) {
    return (
      '<div class="cdc-dropdown' +
      (value ? "" : " is-empty") +
      '" data-extra-' +
      kind +
      ">" +
      '<button type="button" class="cdc-dropdown__trigger' +
      (value ? "" : " is-empty") +
      '" aria-haspopup="listbox" aria-expanded="false">' +
      '<span class="cdc-dropdown__trigger-text">' +
      esc(label) +
      "</span>" +
      CHEVRON +
      "</button>" +
      '<ul class="cdc-dropdown__menu" role="listbox"><li class="cdc-dropdown__search"><input type="search" data-field-search placeholder="Traži polje" aria-label="Traži polje"></li>' +
      menu +
      "</ul></div>"
    );
  }

  function extraSourceMenu(row) {
    let html =
      '<li class="cdc-dropdown__option' +
      (row.source ? "" : " is-selected") +
      '" role="option" data-value="" aria-selected="' +
      (row.source ? "false" : "true") +
      '">Odaberi polje</li>';

    html += groupedFieldMenu(row.target || "", function (field) {
      const on = field.key === row.source || foldKey(field.key) === foldKey(row.source);

      return (
        '<li class="cdc-dropdown__option' +
        (on ? " is-selected" : "") +
        '" role="option" tabindex="-1" data-value="' +
        esc(on ? row.source || field.key : field.key) +
        '" aria-selected="' +
        (on ? "true" : "false") +
        '"><span class="cdc-field-option__name">' +
        esc(field.label || field.key) +
        "</span>" +
        (field.sample ? '<span class="cdc-field-option__sample">' + esc(field.sample) + "</span>" : "") +
        "</li>"
      );
    });

    return html;
  }

  function extraTargetMenu(row) {
    const used = Object.create(null);

    Object.keys(catalog.targets).forEach(function (key) {
      const target = catalog.targets[key];

      if (target && key !== row.source) {
        used[target] = true;
      }
    });

    catalog.extraRows.forEach(function (other) {
      if (other.id !== row.id && other.target) {
        used[other.target] = true;
      }
    });

    if (row.source && catalog.targets[row.source]) {
      used[catalog.targets[row.source]] = true;
    }

    function option(target) {
      const taken = !!used[target[0]] && target[0] !== row.target;
      const on = target[0] === row.target;

      return (
        '<li class="cdc-dropdown__option' +
        (on ? " is-selected" : "") +
        (taken ? " is-taken" : "") +
        '" role="option" data-value="' +
        esc(target[0]) +
        '" aria-selected="' +
        (on ? "true" : "false") +
        '">' +
        esc(target[1]) +
        "</li>"
      );
    }

    let html =
      '<li class="cdc-dropdown__option' +
      (row.target ? "" : " is-selected") +
      '" role="option" data-value="" aria-selected="' +
      (row.target ? "false" : "true") +
      '">Odaberi odredište</li>';
    const copy = wooTargets.filter(function (target) {
      return extraAllowed(target[0]);
    });
    const attribute = copy.filter(function (target) {
      return "attribute" === target[2];
    });
    const taxonomy = copy.filter(function (target) {
      return "taxonomy" === target[2];
    });
    const acf = copy.filter(function (target) {
      return "acf" === target[2];
    });
    const product = copy.filter(function (target) {
      return "product" === target[2];
    });

    if (product.length) {
      html +=
        '<li class="cdc-dropdown__option is-header" role="presentation">' +
        esc(texts.productFields) +
        "</li>";
      html += product.map(option).join("");
    }

    if (attribute.length) {
      html +=
        '<li class="cdc-dropdown__option is-header" role="presentation">' +
        esc(texts.attributes) +
        "</li>";
      html += attribute.map(option).join("");
    }

    html += taxonomyGroupHtml(taxonomy, option);

    if (acf.length) {
      html +=
        '<li class="cdc-dropdown__option is-header" role="presentation">' +
        esc(texts.acf) +
        "</li>";
      html += acf.map(option).join("");
    }

    return html;
  }

  function taxonomyGroupHtml(targets, option) {
    if (!targets.length) {
      return "";
    }

    const order = [];
    const groups = Object.create(null);

    targets.forEach(function (target) {
      const title = target[3] || texts.taxonomies || "Taksonomije";

      if (!groups[title]) {
        groups[title] = [];
        order.push(title);
      }

      groups[title].push(target);
    });

    return order
      .map(function (title) {
        return (
          '<li class="cdc-dropdown__option is-header" role="presentation">' +
          esc(title) +
          "</li>" +
          groups[title].map(option).join("")
        );
      })
      .join("");
  }

  function renderExtraRows() {
    if (!fieldRows || !catalog.fields.length) {
      return;
    }

    fieldRows.querySelectorAll(".cdc-field-extra").forEach(function (row) {
      row.remove();
    });
    fieldRows.insertAdjacentHTML("beforeend", extraRowsHtml());
  }

  function extraRowById(id) {
    let found = null;

    (catalog.extraRows || []).forEach(function (row) {
      if (row.id === id) {
        found = row;
      }
    });

    return found;
  }

  function fieldsPayload() {
    const out = {};

    catalog.fields.forEach(function (field) {
      const primary = catalog.targets[field.key] || "";
      const extras = [];

      catalog.extraRows.forEach(function (row) {
        if (
          row.source === field.key &&
          row.target &&
          extraAllowed(row.target) &&
          row.target !== primary &&
          -1 === extras.indexOf(row.target)
        ) {
          extras.push(row.target);
        }
      });

      out[field.key] = primary && extras.length ? [primary].concat(extras) : primary;
    });

    Object.keys(catalog.targets).forEach(function (key) {
      if (!out[key] && catalog.targets[key]) {
        out[key] = catalog.targets[key];
      }
    });

    (catalog.extraRows || []).forEach(function (row) {
      if (!row.source || !row.target || !extraAllowed(row.target)) {
        return;
      }

      const current = out[row.source];
      const list = Array.isArray(current) ? current.slice() : current ? [current] : [];

      if (-1 === list.indexOf(row.target)) {
        list.push(row.target);
      }

      out[row.source] = list.length > 1 ? list : list[0] || "";
    });

    return out;
  }

  function activeMappings() {
    const seen = {};
    let total = 0;

    function add(source, target) {
      const id = source + "\0" + target;

      if (!source || !target || seen[id]) {
        return;
      }

      if ("images" === target && !catalog.importImages) {
        return;
      }

      if ("gallery" === target && !catalog.importGallery) {
        return;
      }

      seen[id] = true;
      total += 1;
    }

    Object.keys(catalog.targets).forEach(function (key) {
      const value = catalog.targets[key];

      if (Array.isArray(value)) {
        value.forEach(function (item) {
          add(key, item);
        });
      } else {
        add(key, value);
      }
    });
    (catalog.extraRows || []).forEach(function (row) {
      add(row.source, row.target);
    });

    return total;
  }

  function updateFieldCount() {
    const used = guided()
      ? activeMappings()
      : catalog.fields.filter(function (field) {
        return !!catalog.targets[field.key] || !!variationRole(field.key);
      }).length;

    if (fieldCount) {
      if (guided()) {
        fieldCount.hidden = true;
      } else {
        fieldCount.hidden = false;
        fieldCount.textContent =
          "Preuzima se " +
          count(used) +
          " od " +
          count(catalog.fields.length) +
          " " +
          plural(catalog.fields.length, "polja", "polja", "polja");
      }
    }

    syncSummary();
  }

  const autoButton = document.getElementById("cbc-field-auto");

  if (autoButton) {
    autoButton.addEventListener("click", function () {
      autoMap(true);
    });
  }

  const extraButton = document.getElementById("cbc-field-extra");

  if (extraButton) {
    extraButton.addEventListener("click", function () {
      catalog.extraRows.push({
        id: "x" + ++extraSeq,
        source: "",
        target: "",
      });
      renderFields();
    });
  }

  function releaseTarget(target, keep) {
    Object.keys(catalog.targets).forEach(function (key) {
      if (
        catalog.targets[key] === target &&
        !catalog.locked.has(key) &&
        (!keep || keep.source !== key)
      ) {
        catalog.targets[key] = "";
      }
    });

    catalog.extraRows.forEach(function (row) {
      if (row.target === target && (!keep || keep.id !== row.id)) {
        row.target = "";
      }
    });
  }

  fieldRows.addEventListener("change", function (e) {
    if (e.target.disabled) {
      return;
    }

    if (e.target.matches("[data-availability-mode]")) {
      availabilityState().mode = "codes" === e.target.value ? "codes" : "quantity";
      renderFields();
      return;
    }

    if (e.target.matches("[data-availability-min]")) {
      availabilityState().minimum = Math.max(0, parseInt(e.target.value, 10) || 0);
      return;
    }

    if (e.target.matches("[data-availability-value]")) {
      const rule = availabilityState().rules[Number(e.target.dataset.index)];

      if (rule) {
        rule.value = e.target.value;
      }

      return;
    }

    if (e.target.matches("[data-availability-status]")) {
      const rule = availabilityState().rules[Number(e.target.dataset.index)];

      if (rule) {
        rule.status = "instock" === e.target.value ? "instock" : "outofstock";
      }

      return;
    }

    if (e.target.matches("[data-availability-confirm]")) {
      catalog.availabilityConfirm = !!e.target.checked;
      return;
    }

    if (e.target.matches("[data-import-stock]")) {
      catalog.importStock = !!e.target.checked;
    } else if (e.target.matches("[data-import-images]")) {
      catalog.importImages = !!e.target.checked;

      if (catalog.importImages) {
        usePreparedImage();
      }
    } else if (e.target.matches("[data-import-gallery]")) {
      catalog.importGallery = !!e.target.checked;

      if (catalog.importGallery) {
        useRecommendedGallery();
      }
    } else {
      return;
    }

    renderFields();
  });

  fieldRows.addEventListener("input", function (e) {
    if (!e.target.matches("[data-field-search]")) {
      return;
    }

    const query = e.target.value.trim().toLowerCase();
    const menu = e.target.closest(".cdc-dropdown__menu");

    if (!menu) {
      return;
    }

    menu.querySelectorAll(".cdc-dropdown__option").forEach(function (option) {
      if (option.classList.contains("is-header")) {
        return;
      }

      option.hidden = !!query && (option.textContent || "").toLowerCase().indexOf(query) < 0;
    });

    menu.querySelectorAll(".cdc-dropdown__option.is-header").forEach(function (header) {
      let next = header.nextElementSibling;
      let visible = false;

      while (next && !next.classList.contains("is-header")) {
        if (!next.hidden && next.classList.contains("cdc-dropdown__option")) {
          visible = true;
        }

        next = next.nextElementSibling;
      }

      header.hidden = !visible;
    });
  });

  fieldRows.addEventListener("click", function (e) {
    const addRule = e.target.closest("[data-availability-add]");
    const removeRule = e.target.closest("[data-availability-remove]");

    if (addRule) {
      e.preventDefault();
      availabilityState().rules.push({ value: "", status: "" });
      renderFields();
      return;
    }

    if (removeRule) {
      e.preventDefault();
      availabilityState().rules.splice(Number(removeRule.dataset.index), 1);
      renderFields();
      return;
    }

    if (e.target.closest(".cdc-dropdown__search")) {
      e.stopPropagation();
    }
  });

  // One WooCommerce field takes one supplier field; picking it again moves it here.
  fieldRows.addEventListener("click", function (e) {
    const remove = e.target.closest("[data-extra-remove]");

    if (remove) {
      e.preventDefault();
      const row = remove.closest("tr[data-extra-id]");
      const id = row ? row.dataset.extraId : "";

      catalog.extraRows = catalog.extraRows.filter(function (item) {
        return item.id !== id;
      });
      renderFields();
      return;
    }

    const extra = e.target.closest("[data-extra-source], [data-extra-target]");
    const trigger = e.target.closest(".cdc-dropdown__trigger");
    const option = e.target.closest(".cdc-dropdown__option");
    const dropdown = e.target.closest("[data-field-picker]");

    if (extra && trigger) {
      e.preventDefault();
      e.stopPropagation();

      const wasOpen = extra.classList.contains("is-open");

      closeFieldMenus();
      closeWooMenu();

      if (!wasOpen) {
        extra.classList.add("is-open");
        trigger.setAttribute("aria-expanded", "true");

        if (window.cbcDropdown) {
          window.cbcDropdown.place(extra);
        }

        const extraSearch = extra.querySelector("[data-field-search]");

        if (extraSearch) {
          extraSearch.focus();
        }
      }

      return;
    }

    if (extra && option && !option.classList.contains("is-header")) {
      e.preventDefault();
      e.stopPropagation();

      const row = extra.closest("tr[data-extra-id]");
      const item = row ? extraRowById(row.dataset.extraId) : null;
      const value = option.dataset.value || "";

      if (!item || option.classList.contains("is-taken")) {
        closeFieldMenus();
        return;
      }

      if (extra.hasAttribute("data-extra-source")) {
        item.source = value;

        if (
          item.target &&
          (item.target === (catalog.targets[value] || "") ||
            catalog.extraRows.some(function (other) {
              return other.id !== item.id && other.target === item.target;
            }))
        ) {
          item.target = "";
        }
      } else if (value) {
        releaseTarget(value, { id: item.id, source: item.source });
        item.target = value;
      } else {
        item.target = "";
      }

      closeFieldMenus();
      renderFields();
      return;
    }

    if (trigger && dropdown) {
      e.preventDefault();
      e.stopPropagation();

      if (dropdown.classList.contains("is-disabled")) {
        return;
      }

      const wasOpen = dropdown.classList.contains("is-open");

      closeFieldMenus();
      closeWooMenu();

      if (!wasOpen) {
        dropdown.classList.add("is-open");
        trigger.setAttribute("aria-expanded", "true");

        if (window.cbcDropdown) {
          window.cbcDropdown.place(dropdown);
        }

        const fieldSearch = dropdown.querySelector("[data-field-search]");

        if (fieldSearch) {
          fieldSearch.focus();
        }
      }

      return;
    }

    if (!option || !dropdown || option.classList.contains("is-header")) {
      return;
    }

    e.preventDefault();
    e.stopPropagation();

    if (option.hasAttribute("data-gallery-pick")) {
      e.preventDefault();
      e.stopPropagation();

      if (!option.closest(".cdc-dropdown.is-disabled")) {
        toggleGallery(option.dataset.value || "");
      }

      return;
    }

    if (option.dataset.guided) {
      e.preventDefault();
      e.stopPropagation();
      applyGuidedChoice(option.dataset.guided, option.dataset.value || "");
      closeFieldMenus();
      return;
    }

    const row = option.closest("tr[data-field-key]");
    const key = row ? row.dataset.fieldKey : "";
    const target = option.dataset.value || "";

    if (!key) {
      return;
    }

    if (option.classList.contains("is-taken")) {
      closeFieldMenus();
      return;
    }

    setFieldTarget(key, target);
    closeFieldMenus();
  });

  const variationDialog = document.getElementById("cbc-variation-map");

  if (variationDialog) {
    variationDialog.querySelectorAll("[data-variation-cancel]").forEach(function (button) {
      button.addEventListener("click", function () {
        closeVariationModal(true);
      });
    });

    const variationSave = variationDialog.querySelector("[data-variation-save]");

    if (variationSave) {
      variationSave.addEventListener("click", saveVariationModal);
    }

    variationDialog.addEventListener("cancel", function (event) {
      event.preventDefault();
      closeVariationModal(true);
    });

    variationDialog.addEventListener("click", function (event) {
      const trigger = event.target.closest(".cdc-dropdown__trigger");
      const option = event.target.closest(".cdc-dropdown__option");
      const dropdown = event.target.closest(".cdc-dropdown");

      if (!dropdown) {
        closeVariationMenus();
        return;
      }

      if (trigger) {
        event.preventDefault();
        event.stopPropagation();

        const wasOpen = dropdown.classList.contains("is-open");

        closeVariationMenus();

        if (!wasOpen) {
          dropdown.classList.add("is-open");
          trigger.setAttribute("aria-expanded", "true");

          if (window.cbcDropdown) {
            window.cbcDropdown.place(dropdown);
          }
        }

        return;
      }

      if (!option || option.classList.contains("is-header")) {
        return;
      }

      event.preventDefault();
      event.stopPropagation();

      const value = option.dataset.value || "";
      const text = dropdown.querySelector(".cdc-dropdown__trigger-text");
      const button = dropdown.querySelector(".cdc-dropdown__trigger");

      dropdown.dataset.value = value;
      dropdown.classList.toggle("is-empty", !value);
      dropdown.querySelectorAll(".cdc-dropdown__option").forEach(function (item) {
        const on = item === option;

        item.classList.toggle("is-selected", on);
        item.setAttribute("aria-selected", on ? "true" : "false");
      });

      if (text) {
        text.textContent = option.textContent.trim();
      }

      if (button) {
        button.classList.toggle("is-empty", !value);
      }

      closeVariationMenus();
    });
  }

  // ---------------------------------------------------------------------------
  // Summary cards and save
  // ---------------------------------------------------------------------------

  function sourceCount() {
    const block = fieldsBlock(catalog.supplier);

    if (!block) {
      return "1";
    }

    const cards = block.querySelectorAll(".cdc-source");

    if (cards.length) {
      return String(cards.length);
    }

    const prepared = block.querySelectorAll(".cdc-sources__prepared li");

    return prepared.length ? String(prepared.length) : "1";
  }

  function setSummary(name, text) {
    form
      .querySelectorAll('[data-cbc-summary="' + name + '"]')
      .forEach(function (el) {
        el.textContent = text;
      });
  }

  function syncSummary() {
    const state = catalog.state || {};
    const chosen = catalog.loaded
      ? selection()
      : { categories: 0, products: 0, available: 0, requested: 0 };
    const brands = brandSelection();
    const used = guided()
      ? activeMappings()
      : catalog.fields.filter(function (field) {
        return !!catalog.targets[field.key] || !!variationRole(field.key);
      }).length;

    setSummary("label", catalog.label || "—");
    setSummary(
      "catalog",
      state.products
        ? count(state.products) +
            " " +
            plural(state.products, "artikl", "artikla", "artikala") +
            " (" +
            stockHint(state.available, state.requested || 0) +
            ")"
        : "—",
    );
    setSummary(
      "refreshed",
      state.refreshed_at
        ? dates.format(new Date(state.refreshed_at * 1000))
        : "—",
    );
    setSummary("cats", count(chosen.categories));
    setSummary(
      "products",
      withStock(chosen.products, chosen.available, chosen.requested),
    );
    setSummary("brands", catalog.brandsReady ? count(brands.brands) : "—");
    setSummary(
      "selection",
      catalog.brandsReady
        ? withStock(brands.products, brands.available, brands.requested)
        : "—",
    );
    setSummary("fields", guided() ? count(used) + " mapiranih polja" : count(used) + " od " + count(catalog.fields.length));
    setSummary("mapped", count(used));
    setSummary("photos", catalog.importImages ? "Uključeno" : "Isključeno");
    setSummary("gallery", catalog.importGallery ? "Uključeno" : "Isključeno");
    setSummary("sources", sourceCount());
    setSummary("connection", catalog.supplier ? (catalog.partial ? "Katalog se još priprema" : "Povezano") : "—");
    setSummary("selectionCount", count(chosen.products));
    setSummary("available", count(chosen.available));
    setSummary("unavailable", count(Math.max(0, chosen.products - chosen.available - chosen.requested)));
    setSummary("requested", count(chosen.requested));
    form.querySelectorAll('[data-cbc-summary-row="requested"]').forEach(function (row) {
      row.hidden = chosen.requested < 1;
    });

    const margin = defaultMargin();

    setSummary("margin", margin.value + " % (" + margin.from + ")");

    if (pricingCard) {
      const amount = function (key, suffix) {
        const input = pricingCard.querySelector('[data-cbc-pricing="' + key + '"]');

        if (!input) {
          return "—";
        }

        const own = input.value.trim();

        if ("" !== own) {
          return own + " " + suffix;
        }

        const fallback = (input.placeholder || "").trim();

        return "" !== fallback ? fallback + " " + suffix + " (Postavke)" : "—";
      };
      const rounding = pricingCard.querySelector(".cdc-dropdown__trigger-text");

      setSummary("minProfit", amount("min_profit", "€"));
      setSummary("vat", amount("vat", "%"));
      setSummary("rounding", rounding ? rounding.textContent.trim() : "—");
    }
    setSummary(
      "catMargins",
      count(
        Object.keys(catalog.catMargins).filter(function (id) {
          const node = catalog.nodes.get(id);

          return node && (node.sel > 0 || node.allSel > 0);
        }).length,
      ),
    );
    setSummary(
      "brandMargins",
      count(
        new Set(
          Object.keys(catalog.brandMargins).concat(
            Object.keys(catalog.brandCatMargins),
          ),
        ).size,
      ),
    );
    setSummary(
      "articleMargins",
      count(Object.keys(catalog.articleMargins).length),
    );
  }

  function setSaving(on) {
    saving = on;

    form.querySelectorAll('[data-wizard="save"]').forEach(function (button) {
      button.disabled = on;

      if (on) {
        button.dataset.label = button.innerHTML;
        button.textContent = texts.saving;
      } else if (button.dataset.label) {
        button.innerHTML = button.dataset.label;
      }
    });

    form
      .querySelectorAll('[data-footer-step="4"] [data-wizard="prev"], [data-footer-step="3"] [data-wizard="prev"]')
      .forEach(function (button) {
        button.disabled = on;
      });
  }

  // A tab saves the whole choice, so it needs the catalog and at least one category.
  function readyToSave() {
    if (!catalog.loaded || catalog.partial) {
      showError(saveError, catalog.partial ? texts.catalogWait : texts.notLoaded, false);
      return false;
    }

    if (0 === selection().products) {
      showTab("categories");
      showError(catalogError, texts.noCategories, false);
      return false;
    }

    return true;
  }

  function supplierName() {
    const input = form.querySelector('[name="credentials[custom][label]"]');
    const typed = input && input.value ? input.value.trim() : "";

    if (typed && "Univerzalno povezivanje" !== typed) {
      return typed;
    }

    const remembered =
      catalog.label && catalog.label !== catalog.supplier
        ? String(catalog.label).trim()
        : "";

    return remembered && "Univerzalno povezivanje" !== remembered ? remembered : "";
  }

  function save(skip) {
    const body = new FormData();

    hideNotice(saveError);
    hideNotice(saveSuccess);

    if (!fieldsReady()) {
      return;
    }

    if (tabs && !readyToSave()) {
      return;
    }

    body.set("action", "cbc_save_supplier");
    body.set("cbc_supplier", catalog.supplier);

    if (isCustom(catalog.supplier)) {
      const typed = supplierName();

      if (typed) {
        body.set("cbc_custom_label", typed);
      }
    }

    if (skip) {
      body.set("skip_import", "1");
    }
    const payload = {
      categories: Array.from(catalog.selected),
      woo: wooForSelection(),
      fields: fieldsPayload(),
      margins: marginsForSave(),
    };

    if (guided()) {
      payload.import_images = !!catalog.importImages;
      payload.import_gallery = !!catalog.importGallery;

      if (!tabs || document.querySelector(".step-fields.is-active")) {
        const availability = availabilityState();

        payload.availability = availability;
        payload.availability_confirm = !!catalog.availabilityConfirm || !settings.availabilityHold;
        payload.import_stock = payload.availability_confirm;
        payload.features = {
          stock: true,
          images: !!catalog.importImages,
          gallery: !!catalog.importGallery,
        };
      }
    }

    if (isCustom(catalog.supplier)) {
      payload.variations = catalog.variations;
    }

    body.set("settings", JSON.stringify(payload));

    setSaving(true);

    post(body)
      .then(function (result) {
        if (!result || !result.success) {
          setSaving(false);
          showError(
            saveError,
            result && result.data && result.data.message,
            false,
          );
          return;
        }

        if (!tabs) {
          window.location.assign(result.data.redirect);
          return;
        }

        setSaving(false);
        showNotice(saveSuccess, texts.savedSettings);
      })
      .catch(function () {
        setSaving(false);
        showError(saveError, texts.network, false);
      });
  }

  syncSupplierFields();

  if (tabs && settings.resume) {
    catalog.supplier = settings.resume;
    catalog.label = tabs.label;
    loadCatalog(false);
    syncSummary();

    if (
      isCustom(settings.resume) &&
      settings.customKeys &&
      settings.customKeys.confirmed
    ) {
      rememberBrand(
        settings.customKeys.map && settings.customKeys.map.brand
          ? settings.customKeys.map.brand
          : "",
      );

      if (!brandStep() && "brands" === currentTab) {
        showTab("categories");
      }
    }

  } else if (settings.resume && isCustom(settings.resume)) {
    const input = document.getElementById("cbc-custom-id");
    const radio = form.querySelector(
      'input[name="cbc_supplier"][value="custom"]',
    );
    const keys = settings.customKeys || null;
    const block = fieldsBlock("custom");

    if (input) {
      input.value = settings.resume;
    }

    if (radio) {
      radio.checked = true;
      syncSupplierFields();
    }

    if (block && keys && keys.label) {
      block.dataset.supplierLabel = keys.label;
    }

    if (keys && keys.confirmed) {
      rememberBrand(keys.map && keys.map.brand ? keys.map.brand : "");
    }

    followConnection(settings.resume);
  } else if (settings.resume) {
    const radio = form.querySelector(
      'input[name="cbc_supplier"][value="' + settings.resume + '"]',
    );

    if (radio) {
      radio.checked = true;
      syncSupplierFields();
      followConnection(settings.resume);
    }
  }
})();
