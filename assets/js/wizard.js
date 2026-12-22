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
  const POLL_WAIT = 30000;

  const panels = form.querySelectorAll(".cdc-wizard-panel");
  const stepEls = document.querySelectorAll(".cdc-wizard-step");
  const supplierNotice = document.getElementById("cbc-supplier-notice");
  const errorNotice = document.getElementById("cbc-connection-error");
  const waitNotice = document.getElementById("cbc-connection-wait");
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

  // An own supplier maps its fields before the categories, so brands follow the field mapped to Brand
  // (2.1.8). Quick Connect keeps its order.
  function steps() {
    const list = isCustom(selectedSupplier())
      ? [1, 2, 5, 3, 4]
      : [1, 2, 3, 4, 5];

    return list.filter(function (step) {
      return 4 !== step || brandStep();
    });
  }

  function after(step) {
    const list = steps();
    const at = list.indexOf(step);

    return at >= 0 && at < list.length - 1 ? list[at + 1] : 0;
  }

  function previous(step) {
    const list = steps();
    const at = list.indexOf(step);

    return at > 0 ? list[at - 1] : 1;
  }

  // The stepper follows the order; the last step carries the save buttons.
  function syncOrder() {
    const wrap = document.querySelector(".cdc-wizard-steps");
    const list = isCustom(selectedSupplier()) ? [1, 2, 5, 3, 4] : [1, 2, 3, 4, 5];

    if (wrap) {
      list.forEach(function (step) {
        const el = wrap.querySelector('.cdc-wizard-step[data-step="' + step + '"]');

        if (el) {
          wrap.appendChild(el);
        }
      });
    }

    syncBrandStep();

    form.querySelectorAll("[data-footer-step]").forEach(function (el) {
      const last = 0 === after(parseInt(el.dataset.footerStep, 10));

      el.querySelectorAll("[data-wizard-last]").forEach(function (part) {
        part.hidden = !last;
      });
      el.querySelectorAll("[data-wizard-more]").forEach(function (part) {
        part.hidden = last;
      });
    });
  }

  function goToStep(step) {
    const list = steps();
    const at = list.indexOf(step);

    panels.forEach(function (panel) {
      panel.classList.toggle(
        "is-active",
        parseInt(panel.dataset.step, 10) === step,
      );
    });

    syncOrder();

    stepEls.forEach(function (el) {
      const num = list.indexOf(parseInt(el.dataset.step, 10));

      el.classList.toggle("is-done", num >= 0 && num < at);
      el.classList.toggle("is-active", num === at);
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

  function categoriesReady() {
    if (!catalog.loaded || 0 === selection().products) {
      showError(catalogError, texts.noCategories, false);
      return false;
    }

    hideNotice(catalogError);
    return true;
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
      return;
    }

    if (3 === step && !categoriesReady()) {
      return;
    }

    if (5 === step && (!catalog.loaded || !fieldsReady())) {
      return;
    }

    const to = after(step);

    if (to) {
      goToStep(to);
    }
  }

  // The field mapped to Brand on the Polja tab (2.1.8); "" when none.
  function brandField() {
    const key = Object.keys(catalog.targets || {}).find(function (field) {
      return "brand" === catalog.targets[field];
    });

    if (key) {
      return key;
    }

    const row = (catalog.extraRows || []).find(function (item) {
      return item.source && "brand" === item.target;
    });

    return row ? row.source : "";
  }

  // An own supplier with no field mapped to Brand skips the brand step, the same way Starter does.
  function brandStep() {
    if (!settings.brandMargin) {
      return false;
    }

    return !isCustom(selectedSupplier()) || "" !== brandField();
  }

  function syncBrandStep() {
    const wrap = document.querySelector(".cdc-wizard-steps");
    const step = document.querySelector('.cdc-wizard-step[data-step="4"]');
    const hide = settings.brandMargin && !brandStep();

    if (step) {
      step.classList.toggle("is-skipped", hide);
    }

    // Connectors and numbers between the steps that are shown, in their order.
    if (wrap) {
      wrap.querySelectorAll(".cdc-wizard-step__connector").forEach(function (el) {
        el.remove();
      });

      const shown = Array.from(
        wrap.querySelectorAll(".cdc-wizard-step:not(.is-skipped)"),
      );

      shown.forEach(function (el, at) {
        const num = el.querySelector(".cdc-wizard-step__num");

        if (num) {
          num.textContent = String(at + 1);
        }

        if (at < shown.length - 1) {
          const connector = document.createElement("div");

          connector.className = "cdc-wizard-step__connector";
          shown[at + 1].before(connector);
        }
      });
    }

    document
      .querySelectorAll('.navigation [data-cbc-tab="brands"]')
      .forEach(function (link) {
        const item = link.closest(".navigation__item");

        if (item) {
          item.hidden = hide;
        }
      });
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
    syncOrder();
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

        const menu = group.querySelector("[data-choice-menu]");

        if (menu) {
          menu.dataset.value = chosen ? chosen.value : "";
          menu.querySelector(".cdc-dropdown__trigger-text").textContent = chosen ? chosen.dataset.label || "" : "";
          menu.querySelectorAll(".cdc-dropdown__option").forEach(function (option) {
            const on = !!chosen && option.dataset.value === chosen.value;

            option.classList.toggle("is-selected", on);
            option.setAttribute("aria-selected", on ? "true" : "false");
          });
        }
      });

      block.querySelectorAll("[data-show-when]").forEach(function (row) {
        row.hidden = !showWhenMatches(row.dataset.showWhen, values);
      });

      syncSourceRows(block);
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

    input.type = reveal ? "text" : "password";

    if (icon) {
      icon.classList.toggle("dashicons-visibility", !reveal);
      icon.classList.toggle("dashicons-hidden", reveal);
    }
  });

  function validate(block) {
    let valid = true;

    const dialog = block.matches("[data-source-modal]");

    block.querySelectorAll("[data-cbc-required]").forEach(function (input) {
      const row = input.closest(".cdc-form-row");

      // A source's fields are checked in its dialog, not with the whole form.
      if (!dialog && input.closest("[data-source-modal]")) {
        return;
      }

      const empty = !(row && row.hidden) && "" === input.value.trim() && !input.dataset.cbcKept;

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
  // Own supplier: its sources (2.1.8). The form's connection fields edit the chosen source; the list
  // goes to the server as JSON. Saved sources come without a secret: an empty password, key or
  // certificate keeps the saved one (Custom_Sources::keep()).
  // ---------------------------------------------------------------------------

  const SOURCE_TEXT = ["url", "user", "password", "header", "token", "host", "port", "catalog_path", "passphrase"];
  const SOURCE_FILES = ["p12", "client_file", "key_file", "ca_file"];
  const SOURCE_LOGIN = ["mode", "auth", "user", "password", "header", "token", "cert_mode", "p12", "client_file", "key_file", "ca_file", "passphrase", "host", "port"];

  function sourceInput(block, name) {
    return block.querySelector('[name="credentials[custom][' + name + ']"]');
  }

  function sourceRow(block, name) {
    const group = block.querySelector('[data-toggle-group="' + name + '"]');
    const input = group || sourceInput(block, name);

    return input ? input.closest(".cdc-form-row") : null;
  }

  function sourceChoice(block, name) {
    const chosen = block.querySelector('input[name="credentials[custom][' + name + ']"]:checked');

    return chosen ? chosen.value : "";
  }

  function setSourceChoice(block, name, value) {
    const radio = block.querySelector('input[name="credentials[custom][' + name + ']"][value="' + value + '"]');

    if (radio) {
      radio.checked = true;
    }
  }

  function sourceState(block) {
    if (block._cbcSources) {
      return block._cbcSources;
    }

    const box = block.querySelector("[data-sources]");

    if (!box) {
      return null;
    }

    let saved = [];

    try {
      saved = JSON.parse(box.querySelector("[data-sources-saved]").textContent || "[]");
    } catch (error) {
      saved = [];
    }

    const list = Array.isArray(saved) && saved.length ? saved : [{ id: "katalog", name: "Katalog", fresh: true }];

    block._cbcSources = { box: box, list: list, at: 0, files: {}, reading: [], epoch: 0, saved: Array.isArray(saved) && saved.length > 0, removed: {}, confirm: -1, timer: 0, modal: block.querySelector("[data-source-modal]"), before: null, added: false };

    // The source dialog's file inputs are read as soon as they are chosen.
    block.addEventListener("change", function (e) {
      const name = (e.target.name || "").replace(/^credentials\[custom\]\[(.+)\]$/, "$1");

      if (-1 !== SOURCE_FILES.indexOf(name) && e.target.files && e.target.files[0]) {
        readSourceFile(block, name, e.target.files[0]);
      }
    });

    bindSourceModal(block);

    box.addEventListener("click", function (e) {
      const add = e.target.closest("[data-sources-add]");
      const edit = e.target.closest("[data-source-edit]");
      const remove = e.target.closest("[data-source-remove]");
      const check = e.target.closest("[data-source-check]");
      const yes = e.target.closest("[data-source-remove-yes]");
      const no = e.target.closest("[data-source-remove-no]");

      if (yes) {
        e.preventDefault();
        removeSource(block, Number(yes.dataset.sourceRemoveYes), true);
      } else if (no) {
        e.preventDefault();
        sourceState(block).confirm = -1;
        drawSources(block);
      } else if (check) {
        e.preventDefault();
        checkSource(block, Number(check.dataset.sourceCheck));
      } else if (add) {
        e.preventDefault();
        addSource(block);
      } else if (edit) {
        e.preventDefault();
        openSource(block, Number(edit.dataset.sourceEdit), false);
      } else if (remove) {
        e.preventDefault();
        removeSource(block, Number(remove.dataset.sourceRemove));
      }
    });

    block.querySelectorAll("[data-source-dropdown]").forEach(function (dropdown) {
      dropdown.addEventListener("click", function (e) {
        const trigger = e.target.closest(".cdc-dropdown__trigger");
        const option = e.target.closest(".cdc-dropdown__option");

        e.preventDefault();
        e.stopPropagation();

        if (trigger) {
          const open = !dropdown.classList.contains("is-open");

          dropdown.classList.remove("is-open", "is-drop-up");

          if (open) {
            dropdown.classList.add("is-open");

            if (window.cbcDropdown) {
              window.cbcDropdown.place(dropdown);
            }
          }

          return;
        }

        if (option && !option.classList.contains("is-header")) {
          dropdown.classList.remove("is-open", "is-drop-up");
          setSourceDropdown(block, dropdown.dataset.sourceDropdown, option.dataset.value || "");
          storeSource(block);
          loadSource(block);
        }
      });
    });

    return block._cbcSources;
  }

  function readSourceFile(block, name, file) {
    const state = sourceState(block);
    const epoch = state.epoch;
    const reading = new Promise(function (resolve) {
      const reader = new FileReader();

      reader.onload = function () {
        const data = String(reader.result || "");

        // A file chosen in a dialog that was closed with "Odustani" belongs to no source.
        if (epoch === state.epoch) {
          state.files[name] = data.slice(data.indexOf(",") + 1);
        }
        resolve();
      };
      reader.onerror = function () {
        resolve();
      };
      reader.readAsDataURL(file);
    });

    state.reading.push(reading);
  }

  function sourceDropdownChoices(block, id) {
    const state = sourceState(block);

    if (/_same$/.test(id)) {
      const choices = [{ value: "", label: "Vlastiti pristupni podaci" }];
      const current = state.list[state.at] || {};

      state.list.forEach(function (source, index) {
        if (index < state.at && !source.same) {
          choices.push({ value: source.id || "#" + index, label: "Isti kao „" + (source.name || "Izvor " + (index + 1)) + "”" });
        }
      });

      // The login of a saved source removed in this edit: copied into this one when saved.
      if (current.same && state.removed[current.same]) {
        choices.push({ value: current.same, label: "Pristupni podaci uklonjenog izvora „" + state.removed[current.same] + "”" });
      }

      return choices;
    }

    if (/_join_(main|own)$/.test(id)) {
      const own = /_join_own$/.test(id);
      const source = state.list[state.at] || {};
      const keys = (own ? source.keys : state.list[0] && state.list[0].keys) || {};
      const found = source.join ? source.join[own ? "offers" : "catalog"] : "";
      const choices = [{ value: "", label: found ? "Prema prijedlogu: " + (keys[found] || found) : "Odaberi polje" }];

      Object.keys(keys).forEach(function (key) {
        choices.push({ value: key, label: keys[key] });
      });

      return choices;
    }

    const dropdown = block.querySelector('[data-source-dropdown="' + id + '"]');
    const options = JSON.parse(dropdown.querySelector(".cdc-dropdown__menu").dataset.options || "{}");

    return Object.keys(options).map(function (key) {
      return { value: key, label: options[key] };
    });
  }

  function setSourceDropdown(block, id, value) {
    const dropdown = block.querySelector('[data-source-dropdown="' + id + '"]');
    const input = document.getElementById(id);

    if (!dropdown || !input) {
      return;
    }

    input.value = value;
    fillVariationPicker(dropdown, value, sourceDropdownChoices(block, id));
    dropdown.classList.remove("is-empty");
    dropdown.querySelector(".cdc-dropdown__trigger").classList.remove("is-empty");
  }

  // The form's fields into the chosen source.
  function storeSource(block) {
    const state = sourceState(block);
    const source = state.list[state.at];

    if (!source) {
      return;
    }

    const name = sourceInput(block, "source_name");
    const same = sourceInput(block, "same");
    const every = sourceInput(block, "every");

    if (name) {
      source.name = name.value.trim() || source.name;
    }

    const plain = sourceInput(block, "plain");

    if (plain) {
      source.plain = plain.value;
    }

    if (state.at > 0) {
      source.same = same ? same.value : "";
      source.every = every ? every.value : "";

      const main = sourceInput(block, "join_main");
      const own = sourceInput(block, "join_own");

      if (main && own) {
        source.join_main = main.value;
        source.join_own = own.value;

        // One side chosen: the other is the suggested one, so the pair is whole.
        if (source.join_main && !source.join_own && source.join) {
          source.join_own = source.join.offers || "";
        } else if (source.join_own && !source.join_main && source.join) {
          source.join_main = source.join.catalog || "";
        }
      }
    }

    if (!source.same) {
      source.mode = sourceChoice(block, "mode") || "link";
      source.auth = sourceChoice(block, "auth");
      source.cert_mode = sourceChoice(block, "cert_mode");
    }

    SOURCE_TEXT.forEach(function (key) {
      const input = sourceInput(block, key);

      if (input) {
        source["catalog_path" === key ? "path" : key] = input.value;
      }
    });

    Object.keys(state.files).forEach(function (key) {
      source[key] = state.files[key];
    });

    state.files = {};
  }

  // The chosen source into the form's fields.
  function loadSource(block) {
    const state = sourceState(block);
    const source = state.list[state.at];
    const login = source.same ? findSource(state, source.same) : source;

    setSourceChoice(block, "mode", (login && login.mode) || "link");
    setSourceChoice(block, "auth", (login && login.auth) || "embedded");

    if (login && login.cert_mode) {
      setSourceChoice(block, "cert_mode", login.cert_mode);
    }

    SOURCE_TEXT.forEach(function (key) {
      const input = sourceInput(block, key);

      if (!input) {
        return;
      }

      input.value = source["catalog_path" === key ? "path" : key] || ("port" === key && "ftp" === (login && login.mode) ? "22" : "");

      // Saved secrets never come back: empty keeps them.
      const kept = ("password" === key || "token" === key) && source.secret && !source[key];
      const url = "url" === key && source.url_kept && !source.url;

      input.placeholder = kept || url ? "Spremljeno: ostavi prazno za istu vrijednost" : "";
      if (kept || url) {
        input.dataset.cbcKept = "1";
      } else {
        delete input.dataset.cbcKept;
      }
    });

    SOURCE_FILES.forEach(function (key) {
      const input = sourceInput(block, key);

      if (input) {
        input.value = "";
        if (source.cert) {
          input.dataset.cbcKept = "1";
        } else {
          delete input.dataset.cbcKept;
        }
      }
    });

    const name = sourceInput(block, "source_name");

    if (name) {
      name.value = source.name || "";
    }

    setSourceDropdown(block, sourceInput(block, "plain") ? sourceInput(block, "plain").id : "", source.plain || "");
    setSourceDropdown(block, sourceInput(block, "same") ? sourceInput(block, "same").id : "", source.same || "");
    setSourceDropdown(block, sourceInput(block, "every") ? sourceInput(block, "every").id : "", source.every || (state.at > 0 ? "offers" : "catalog"));
    setSourceDropdown(block, sourceInput(block, "join_main") ? sourceInput(block, "join_main").id : "", source.join_main || "");
    setSourceDropdown(block, sourceInput(block, "join_own") ? sourceInput(block, "join_own").id : "", source.join_own || "");

    syncToggleGroups();
    drawSources(block);
  }

  function findSource(state, ref) {
    const place = /^#(\d+)$/.exec(ref || "");

    return place ? state.list[Number(place[1])] : state.list.find(function (source) {
      return source.id === ref;
    });
  }

  // ---- The source dialog: one source at a time. "Spremi izvor" only changes the list in the browser (the
  // connection is saved with "Poveži" / "Spremi"); "Odustani" puts the source back as it was.

  const SOURCE_STATUS = ["count", "error", "read", "checking", "joined", "join", "keys", "options", "ambiguous", "users", "shown", "edited"];

  function sourceDraft(source) {
    const copy = Object.assign({}, source || {});

    SOURCE_STATUS.forEach(function (key) {
      delete copy[key];
    });

    return JSON.stringify(copy);
  }

  function openSource(block, index, added) {
    const state = sourceState(block);
    const source = state.list[index];

    if (!state.modal || !source) {
      return;
    }

    state.at = index;
    state.added = added;
    state.before = JSON.parse(JSON.stringify(source));
    state.files = {};
    state.epoch++;
    loadSource(block);

    state.modal.querySelectorAll(".cdc-form-row.has-error").forEach(function (row) {
      row.classList.remove("has-error");
    });
    state.modal.querySelector("[data-source-modal-error]").hidden = true;
    state.modal.querySelector("[data-source-modal-title]").textContent = added
      ? "Novi izvor podataka"
      : 0 === index
        ? "Glavni izvor: katalog"
        : "Uredi izvor „" + (source.name || "Izvor " + (index + 1)) + "”";

    if (!state.modal.open) {
      state.modal.showModal();
    }

    const name = sourceInput(block, "source_name");

    if (name && added) {
      name.select();
    }
  }

  function closeSource(block) {
    const state = sourceState(block);

    state.modal.querySelectorAll(".cdc-dropdown.is-open").forEach(function (open) {
      open.classList.remove("is-open", "is-drop-up");
    });

    if (state.modal.open) {
      state.modal.close();
    }

    state.before = null;
    state.added = false;
  }

  function cancelSource(block) {
    const state = sourceState(block);

    if (!state.modal || !state.modal.open) {
      return;
    }

    state.epoch++;
    state.files = {};
    state.reading = [];

    if (state.added) {
      state.list.splice(state.at, 1);
      state.at = 0;
    } else if (state.before) {
      state.list[state.at] = state.before;
    }

    closeSource(block);
    // The form's fields follow the list again, so nothing typed in the dialog is sent.
    loadSource(block);
  }

  function saveSource(block) {
    const state = sourceState(block);
    const modal = state.modal;

    if (!modal || !modal.open) {
      return;
    }

    if (!validate(modal)) {
      modal.querySelector("[data-source-modal-error]").hidden = false;
      return;
    }

    const at = state.at;
    const before = state.before;

    Promise.all(state.reading).then(function () {
      state.reading = [];
      storeSource(block);

      const source = state.list[at];

      if (source && !source.fresh && before && sourceDraft(before) !== sourceDraft(source)) {
        source.edited = true;
      }

      closeSource(block);
      drawSources(block);
    });
  }

  function addSource(block) {
    const state = sourceState(block);

    state.list.push({ id: "", name: "Izvor " + (state.list.length + 1), fresh: true, every: "offers" });
    openSource(block, state.list.length - 1, true);
  }

  function bindSourceModal(block) {
    const modal = block.querySelector("[data-source-modal]");

    if (!modal) {
      return;
    }

    modal.addEventListener("cancel", function (e) {
      e.preventDefault();
      cancelSource(block);
    });

    modal.addEventListener("click", function (e) {
      if (e.target.closest("[data-source-modal-cancel]")) {
        e.preventDefault();
        cancelSource(block);
        return;
      }

      if (e.target.closest("[data-source-modal-save]")) {
        e.preventDefault();
        saveSource(block);
        return;
      }

      if (!e.target.closest(".cdc-dropdown")) {
        modal.querySelectorAll(".cdc-dropdown.is-open").forEach(function (open) {
          open.classList.remove("is-open", "is-drop-up");
        });
      }
    });

    // Method, login and certificate: a compact dropdown over the radios the form sends.
    modal.querySelectorAll("[data-choice-menu]").forEach(function (dropdown) {
      dropdown.addEventListener("click", function (e) {
        const trigger = e.target.closest(".cdc-dropdown__trigger");
        const option = e.target.closest(".cdc-dropdown__option");

        e.preventDefault();
        e.stopPropagation();

        if (trigger) {
          const open = !dropdown.classList.contains("is-open");

          modal.querySelectorAll(".cdc-dropdown.is-open").forEach(function (other) {
            other.classList.remove("is-open", "is-drop-up");
          });

          if (open) {
            dropdown.classList.add("is-open");

            if (window.cbcDropdown) {
              window.cbcDropdown.place(dropdown);
            }
          }

          return;
        }

        if (option) {
          const radio = dropdown.closest("[data-toggle-group]").querySelector('input[value="' + option.dataset.value + '"]');

          dropdown.classList.remove("is-open", "is-drop-up");

          if (radio && !radio.checked) {
            radio.checked = true;
            radio.dispatchEvent(new Event("change", { bubbles: true }));
          }
        }
      });
    });
  }

  function sourceUsers(state, index) {
    const gone = state.list[index];

    return state.list.filter(function (source, at) {
      const place = /^#(\d+)$/.exec(source.same || "");

      return at !== index && source.same && ((gone.id && source.same === gone.id) || (place && Number(place[1]) === index));
    });
  }

  function removeSource(block, index, confirmed) {
    const state = sourceState(block);
    const gone = state.list[index];

    if (index < 1 || !gone) {
      return;
    }

    storeSource(block);

    const users = sourceUsers(state, index);

    // Other sources use this one's login: say so first.
    if (users.length && !confirmed) {
      state.confirm = index;
      drawSources(block);
      return;
    }

    state.confirm = -1;
    state.list.splice(index, 1);

    users.forEach(function (source) {
      if (gone.id && !gone.fresh) {
        // Saved: the server copies its login into them (the browser never had its secrets).
        source.same = gone.id;
        state.removed[gone.id] = gone.name || "";
      } else {
        // Entered in this edit: its fields go with them.
        SOURCE_LOGIN.concat(SOURCE_FILES).forEach(function (key) {
          if (undefined !== gone[key]) {
            source[key] = gone[key];
          }
        });
        source.same = "";
      }
    });

    state.list.forEach(function (source) {
      const place = /^#(\d+)$/.exec(source.same || "");

      if (place && Number(place[1]) > index) {
        source.same = "#" + (Number(place[1]) - 1);
      }
    });

    state.at = Math.min(state.at > index ? state.at - 1 : state.at === index ? 0 : state.at, state.list.length - 1);
    loadSource(block);
  }

  // One saved source downloaded again in the background; the list follows its state.
  function checkSource(block, index) {
    const state = sourceState(block);
    const source = state.list[index];

    if (!source || !source.id) {
      return;
    }

    const body = new FormData();

    body.set("action", "cbc_custom_sources");
    body.set("cbc_supplier", selectedSupplier());
    body.set("check", source.id);
    source.checking = true;
    source.error = "";
    drawSources(block);

    post(body)
      .then(function (result) {
        if (!result || !result.success) {
          source.checking = false;
          source.error = (result && result.data && result.data.message) || texts.network;
          drawSources(block);
          return;
        }

        followSources(block, result.data, Date.now());
      })
      .catch(function () {
        source.checking = false;
        source.error = texts.network;
        drawSources(block);
      });
  }

  // After a saved connection: the list as the server keeps it (ids of new sources, checked state).
  function refreshSources(block) {
    const state = block ? sourceState(block) : null;

    if (!state) {
      return;
    }

    const body = new FormData();

    body.set("action", "cbc_custom_sources");
    body.set("cbc_supplier", selectedSupplier());
    post(body)
      .then(function (result) {
        const list = result && result.success && result.data ? result.data.sources || [] : [];

        if (!list.length || (state.modal && state.modal.open)) {
          return;
        }

        state.list = list;
        state.saved = true;
        state.removed = {};
        state.confirm = -1;
        state.at = 0;
        loadSource(block);
        followSources(block, result.data, Date.now());
      })
      .catch(function () {});
  }

  function followSources(block, data, started) {
    const state = sourceState(block);
    const fields = ["count", "error", "read", "checking", "joined", "join", "keys", "options", "ambiguous", "users", "shown"];

    (data.sources || []).forEach(function (fresh) {
      const source = state.list.find(function (item) {
        return item.id === fresh.id;
      });

      if (source) {
        fields.forEach(function (key) {
          source[key] = fresh[key];
        });
      }
    });

    drawSources(block);
    syncSourceRows(block);

    const waiting = data.busy || (data.sources || []).some(function (fresh) {
      return fresh.checking;
    });

    clearTimeout(state.timer);

    if (!waiting || Date.now() - started > 10 * 60 * 1000) {
      return;
    }

    state.timer = setTimeout(function () {
      const body = new FormData();

      body.set("action", "cbc_custom_sources");
      body.set("cbc_supplier", selectedSupplier());
      post(body)
        .then(function (result) {
          if (result && result.success) {
            followSources(block, result.data, started);
          }
        })
        .catch(function () {});
    }, 4000);
  }

  // Where a source reads from, never its login: the file name (when it looks like one) and the host.
  function sourceSummary(state, source) {
    if (source.shown && !source.edited) {
      return source.shown;
    }

    const login = (source.same && findSource(state, source.same)) || source;
    let host = "";
    let path = "";

    if ("ftp" === (login.mode || "link")) {
      host = login.host || "";
      path = source.path || "";
    } else {
      try {
        const url = new URL(source.url || "");

        host = url.hostname;
        path = url.pathname;
      } catch (error) {
        return "";
      }
    }

    let file = "";

    try {
      file = decodeURIComponent(path.split("/").pop() || "");
    } catch (error) {
      file = "";
    }

    // A path part that is not a file name may be a key: only the host then.
    if (!/^[\w .()-]{1,120}\.(xml|csv|json|txt|zip|gz|tsv|xlsx?)$/i.test(file)) {
      file = "";
    }

    return [file, host.toLowerCase()].filter(Boolean).join(" · ");
  }

  // One state per source; "Povezano" only after the server read it.
  function sourceStatus(state, source, index) {
    const login = (source.same && findSource(state, source.same)) || source;
    const set = "ftp" === (login.mode || "link") ? !!((login.host || "") && (source.path || "")) : !!(source.url || source.url_kept);

    if (source.checking) {
      return { kind: "busy", label: "Provjera u tijeku" };
    }

    if (!set) {
      return { kind: "empty", label: "Nije postavljeno" };
    }

    if (source.fresh || source.edited) {
      return { kind: "ready", label: "Spremno za provjeru" };
    }

    if (source.error) {
      return { kind: "error", label: "Greška", note: source.error };
    }

    if (!source.read) {
      return { kind: "ready", label: "Spremno za provjeru" };
    }

    const count = (source.count || 0).toLocaleString("hr-HR") + " zapisa";

    if (index > 0 && !(source.join && source.join.catalog)) {
      return {
        kind: "keys",
        label: "Potrebno odabrati ključeve",
        note: source.ambiguous ? count + ", može se povezati na više načina" : count + ", nije povezan s glavnim izvorom",
      };
    }

    if (index > 0) {
      const keys = (state.list[0] && state.list[0].keys) || {};
      const own = source.keys || {};

      return { kind: "ok", label: "Povezano", note: count + ", " + (keys[source.join.catalog] || source.join.catalog) + " = " + (own[source.join.offers] || source.join.offers) };
    }

    return { kind: "ok", label: "Povezano", note: count };
  }

  const SOURCE_ICONS = { link: "dashicons-admin-links", cert: "dashicons-lock", ftp: "dashicons-portfolio" };

  function drawSources(block) {
    const state = sourceState(block);
    const list = state.box.querySelector("[data-sources-list]");

    list.innerHTML = state.list
      .map(function (source, index) {
        const status = sourceStatus(state, source, index);
        const login = (source.same && findSource(state, source.same)) || source;
        const summary = sourceSummary(state, source);
        const meta = [summary || (index > 0 ? "" : "Adresa još nije upisana"), status.note || ""].filter(Boolean).join(" · ");
        const name = source.name || "Izvor " + (index + 1);
        const users = index > 0 && state.confirm === index ? sourceUsers(state, index) : [];

        return (
          '<li class="cdc-sources__row is-' + status.kind + '">' +
          '<span class="cdc-sources__icon dashicons ' + (SOURCE_ICONS[login.mode] || SOURCE_ICONS.link) + '" aria-hidden="true"></span>' +
          '<span class="cdc-sources__main">' +
          '<span class="cdc-sources__title"><strong class="cdc-sources__name">' + esc(name) + "</strong>" +
          (0 === index ? '<span class="cdc-sources__badge">Glavni izvor</span>' : "") +
          "</span>" +
          (meta ? '<span class="cdc-sources__meta" title="' + esc(meta) + '">' + esc(meta) + "</span>" : "") +
          "</span>" +
          '<span class="cdc-sources__status is-' + status.kind + '">' + esc(status.label) + "</span>" +
          '<span class="cdc-sources__actions">' +
          (state.saved && source.id && !source.fresh && !source.edited && !source.checking
            ? '<button type="button" class="cdc-btn cdc-btn--ghost" data-source-check="' + index + '">Provjeri</button>'
            : "") +
          '<button type="button" class="cdc-sources__icon-btn" data-source-edit="' + index + '" aria-label="' + esc("Uredi izvor „" + name + "”") + '" title="Uredi"><span class="dashicons dashicons-edit" aria-hidden="true"></span></button>' +
          (index > 0
            ? '<button type="button" class="cdc-sources__icon-btn is-danger" data-source-remove="' + index + '" aria-label="' + esc("Ukloni izvor „" + name + "”") + '" title="Ukloni"><span class="dashicons dashicons-trash" aria-hidden="true"></span></button>'
            : "") +
          "</span>" +
          (users.length
            ? '<div class="cdc-sources__confirm" role="alert"><p>' +
              esc(
                "Pristupne podatke ovog izvora koriste: " +
                  users.map(function (user) {
                    return "„" + (user.name || "Izvor") + "”";
                  }).join(", ") +
                  ". Nakon uklanjanja ti izvori zadržavaju kopiju tih pristupnih podataka.",
              ) +
              '</p><button type="button" class="cdc-btn cdc-btn--primary" data-source-remove-yes="' + index + '">Ukloni izvor</button>' +
              '<button type="button" class="cdc-btn cdc-btn--ghost" data-source-remove-no>Odustani</button></div>'
            : "") +
          "</li>"
        );
      })
      .join("");
  }

  // After the mode groups: rows only of the chosen source's place, and no login of a source that uses another's.
  function syncSourceRows(block) {
    const state = sourceState(block);

    if (!state) {
      return;
    }

    const source = state.list[state.at] || {};
    const readable = Object.keys(source.keys || {}).length > 0 && Object.keys((state.list[0] && state.list[0].keys) || {}).length > 0;

    block.querySelectorAll("[data-source-only]").forEach(function (row) {
      const name = row.querySelector("[name]") ? row.querySelector("[name]").name : "";

      // The main source has no login of another and keeps the catalog's schedule; the join keys after
      // both files are read, and only for a joined source.
      row.hidden = (/\[(same|every|join_main|join_own)\]$/.test(name) && 0 === state.at) || (/\[join_(main|own)\]$/.test(name) && !readable);
    });

    block.querySelectorAll("[data-main-only]").forEach(function (row) {
      if (state.at > 0) {
        row.hidden = true;
      }
    });

    if (source.same) {
      SOURCE_LOGIN.forEach(function (name) {
        const row = sourceRow(block, name);

        if (row) {
          row.hidden = true;
        }
      });
    }

    if (!block._cbcDrawn) {
      block._cbcDrawn = true;
      drawSources(block);
    }
  }

  // Before the connection is sent: a source without an address opens in its dialog.
  function sourcesReady(block) {
    const state = sourceState(block);

    if (!state) {
      return true;
    }

    const index = state.list.findIndex(function (source, at) {
      return "empty" === sourceStatus(state, source, at).kind;
    });

    if (index < 0) {
      return true;
    }

    openSource(block, index, false);
    validate(state.modal);
    state.modal.querySelector("[data-source-modal-error]").hidden = false;

    return false;
  }

  // Before the connection is sent: the list as JSON, once every chosen file is read.
  function serializeSources(block) {
    const state = block ? sourceState(block) : null;

    if (!state) {
      return Promise.resolve();
    }

    return Promise.all(state.reading).then(function () {
      state.reading = [];
      storeSource(block);

      const out = state.list.map(function (source) {
        const row = {};

        ["id", "name", "same", "every", "plain", "join_main", "join_own", "mode", "auth", "cert_mode", "url", "user", "password", "header", "token", "host", "port", "path", "passphrase", "url_kept"].concat(SOURCE_FILES).forEach(function (key) {
          if (undefined !== source[key] && null !== source[key] && "" !== source[key]) {
            row[key] = source[key];
          }
        });

        return row;
      });

      state.box.querySelector("[data-sources-input]").value = JSON.stringify(out);
    });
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
    [errorNotice, successNotice, waitNotice].forEach(hideNotice);
  }

  // The technical line of a connection message (cURL, HTTP, duration, method), apart and easy to copy.
  function setDetail(notice, detail) {
    const box = notice && notice.querySelector("[data-cbc-detail]");

    if (!box) {
      return;
    }

    const text = box.querySelector("[data-cbc-detail-text]");

    box.hidden = !detail;

    if (text) {
      text.textContent = detail || "";
    }
  }

  document.addEventListener("click", function (event) {
    const button =
      event.target instanceof Element &&
      event.target.closest("[data-cbc-detail-copy]");

    if (!button) {
      return;
    }

    const text = button
      .closest("[data-cbc-detail]")
      .querySelector("[data-cbc-detail-text]");
    const value = text ? text.textContent : "";
    const done = function () {
      const label = button.textContent;

      button.textContent = button.getAttribute("data-cbc-copied") || label;
      window.setTimeout(function () {
        button.textContent = label;
      }, 2000);
    };

    if (navigator.clipboard && window.isSecureContext) {
      navigator.clipboard.writeText(value).then(done, function () {});
      return;
    }

    const range = document.createRange();

    range.selectNodeContents(text);
    window.getSelection().removeAllRanges();
    window.getSelection().addRange(range);

    try {
      document.execCommand("copy");
      done();
    } catch (error) {
      // The text stays selected for the user to copy.
    }
  });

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
    } else if (tracked && serverPct <= 0) {
      const elapsed = (now - busyStart) / 1000;

      displayPct += (8 * (1 - Math.exp(-elapsed / 6)) - displayPct) * 0.12;
    } else if (!tracked) {
      const elapsed = (now - busyStart) / 1000;

      displayPct += (90 * (1 - Math.exp(-elapsed / 6)) - displayPct) * 0.12;
    }

    setBusyPct(displayPct);

    busyRaf = displayPct >= 100 ? 0 : requestAnimationFrame(tickBusy);
  }

  function startBusy(supplier) {
    busy = true;
    finishing = false;
    displayPct = 1;
    serverPct = 0;
    tracked = isCustom(supplier || "");
    busyStart = performance.now();

    if (busyEl) {
      busyEl.hidden = false;
    }

    if (step2Main) {
      step2Main.classList.add("is-busy");
      step2Main.setAttribute("aria-busy", "true");
    }

    setBusyText(texts.sending);
    setBusyPct(1);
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

  function fail(message, detail) {
    stopBusy(false);
    hideNotice(waitNotice);
    setDetail(errorNotice, detail);
    showNotice(errorNotice, message || texts.network);
  }

  // A check that waits for its next attempt (the supplier was not reachable, or its call interval): no
  // overlay, a notice with the exact time, and a quiet look every half minute.
  function showWaiting(connection) {
    const name = connection.label || "";
    const text = (connection.error ? texts.waitDown : texts.waitTurn) || "";

    hideNotice(errorNotice);
    setDetail(waitNotice, connection.detail);
    showNotice(
      waitNotice,
      text.replace("%1$s", name).replace("%2$s", connection.at) +
        " " +
        (texts.waitLeave || ""),
    );
  }

  function handle(result, supplier, started) {
    if (!result || !result.success) {
      fail(result && result.data && result.data.message);
      return;
    }

    const connection = result.data;

    if ("connected" === connection.status) {
      hideNotice(waitNotice);
      stopBusy(true);
      refreshSources(activeBlock());

      if (!tabs) {
        enterCatalog(supplier, connection.message);
        return;
      }

      showNotice(successNotice, connection.message);

      if (!catalog.loaded) {
        loadCatalog(false);
      }

      return;
    }

    if ("failed" === connection.status) {
      if (connection.retry_at > Math.floor(Date.now() / 1000)) {
        stopBusy(false);
        applyWait(connection.retry_at);
        return;
      }

      fail(connection.message, connection.detail);
      return;
    }

    if (connection.waiting > Math.floor(Date.now() / 1000)) {
      if (busy) {
        stopBusy(false);
      }

      showWaiting(connection);
      // The wait does not count against the time a running check may take.
      pollTimer = window.setTimeout(function () {
        poll(supplier, Date.now());
      }, POLL_WAIT);
      return;
    }

    hideNotice(waitNotice);

    if (!busy) {
      startBusy(supplier);
    }

    if (Date.now() - started > POLL_LIMIT) {
      fail(connection.message || texts.timeout);
      return;
    }

    setBusyText(connection.message || texts.checking);

    if (connection.progress > 0) {
      serverPct = connection.progress;
    }

    pollTimer = window.setTimeout(
      function () {
        poll(supplier, started);
      },
      Date.now() - started > 5 * 60 * 1000 ? POLL_SLOW : POLL_EVERY,
    );
  }

  function poll(supplier, started) {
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
  }

  function waitMinutes() {
    return Math.max(1, Math.ceil((waitUntil - Date.now()) / 60000));
  }

  function showWait() {
    const text = (texts.alsoWait || "Pokušajte ponovo za %d min.").replace(
      "%d",
      String(waitMinutes()),
    );

    showNotice(errorNotice, text);
  }

  function connectButtons() {
    return form.querySelectorAll('[data-wizard="connect"]');
  }

  function applyWait(until) {
    waitUntil = until > Math.floor(Date.now() / 1000) ? until * 1000 : 0;

    if (waitTimer) {
      clearInterval(waitTimer);
      waitTimer = 0;
    }

    connectButtons().forEach(function (button) {
      button.disabled = waitUntil > Date.now();
    });

    if (!waitUntil || "also" !== selectedSupplier()) {
      waitUntil = 0;
      connectButtons().forEach(function (button) {
        button.disabled = false;
      });

      return;
    }

    showWait();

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
        showWait();
      }
    }, 15000);
  }

  function loadWait() {
    if ("also" !== selectedSupplier()) {
      applyWait(0);
      return;
    }

    const body = new FormData();

    body.set("action", "cbc_connection_status");
    body.set("cbc_supplier", "also");

    post(body)
      .then(function (result) {
        applyWait(
          result && result.success && result.data
            ? result.data.retry_at || 0
            : 0,
        );
      })
      .catch(function () {});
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

    if (!sourcesReady(block)) {
      return;
    }

    serializeSources(block).then(function () {
      send(block, supplier);
    });
  }

  function send(block, supplier) {
    const body = new FormData(form);
    const label = block
      ? block.querySelector('[name="credentials[custom][label]"]')
      : null;

    if (label && label.value) {
      block.dataset.supplierLabel = label.value;
    }

    body.set("action", "cbc_connect_supplier");
    body.set("cbc_supplier", supplier);

    // A quiet look at a waiting check stops: this connect starts its own.
    if (pollTimer) {
      clearTimeout(pollTimer);
      pollTimer = 0;
    }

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
  const CATALOG_WAIT_POLL = 10000;
  const CATALOG_SLOW = 3 * 60 * 1000;
  const CATALOG_LIMIT = 45 * 60 * 1000;
  const NONE_REFRESH = 15000;
  // Fields of item details are learned in their own job after the catalog: asked again until known.
  const FIELDS_POLL = 4000;
  const FIELDS_LIMIT = 3 * 60 * 1000;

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
  const fieldStatus = document.getElementById("cbc-field-status");
  const fieldCreate = document.getElementById("cbc-field-create");
  const skuReview = document.getElementById("cbc-sku-review");
  const skuApply = document.getElementById("cbc-sku-apply");
  const stockModeBox = document.getElementById("cbc-stock-mode");
  const stockRecomputeBox = document.getElementById("cbc-stock-recompute");
  const stockDialog = document.getElementById("cbc-stock-rules");
  const pricingCard = document.getElementById("cbc-supplier-pricing");
  const brandCols = settings.brandMargin ? 4 : 3;

  const wooCategories = settings.wooCategories || [];
  const wooTargets = settings.wooTargets || [];
  const wooNames = Object.create(null);
  const wooByName = Object.create(null);

  const catalog = {
    supplier: "",
    label: "",
    state: null,
    after: 0,
    categoryField: "",
    loaded: false,
    nodes: new Map(),
    order: [],
    roots: [],
    expanded: new Set(),
    opened: new Set(),
    collapsed: new Set(),
    selected: new Set(),
    woo: {},
    extraRows: [],
    catMargins: {},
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
    sources: [],
    fieldOpen: new Set(),
    fieldQuery: "",
    fieldMapped: false,
    needs: null,
    targets: {},
    stock: { fields: [], recommended: null, recompute: null },
    stockRules: null,
    stockPaused: false,
    source: "",
    variations: emptyVariations(),
    timer: 0,
    itemFields: "",
    fieldTimer: 0,
    fieldsSince: 0,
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

  const fieldsPreview = document.getElementById("cbc-catalog-preview-open");

  if (fieldsPreview) {
    fieldsPreview.addEventListener("click", function () {
      openCatalogPreview(
        (catalog.fields || []).map(function (field) {
          return { key: field.label || field.key, value: field.sample || "" };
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

  function enterCatalog(supplier, message) {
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
    goToStep(isCustom(supplier) ? 5 : 3);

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
      .catch(function () {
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

    // After a new category source, the catalog built before it does not count (2.1.8).
    const stale = catalog.after > 0 && state.refreshed_at <= catalog.after;

    if (!stale && state.refreshed_at > 0 && data.categories) {
      if (catalog.after > 0) {
        catalog.after = 0;
        applyCategories(data);
      } else if (!catalog.loaded) {
        applyCatalog(data);
      } else if (catalog.itemFields && "loading" !== data.itemFields) {
        refreshFields(data);
      }

      followItemFields(data.itemFields || "");

      hideCatalogBusy();
      syncSummary();
      return;
    }

    if ("failed" === state.status) {
      catalogFailed(state.message, true);
      return;
    }

    const waited = Date.now() - catalog.started;

    if (waited > CATALOG_LIMIT) {
      catalogFailed(texts.catalogSlow);
      return;
    }

    showCatalogBusy(state, waited > CATALOG_SLOW);

    // The first download is queued right after the check; ask once more if it never shows up.
    const refreshNow =
      "none" === state.status && !catalog.refreshed && waited > NONE_REFRESH;

    if (refreshNow) {
      catalog.refreshed = true;
    }

    catalog.timer = window.setTimeout(
      function () {
        catalog.timer = 0;
        requestCatalog(refreshNow);
      },
      "waiting" === state.status ? CATALOG_WAIT_POLL : CATALOG_POLL,
    );
  }

  // Only a failed download is fetched again from the supplier; other errors just ask the server again.
  // While item detail fields are learned, ask again (local data only, never the supplier) and say so.
  function followItemFields(state) {
    window.clearTimeout(catalog.fieldTimer);
    catalog.fieldTimer = 0;

    if ("loading" !== state) {
      catalog.itemFields = "";
      catalog.fieldsSince = 0;
      showItemFields(state);
      return;
    }

    catalog.fieldsSince = catalog.fieldsSince || Date.now();

    if (Date.now() - catalog.fieldsSince > FIELDS_LIMIT) {
      catalog.itemFields = "";
      showItemFields("slow");
      return;
    }

    catalog.itemFields = state;
    showItemFields(state);
    catalog.fieldTimer = window.setTimeout(function () {
      catalog.fieldTimer = 0;
      requestCatalog(false);
    }, FIELDS_POLL);
  }

  function showItemFields(state) {
    if (!fieldStatus) {
      return;
    }

    const text = fieldStatus.querySelector("[data-cbc-field-status-text]");
    const icon = fieldStatus.querySelector(".cdc-notice__icon");
    const message = {
      loading: texts.itemFieldsLoading,
      missing: texts.itemFieldsMissing,
      slow: texts.itemFieldsSlow,
    }[state];

    if (!message) {
      fieldStatus.style.display = "none";
      return;
    }

    fieldStatus.classList.toggle("cdc-notice--warning", "loading" !== state);
    icon.className =
      "cdc-notice__icon dashicons " +
      ("loading" === state ? "dashicons-update" : "dashicons-warning");
    text.textContent = message;
    fieldStatus.style.display = "flex";
  }

  // New fields join the table; every choice the merchant made (also unsaved) stays as it is.
  function refreshFields(data) {
    const targets = catalog.targets;
    const extraRows = catalog.extraRows;
    const open = catalog.fieldOpen;

    catalog.fields = data.fields || [];
    catalog.sources = data.sources || [];
    applyFieldTargets(data.settings ? data.settings.fields : null);

    const taken = new Set(
      Object.values(targets).filter(function (target) {
        return target && !multiTarget(target);
      }),
    );

    Object.keys(catalog.targets).forEach(function (key) {
      if (Object.prototype.hasOwnProperty.call(targets, key)) {
        catalog.targets[key] = targets[key];
      } else if (taken.has(catalog.targets[key])) {
        catalog.targets[key] = "";
      }
    });

    catalog.extraRows = extraRows.filter(function (row) {
      return !!fieldByKey(row.source);
    });
    catalog.fieldOpen = open;
    renderFields();
  }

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
    const pct = Math.max(2, Math.min(100, Math.round(state.progress || 0)));

    catalogMain.classList.add("is-loading");
    catalogBusy.hidden = false;
    catalogStatus.textContent = state.message || texts.catalogQueued;
    catalogFill.style.width = pct + "%";
    catalogPct.textContent = pct + "%";
    catalogNote.hidden = !slow;
    catalogNote.textContent = slow ? texts.catalogSlow : "";
  }

  function hideCatalogBusy() {
    catalogMain.classList.remove("is-loading");
    catalogBusy.hidden = true;
  }

  // ---------------------------------------------------------------------------
  // Category source of an own supplier (2.1.8): a field of the catalog, read again from the files
  // already downloaded. The supplier is not asked.
  // ---------------------------------------------------------------------------

  const categorySource = document.getElementById("cbc-category-source");
  const categorySourceConfirm = document.getElementById(
    "cbc-category-source-confirm",
  );
  let categorySourceNext = null;

  function categorySourceChoices() {
    const names = sourceNames();

    return [{ value: "", label: texts.noCategorySource || "Bez kategorija" }].concat(
      (catalog.fields || [])
        .filter(function (field) {
          return !field.merged && !(field.inside || []).length;
        })
        .map(function (field) {
          return {
            value: field.key,
            label:
              field.label + (names[field.source] ? " · " + names[field.source] : ""),
          };
        }),
    );
  }

  function syncCategorySource() {
    const wrap = document.getElementById("cbc-category-source-wrap");

    if (!wrap || !categorySource) {
      return;
    }

    const on = catalog.loaded && isCustom(catalog.supplier || "");

    wrap.hidden = !on;

    if (on) {
      fillVariationPicker(
        categorySource,
        catalog.categoryField || "",
        categorySourceChoices(),
      );
      categorySource.classList.remove("is-empty");
      categorySource
        .querySelector(".cdc-dropdown__trigger")
        .classList.remove("is-empty");
    }
  }

  function closeCategorySource() {
    if (!categorySource) {
      return;
    }

    if (window.cbcDropdown) {
      window.cbcDropdown.close(categorySource);
    } else {
      categorySource.classList.remove("is-open", "is-drop-up");
    }
  }

  function changeCategorySource(value) {
    const body = new FormData();
    const before = (catalog.state && catalog.state.refreshed_at) || 0;

    body.set("action", "cbc_custom_keys");
    body.set("cbc_supplier", catalog.supplier);
    body.set("category", value);

    hideNotice(catalogError);
    showCatalogBusy({ progress: 0, message: "" }, false);

    post(body)
      .then(function (result) {
        if (!result || !result.success) {
          hideCatalogBusy();
          showError(catalogError, result && result.data && result.data.message, false);
          return;
        }

        if (catalog.timer) {
          window.clearTimeout(catalog.timer);
          catalog.timer = 0;
        }

        catalog.after = Math.max(1, before);
        catalog.refreshed = true;
        catalog.started = Date.now();
        requestCatalog(false);
      })
      .catch(function () {
        hideCatalogBusy();
        showError(catalogError, texts.network, false);
      });
  }

  // The new list keeps what it still has: chosen categories and their WooCommerce categories.
  function applyCategories(data) {
    buildTree(data.categories || []);

    catalog.selected = new Set(
      Array.from(catalog.selected).filter(function (id) {
        return catalog.nodes.has(id);
      }),
    );

    Object.keys(catalog.woo).forEach(function (id) {
      if (!catalog.nodes.has(id)) {
        delete catalog.woo[id];
      }
    });

    catalog.categoryField = data.categoryField || "";
    catalog.brandsReady = false;
    catalog.brandsKey = "";
    catalog.expanded = new Set();
    catalog.opened = new Set();
    catalog.collapsed = new Set();

    renderCategories();
    syncCategorySource();
  }

  if (categorySource) {
    categorySource.addEventListener("click", function (e) {
      const trigger = e.target.closest(".cdc-dropdown__trigger");
      const option = e.target.closest(".cdc-dropdown__option");

      if (trigger) {
        e.preventDefault();
        e.stopPropagation();

        const open = !categorySource.classList.contains("is-open");

        closeCategorySource();

        if (open) {
          categorySource.classList.add("is-open");
          trigger.setAttribute("aria-expanded", "true");

          if (window.cbcDropdown) {
            window.cbcDropdown.place(categorySource);
          }
        }

        return;
      }

      if (!option || option.classList.contains("is-header")) {
        return;
      }

      e.preventDefault();
      e.stopPropagation();
      closeCategorySource();

      const value = option.dataset.value || "";

      if (busy || saving || value === (catalog.categoryField || "")) {
        return;
      }

      // A choice already made, or a saved supplier, is confirmed first.
      if ((catalog.selected.size > 0 || catalog.configured) && categorySourceConfirm) {
        categorySourceNext = value;
        categorySourceConfirm.showModal();
        return;
      }

      changeCategorySource(value);
    });

    document.addEventListener("click", function (e) {
      if (!e.target.closest("#cbc-category-source")) {
        closeCategorySource();
      }
    });
  }

  if (categorySourceConfirm) {
    categorySourceConfirm.addEventListener("click", function (e) {
      if (e.target.closest("[data-category-source-close]")) {
        categorySourceNext = null;
        categorySourceConfirm.close();
      }

      if (e.target.closest("[data-category-source-apply]")) {
        const value = categorySourceNext;

        categorySourceNext = null;
        categorySourceConfirm.close();

        if (null !== value) {
          changeCategorySource(value);
        }
      }
    });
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
    catalog.sources = data.sources || [];
    catalog.source = data.source || "";
    catalog.needs = data.needs || null;
    catalog.identity = data.identity || "";
    catalog.configured = !!saved;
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
    catalog.stock = data.stock || { fields: [], recommended: null, recompute: null };
    catalog.priceSource = data.priceSource || "";
    catalog.split = data.split || { fields: [], lists: [] };
    catalog.categoryField = data.categoryField || "";
    catalog.stockRules = copyRules(saved && saved.stock_rules);
    catalog.stockSaved = copyRules(catalog.stockRules);
    catalog.priceOptions = copyPriceOptions(saved && saved.price_options);
    catalog.attributeNames = Object.assign({}, (saved && saved.attribute_names) || {});
    applyFieldTargets(saved ? saved.fields : null);
    catalog.skuApplied = (saved && saved.sku_apply) || "";
    catalog.skuSeen = null;
    hideSkuReview();
    openFieldGroups();
    applyMargins(data.margins || {});
    applyArticles(data.articles || []);

    catalog.loaded = true;

    renderCategories();
    renderFields();
    syncCatalogPreview();
    syncCategorySource();
    syncStockRecompute(catalog.stock.recompute);

    syncBrandStep();

    if ("brands" === currentTab) {
      if (tabs && !brandStep()) {
        showTab("categories");
      } else {
        loadBrands();
      }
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
      syncSummary();
    }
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
      count(node.total) +
      (node.total > 0
        ? '<span class="cdc-category-table__avail">' +
          count(node.avail) +
          " " +
          esc(texts.available) +
          "</span>"
        : "") +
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

  function renderCategories() {
    closeWooMenu();

    if (!catalog.order.length) {
      catRows.innerHTML = emptyRow(5, texts.noMatches);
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

    catCount.textContent =
      "Odabrano: " +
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
      setSubtree(node, !fullySelected(node));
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

    targets.forEach(function (node) {
      setSubtree(node, on);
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
    // The shared dropdown may have closed it already (another list opened, Escape): then this opens it.
    const again = wooNode === node && node.picker.classList.contains("is-open");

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

    if (!e.target.closest("[data-field-picker]")) {
      closeFieldMenus();
    }
  });

  document.addEventListener("keydown", function (e) {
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

    // An own supplier's brands follow the field mapped to Brand on the Polja step (2.1.8).
    const field = isCustom(catalog.supplier || "") ? brandField() : "";
    const key = ids.slice().sort().join(",") + "|" + field;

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

    if (field) {
      body.set("brand_field", field);
    }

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

  brandSearch.addEventListener("input", filterBrands);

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

    catalog.targets = {};
    catalog.extraRows = [];
    // Every mapping is a recommendation (2.1.7): nothing is locked, also not SKU, name and price. New
    // products need them (syncCreateNotice()); products in the shop are updated with what is mapped.

    catalog.fields.forEach(function (field) {
      let target = field.target;
      let fromSaved = false;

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
        fromSaved = true;
      }

      const list = Array.isArray(target) ? target : [target];
      const primary = list.length ? String(list[0] || "") : "";

      // A saved destination whose plugin or license right is gone stays (shown as unavailable); the
      // server keeps it and does not write it.
      catalog.targets[field.key] =
        valid.has(primary) || (fromSaved && primary) ? primary : "";

      list.slice(1).forEach(function (item) {
        const extra = String(item || "");

        if (extra && (valid.has(extra) ? extraAllowed(extra) : true)) {
          catalog.extraRows.push({
            id: "x" + ++extraSeq,
            source: field.key,
            target: extra,
          });
        }
      });
    });
  }

  let extraSeq = 0;

  function wooTarget(id) {
    let i;

    for (i = 0; i < wooTargets.length; i++) {
      if (wooTargets[i][0] === id) {
        return wooTargets[i];
      }
    }

    return null;
  }

  // A destination that may be the second destination of a field already mapped elsewhere (Targets copy).
  function extraAllowed(target) {
    const found = target ? wooTarget(target) : null;

    return !!(found && found[4] && found[4].copy);
  }

  // A destination several supplier fields may feed (Targets multi): never taken.
  function multiTarget(target) {
    const found = target ? wooTarget(target) : null;

    return !!(found && found[4] && found[4].multi);
  }

  // Options of the destinations in the registry's groups, one header per group.
  function targetGroupsHtml(targets, option) {
    let html = "";
    let group = null;

    targets.forEach(function (target) {
      if (target[3] !== group) {
        group = target[3];
        html +=
          '<li class="cdc-dropdown__option is-header" role="presentation">' +
          esc(group) +
          "</li>";
      }

      html += option(target);
    });

    return html;
  }

  function targetSearchHtml() {
    return (
      '<li class="cdc-dropdown__search" role="presentation">' +
      '<div class="cdc-search">' +
      '<input type="search" placeholder="' +
      esc(texts.searchTargets || "") +
      '" autocomplete="off" aria-label="' +
      esc(texts.searchTargets || "") +
      '">' +
      '<button type="button" class="cdc-button" tabindex="-1" aria-hidden="true">' +
      '<svg viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">' +
      '<path d="M15.7955 15.8111L21 21M18 10.5C18 14.6421 14.6421 18 10.5 18C6.35786 18 3 14.6421 3 10.5C3 6.35786 6.35786 3 10.5 3C14.6421 3 18 6.35786 18 10.5Z" stroke="#000000" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"></path>' +
      "</svg></button></div></li>" +
      '<li class="cdc-dropdown__empty" hidden>' +
      esc(texts.noTargets || "") +
      "</li>"
    );
  }

  // Shows the options whose name has the query, with their group headers.
  function filterTargetMenu(menu, query) {
    const term = normalize(String(query || "").trim());
    let header = null;
    let headerHits = 0;
    let hits = 0;

    function closeHeader() {
      if (header) {
        header.hidden = 0 === headerHits;
      }
    }

    menu.querySelectorAll(".cdc-dropdown__option").forEach(function (option) {
      if (option.classList.contains("is-header")) {
        closeHeader();
        header = option;
        headerHits = 0;
        return;
      }

      const show = !term || -1 !== normalize(option.textContent).indexOf(term);

      option.hidden = !show;

      if (show) {
        ++headerHits;
        ++hits;
      }
    });

    closeHeader();

    const empty = menu.querySelector(".cdc-dropdown__empty");

    if (empty) {
      empty.hidden = hits > 0;
    }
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

  // What a new product needs (Product_Writer::may_create()); a save without them only updates. The price
  // is the purchase price or the supplier's own selling price (2.1.8).
  const CREATE_TARGETS = ["sku", "name", "regular_price"];
  const PRICE_TARGETS = ["regular_price", "selling_price", "sale_price"];

  function requiredTarget(value) {
    return !!value && CREATE_TARGETS.indexOf(value) >= 0;
  }

  function mappedTargets() {
    const set = new Set();

    Object.keys(catalog.targets).forEach(function (key) {
      if (catalog.targets[key]) {
        set.add(catalog.targets[key]);
      }
    });

    (catalog.extraRows || []).forEach(function (row) {
      if (row.source && row.target) {
        set.add(row.target);
      }
    });

    return set;
  }

  // The supplier field the shop's SKU comes from ("" when none).
  function skuKey() {
    const keys = Object.keys(catalog.targets).filter(function (key) {
      return "sku" === catalog.targets[key];
    });

    if (keys.length) {
      return keys[0];
    }

    const extra = (catalog.extraRows || []).filter(function (row) {
      return row.source && "sku" === row.target;
    });

    return extra.length ? extra[0].source : "";
  }

  function syncCreateNotice() {
    if (!fieldCreate) {
      return;
    }

    const mapped = mappedTargets();
    const missing = CREATE_TARGETS.filter(function (target) {
      return !mapped.has(target) && !("regular_price" === target && mapped.has("selling_price"));
    }).map(function (target) {
      const found = wooTarget(target);

      return found ? found[1] : target;
    });

    fieldCreate.querySelector("[data-cbc-field-create-text]").textContent =
      String(texts.createNeeds || "%s").replace("%s", missing.join(", "));
    fieldCreate.style.display = missing.length ? "flex" : "none";
  }

  function hideSkuReview() {
    if (skuReview) {
      skuReview.style.display = "none";
    }

    if (skuApply) {
      skuApply.checked = false;
    }
  }

  // A new SKU field on a saved supplier: what it would do to the products in the shop (read only). Those
  // keep their SKU unless an administrator confirms it here.
  function syncSkuReview() {
    const key = skuKey();

    if (!skuReview || !catalog.configured || key === catalog.skuSeen) {
      return;
    }

    catalog.skuSeen = key;
    hideSkuReview();
    window.clearTimeout(catalog.skuTimer);

    // Nothing to review: SKU from the product's own key, or this field was confirmed already.
    if (!key || key === (catalog.identity || "sku") || key === catalog.skuApplied) {
      return;
    }

    catalog.skuTimer = window.setTimeout(function () {
      const body = new FormData();
      const text = skuReview.querySelector("[data-cbc-sku-review-text]");
      const apply = skuReview.querySelector(".cdc-sku-review__apply");

      body.set("action", "cbc_wizard_sku_review");
      body.set("cbc_supplier", catalog.supplier);
      body.set("key", key);
      text.textContent = texts.skuChecking;
      apply.hidden = true;
      skuReview.style.display = "flex";

      post(body)
        .then(function (result) {
          if (key !== skuKey()) {
            return;
          }

          if (!result || !result.success) {
            text.textContent = (result && result.data && result.data.message) || texts.network;
            return;
          }

          const r = result.data;

          if (!r.linked) {
            hideSkuReview();
            return;
          }

          const parts = [
            "Proizvodi koji su već u trgovini zadržavaju svoj SKU dok to ne potvrdiš. Od " +
              count(r.linked) +
              " proizvoda novi SKU dobiva " +
              count(r.change) +
              (r.examples && r.examples.length
                ? " (npr. " +
                  r.examples
                    .map(function (pair) {
                      return (pair[0] || "—") + " → " + pair[1];
                    })
                    .join(", ") +
                  ")"
                : "") +
              ", isti SKU ima " +
              count(r.same) +
              ".",
          ];

          if (r.collide) {
            parts.push(
              count(r.collide) +
                " zadržava SKU jer bi novi već imao drugi proizvod.",
            );
          }

          if (r.empty) {
            parts.push(count(r.empty) + " zadržava SKU jer polje nema vrijednost.");
          }

          if (r.missing) {
            parts.push(count(r.missing) + " nije u katalogu dobavljača.");
          }

          if (!r.complete) {
            parts.push("Pregled je djelomičan: katalog je prevelik za jednu provjeru.");
          }

          text.textContent = parts.join(" ");
          apply.hidden = !(r.admin && r.change > 0);
        })
        .catch(function () {
          text.textContent = texts.network;
        });
    }, 400);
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

    const found = wooTarget(value);
    const label = found
      ? found[1]
      : String(texts.unavailable || "%s").replace("%s", value);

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
      const taken =
        !!held[target[0]] && target[0] !== chosen && !multiTarget(target[0]);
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

    // A merged key from before 2.1.8 keeps only its saved destination (or none): new destinations go to
    // a source field's own row, never to the merged key.
    const merged = fieldByKey(key);

    if (merged && merged.merged && !merged.savedTarget) {
      merged.savedTarget = chosen || "-";
    }

    // A legacy destination ("Slike") is offered only to the field that already has it.
    const shown = wooTargets.filter(function (target) {
      if (merged && merged.merged) {
        return target[0] === merged.savedTarget;
      }

      return (
        !(target[4] && target[4].legacy && target[0] !== chosen)
      );
    });

    let html =
      targetSearchHtml() +
      '<li class="cdc-dropdown__option' +
      (chosen ? "" : " is-selected") +
      '" role="option" data-value="" aria-selected="' +
      (chosen ? "false" : "true") +
      '">' +
      esc(texts.skip) +
      "</li>";

    // A saved destination that is unavailable now stays selected until the shop picks another.
    if (chosen && !variationRole(key) && !wooTarget(chosen)) {
      html += option([chosen, targetLabel(chosen)]);
    }

    html += targetGroupsHtml(shown, option);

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

    const gear = row.querySelector("[data-stock-rules-open]");

    if ("stock_status" === value && !gear) {
      dropdown.insertAdjacentHTML("afterend", stockGear());
    } else if ("stock_status" !== value && gear) {
      gear.remove();
    }

    // VAT (and rounding) of a mapped price, and when its field is refreshed (2.1.8).
    row.querySelectorAll("[data-price-options-open], [data-price-hint], [data-attribute-name-open]").forEach(function (node) {
      node.remove();
    });
    dropdown.insertAdjacentHTML("afterend", priceExtras(row.dataset.fieldKey || "", value));
    dropdown
      .querySelectorAll(".cdc-dropdown__option[data-value]")
      .forEach(function (option) {
        const on = (option.dataset.value || "") === value;

        option.classList.toggle("is-selected", on);
        option.setAttribute("aria-selected", on ? "true" : "false");
      });
  }

  function sourceLabel(key) {
    let i;

    for (i = 0; i < catalog.fields.length; i++) {
      if (catalog.fields[i].key === key) {
        return catalog.fields[i].label || key;
      }
    }

    return key;
  }

  function refreshTaken() {
    if (!fieldRows) {
      return;
    }

    fieldRows.querySelectorAll("tr[data-field-key]").forEach(function (row) {
      const menu = row.querySelector("[data-field-picker] .cdc-dropdown__menu");

      if (menu && menu.firstChild) {
        menu.innerHTML = "";
      }
    });
  }

  function setFieldTarget(key, target) {
    if (
      "variations" === target ||
      "variation_parent" === target ||
      "variation_attribute" === target
    ) {
      setVariationRole(key, target);
      return;
    }

    clearVariationRole(key);
    const single = target && !multiTarget(target);

    if (single) {
      Object.keys(catalog.targets).forEach(function (other) {
        if (
          other !== key &&
          catalog.targets[other] === target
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

    if ("stock_status" === target && !catalog.stockRules) {
      catalog.stockRules = startingRules();
    }

    if (single) {
      catalog.extraRows.forEach(function (row) {
        if (row.target === target) {
          row.target = "";
        }
      });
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
    // An own supplier's products are told apart by the field first saved as SKU (Custom_Catalog::identity()).
    if (catalog.needs && !catalog.identity && !skuKey()) {
      showError(saveError, texts.identityNeeded, false);
      return false;
    }

    // Two fields of one attribute name would be one attribute: never merged, the shop names them apart.
    const twin = attributeTwin();

    if (twin) {
      showError(saveError, "Dva polja imaju isti naziv atributa „" + twin + "”. Promijeni naziv jednoga (zupčanik uz Atribut proizvoda).", false);
      return false;
    }


    if (!variationReady()) {
      return false;
    }

    if (!stockReady()) {
      return false;
    }

    return true;
  }

  // Stock goes to the quantity and/or the status (with its rules), or is left out.
  function stockReady() {
    const status = !!stockTargetKey("stock_status");

    if (status && (!catalog.stockRules || !catalog.stockRules.groups || !catalog.stockRules.groups.length)) {
      showError(saveError, "Status zalihe treba barem jedno pravilo. Otvori zupčanik uz Status zalihe i dodaj pravilo.", false);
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

  // Fields in groups by the source they come from. A field is named as in the source file; the
  // WooCommerce field it fills is taken once across all groups. A field without a known source (a saved
  // mapping of a source that is not connected) stays in the first group.
  function fieldGroups() {
    const groups = [];
    const byId = Object.create(null);

    (catalog.sources || []).forEach(function (source) {
      byId[source.id] = {
        id: source.id,
        name: source.name,
        file: source.file,
        fields: [],
      };
      groups.push(byId[source.id]);
    });

    catalog.fields.forEach(function (field) {
      let group = byId[field.source || ""] || groups[0];

      if (!group) {
        group = { id: "", name: "", file: "", fields: [] };
        byId[""] = group;
        groups.push(group);
      }

      group.fields.push(field);
    });

    return groups.filter(function (group) {
      return group.fields.length > 0;
    });
  }

  function fieldMapped(key) {
    return (
      !!catalog.targets[key] ||
      !!variationRole(key) ||
      catalog.extraRows.some(function (row) {
        return row.source === key && row.target;
      })
    );
  }

  // One source opens by itself; with several, the ones that already fill a WooCommerce field.
  function openFieldGroups() {
    const groups = fieldGroups();

    catalog.fieldOpen = new Set();

    groups.forEach(function (group) {
      if (
        1 === groups.length ||
        group.fields.some(function (field) {
          return fieldMapped(field.key);
        })
      ) {
        catalog.fieldOpen.add(group.id);
      }
    });
  }

  function fieldShown(field) {
    const query = catalog.fieldQuery.trim().toLowerCase();

    if (catalog.fieldMapped && !fieldMapped(field.key)) {
      return false;
    }

    return (
      !query ||
      -1 !== String(field.label || field.key).toLowerCase().indexOf(query)
    );
  }

  function sourceNames() {
    const names = Object.create(null);

    (catalog.sources || []).forEach(function (source) {
      names[source.id] = source.name;
    });

    return names;
  }

  function linkTitle(names) {
    return (
      "Ključ povezivanja izvora: " +
      catalog.fields
        .filter(function (field) {
          return field.link;
        })
        .map(function (field) {
          return (names[field.source] || field.source) + " " + field.label;
        })
        .join(" ↔ ")
    );
  }

  // ---------------------------------------------------------------------------
  // Stock rules (2.1.7): the Status zalihe destination's rules, edited in a dialog. Opening, previewing
  // and cancelling change nothing; "Primijeni" puts them in the form and "Spremi" saves them.
  // ---------------------------------------------------------------------------

  const STOCK_RESULTS = [
    ["instock", "Na zalihi"],
    ["outofstock", "Nema na zalihi"],
    ["onbackorder", "Po narudžbi"],
  ];
  const STOCK_DEFAULTS = STOCK_RESULTS.concat([["keep", "Bez promjene"]]);
  const STOCK_NAMES = {
    instock: "Na zalihi",
    outofstock: "Nema na zalihi",
    onbackorder: "Po narudžbi",
    keep: "Bez promjene",
    mixed: "Različito (ovisi o drugim poljima)",
  };
  const NUMBER_OPS = [
    ["=", "jednako (=)"],
    ["!=", "različito (≠)"],
    [">", "veće od (>)"],
    [">=", "najmanje (≥)"],
    ["<", "manje od (<)"],
    ["<=", "najviše (≤)"],
    ["between", "između"],
    ["outside", "izvan raspona"],
  ];
  const TEXT_OPS = [
    ["eq", "jednako"],
    ["ne", "nije jednako"],
    ["contains", "sadrži"],
    ["not_contains", "ne sadrži"],
    ["starts", "počinje s"],
    ["ends", "završava s"],
    ["in", "jedno od"],
    ["not_in", "nije jedno od"],
  ];
  const RANGE_OPS = ["between", "outside"];
  const LIST_OPS = ["in", "not_in"];
  const NUMBER_RE = /^-?\d+(?:[.,]\d+)*$/;

  let stockDraft = null;
  let stockPreview = null;
  let stockPreviewTicket = 0;
  let stockPollTimer = 0;

  function copyRules(rules) {
    if (!rules || !Array.isArray(rules.groups)) {
      return null;
    }

    return {
      groups: rules.groups.map(function (group) {
        return {
          result: String(group.result || ""),
          when: (group.when || []).map(function (condition) {
            return {
              field: String(condition.field || ""),
              op: String(condition.op || ""),
              value: Array.isArray(condition.value)
                ? condition.value.map(String)
                : String(null === condition.value || undefined === condition.value ? "" : condition.value),
            };
          }),
        };
      }),
      default: String(rules.default || "keep"),
    };
  }

  function sameRules(a, b) {
    return !!a && !!b && JSON.stringify(copyRules(a)) === JSON.stringify(copyRules(b));
  }

  function stockTargetKey(target) {
    let found = "";

    Object.keys(catalog.targets).forEach(function (key) {
      if (!found && target === catalog.targets[key]) {
        found = key;
      }
    });

    (catalog.extraRows || []).forEach(function (row) {
      if (!found && row.source && target === row.target) {
        found = row.source;
      }
    });

    return found;
  }

  function stockFields() {
    return (catalog.stock && catalog.stock.fields) || [];
  }

  function stockFieldName(key) {
    const names = sourceNames();
    let label = "";

    stockFields().forEach(function (field) {
      if (!label && field.key === key) {
        label = field.label + (names[field.source] ? " · " + names[field.source] : "");
      }
    });

    return label || (key ? sourceLabel(key) : "");
  }

  // New rules start from the supplier's recommendation, an own supplier's from one empty rule.
  function startingRules() {
    const recommended = catalog.stock && catalog.stock.recommended;

    if (recommended) {
      return copyRules(recommended);
    }

    return {
      groups: [{ result: "instock", when: [{ field: stockTargetKey("stock_status") || "", op: "", value: "" }] }],
      default: "keep",
    };
  }

  // Numbers or text: from the values the preview saw, else from the field's sample value.
  function stockFieldKind(key) {
    const seen = stockPreview && stockPreview.values && stockPreview.values[key];
    const values = seen
      ? seen.list
          .map(function (row) {
            return row[0];
          })
          .filter(Boolean)
      : [];
    let sample = "";

    stockFields().forEach(function (field) {
      if (field.key === key) {
        sample = String(field.sample || "").trim();
      }
    });

    const list = values.length ? values : sample ? [sample] : [];

    return list.length &&
      list.every(function (value) {
        return NUMBER_RE.test(String(value).trim());
      })
      ? "number"
      : "text";
  }

  // Our dropdown in the stock rules dialog. Items are [value, label]; [null, label] is a group heading.
  function stockPicker(attr, label, items, value) {
    let shown = "";

    const menu = items
      .map(function (item) {
        if (null === item[0]) {
          return '<li class="cdc-dropdown__option is-header" role="presentation">' + esc(item[1]) + "</li>";
        }

        const on = item[0] === (value || "");

        if (on) {
          shown = item[1];
        }

        return (
          '<li class="cdc-dropdown__option' +
          (on ? " is-selected" : "") +
          '" role="option" aria-selected="' +
          (on ? "true" : "false") +
          '" data-value="' +
          esc(item[0]) +
          '">' +
          esc(item[1]) +
          "</li>"
        );
      })
      .join("");
    const empty = !value;

    return (
      '<div class="cdc-dropdown' +
      (empty ? " is-empty" : "") +
      '" ' +
      attr +
      ' data-value="' +
      esc(value || "") +
      '">' +
      '<button type="button" class="cdc-dropdown__trigger' +
      (empty ? " is-empty" : "") +
      '" aria-haspopup="listbox" aria-expanded="false" aria-label="' +
      esc(label) +
      '">' +
      '<span class="cdc-dropdown__trigger-text">' +
      esc(shown) +
      "</span>" +
      CHEVRON +
      "</button>" +
      '<ul class="cdc-dropdown__menu" role="listbox">' +
      menu +
      "</ul></div>"
    );
  }

  function opMenu(kind) {
    const first = "number" === kind ? NUMBER_OPS : TEXT_OPS;
    const second = "number" === kind ? TEXT_OPS : NUMBER_OPS;

    return [["", "Odaberi"], [null, "number" === kind ? "Broj" : "Tekst"]]
      .concat(first)
      .concat([[null, "number" === kind ? "Tekst" : "Broj"]])
      .concat(second);
  }

  function fieldMenu(value) {
    const names = sourceNames();
    const items = [["", "Odaberi polje"]];
    let known = false;

    stockFields().forEach(function (field) {
      known = known || field.key === value;
      items.push([field.key, field.label + (names[field.source] ? " · " + names[field.source] : "")]);
    });

    // A saved field the catalog does not list now stays chosen, so nothing changes by opening.
    if (value && !known) {
      items.push([value, value]);
    }

    return items;
  }

  function valueInput(condition, g, c) {
    const op = condition.op;
    const list = "stock-values-" + g + "-" + c;
    const seen = stockPreview && stockPreview.values && stockPreview.values[condition.field];
    const options = seen
      ? '<datalist id="' +
        list +
        '">' +
        seen.list
          .slice(0, 100)
          .filter(function (row) {
            return "" !== row[0];
          })
          .map(function (row) {
            return '<option value="' + esc(row[0]) + '"></option>';
          })
          .join("") +
        "</datalist>"
      : "";

    if (RANGE_OPS.indexOf(op) >= 0) {
      const pair = Array.isArray(condition.value) ? condition.value : ["", ""];

      return (
        '<div class="cdc-stock-rules__range">' +
        '<input type="text" inputmode="decimal" data-stock-value="0" placeholder="od" value="' +
        esc(pair[0] || "") +
        '">' +
        '<input type="text" inputmode="decimal" data-stock-value="1" placeholder="do" value="' +
        esc(pair[1] || "") +
        '"></div>'
      );
    }

    const text = Array.isArray(condition.value) ? condition.value.join(", ") : condition.value;
    const many = LIST_OPS.indexOf(op) >= 0;
    const number = NUMBER_OPS.some(function (pair) {
      return pair[0] === op;
    });

    return (
      '<input type="text"' +
      (number ? ' inputmode="decimal"' : "") +
      ' data-stock-value="" placeholder="' +
      (many ? "vrijednost, vrijednost" : "vrijednost") +
      '" value="' +
      esc(text) +
      '"' +
      (options && !number ? ' list="' + list + '"' : "") +
      ">" +
      (number ? "" : options)
    );
  }

  function renderStockGroups() {
    const holder = stockDialog.querySelector("[data-stock-groups]");
    const last = stockDraft.groups.length - 1;

    holder.innerHTML = stockDraft.groups
      .map(function (group, g) {
        const rows = group.when
          .map(function (condition, c) {
            return (
              '<div class="cdc-stock-rules__row" data-stock-condition="' +
              c +
              '">' +
              '<span class="cdc-stock-rules__join">' +
              (0 === c ? "Ako" : "i") +
              "</span>" +
              stockPicker("data-stock-field", "Izvorno polje", fieldMenu(condition.field), condition.field) +
              stockPicker("data-stock-op", "Operator", opMenu(stockFieldKind(condition.field)), condition.op) +
              '<div class="cdc-stock-rules__value">' +
              valueInput(condition, g, c) +
              "</div>" +
              (0 === c
                ? stockPicker("data-stock-result", "Rezultat", [["", "Odaberi"]].concat(STOCK_RESULTS), group.result)
                : '<span class="cdc-stock-rules__same" aria-hidden="true"></span>') +
              '<div class="cdc-stock-rules__actions">' +
              '<button type="button" class="cdc-btn cdc-btn--ghost cdc-stock-rules__and" data-stock-and title="Dodaj uvjet u ovo pravilo">I</button>' +
              '<button type="button" class="cdc-stock-rules__icon" data-stock-remove aria-label="Ukloni uvjet" title="Ukloni uvjet">' +
              '<span class="dashicons dashicons-no-alt" aria-hidden="true"></span></button>' +
              "</div></div>"
            );
          })
          .join("");

        return (
          (g > 0 ? '<div class="cdc-stock-rules__or"><span>ili</span></div>' : "") +
          '<div class="cdc-stock-rules__group" data-stock-group="' +
          g +
          '">' +
          '<div class="cdc-stock-rules__bar">' +
          '<span class="cdc-stock-rules__badge">' +
          (g + 1) +
          "</span>" +
          '<span class="cdc-stock-rules__title">' +
          (0 === g ? "Prvo se provjerava" : "Ako prethodna ne vrijede") +
          "</span>" +
          '<button type="button" class="cdc-stock-rules__icon" data-stock-move="-1"' +
          (0 === g ? " disabled" : "") +
          ' aria-label="Pomakni gore" title="Pomakni gore"><span class="dashicons dashicons-arrow-up-alt2" aria-hidden="true"></span></button>' +
          '<button type="button" class="cdc-stock-rules__icon" data-stock-move="1"' +
          (g === last ? " disabled" : "") +
          ' aria-label="Pomakni dolje" title="Pomakni dolje"><span class="dashicons dashicons-arrow-down-alt2" aria-hidden="true"></span></button>' +
          '<button type="button" class="cdc-stock-rules__icon" data-stock-group-remove aria-label="Ukloni pravilo" title="Ukloni pravilo"><span class="dashicons dashicons-trash" aria-hidden="true"></span></button>' +
          "</div>" +
          rows +
          "</div>"
        );
      })
      .join("");

    stockDialog.querySelector("[data-stock-default-box]").innerHTML = stockPicker(
      "data-stock-default",
      "Ako nijedno pravilo ne vrijedi",
      STOCK_DEFAULTS,
      stockDraft.default
    );
  }

  function stockCondition(target) {
    const group = target.closest("[data-stock-group]");
    const row = target.closest("[data-stock-condition]");

    return {
      g: group ? Number(group.dataset.stockGroup) : -1,
      c: row ? Number(row.dataset.stockCondition) : -1,
    };
  }

  function readStockValue(row, condition) {
    if (RANGE_OPS.indexOf(condition.op) >= 0) {
      condition.value = [0, 1].map(function (i) {
        const input = row.querySelector('[data-stock-value="' + i + '"]');

        return input ? input.value.trim() : "";
      });
      return;
    }

    const input = row.querySelector('[data-stock-value=""]');
    const text = input ? input.value.trim() : "";

    condition.value =
      LIST_OPS.indexOf(condition.op) >= 0
        ? text
            .split(",")
            .map(function (part) {
              return part.trim();
            })
            .filter(Boolean)
        : text;
  }

  // The same checks as saving (Stock_Rules::clean()), so "Primijeni" never puts in what "Spremi" refuses.
  function stockProblem() {
    if (!stockDraft.groups.length) {
      return "Dodaj barem jedno pravilo.";
    }

    for (let g = 0; g < stockDraft.groups.length; g++) {
      const group = stockDraft.groups[g];
      const place = "Pravilo " + (g + 1) + ": ";

      if (!group.result) {
        return place + "odaberi rezultat.";
      }

      for (let c = 0; c < group.when.length; c++) {
        const condition = group.when[c];
        const value = condition.value;

        if (!condition.field) {
          return place + "odaberi izvorno polje.";
        }

        if (!condition.op) {
          return place + "odaberi operator.";
        }

        if (RANGE_OPS.indexOf(condition.op) >= 0) {
          if (!Array.isArray(value) || !NUMBER_RE.test(value[0] || "") || !NUMBER_RE.test(value[1] || "")) {
            return place + "raspon traži dva broja.";
          }
        } else if (LIST_OPS.indexOf(condition.op) >= 0) {
          if (!Array.isArray(value) || !value.length) {
            return place + "upiši barem jednu vrijednost.";
          }
        } else if (
          NUMBER_OPS.some(function (pair) {
            return pair[0] === condition.op;
          })
        ) {
          if (!NUMBER_RE.test(String(value))) {
            return place + "usporedba traži broj.";
          }
        } else if ("" === String(value)) {
          return place + "upiši vrijednost.";
        }
      }
    }

    return "";
  }

  function showStockError(message) {
    const line = stockDialog.querySelector("[data-stock-error]");

    line.textContent = message || "";
    line.hidden = !message;
  }

  function staleStockPreview() {
    if (!stockPreview) {
      return;
    }

    stockPreview = null;
    stockPreviewTicket++;
    stockDialog.querySelector("[data-stock-preview-out]").innerHTML =
      '<p class="cdc-stock-rules__muted">Pravila su promijenjena. Pregledaj rezultat ponovno.</p>';
  }

  function openStockRules() {
    if (!stockDialog) {
      return;
    }

    stockDraft = copyRules(catalog.stockRules) || startingRules();
    stockPreview = null;
    stockPreviewTicket++;
    showStockError("");
    stockDialog.querySelector("[data-stock-preview-out]").innerHTML =
      '<p class="cdc-stock-rules__muted">Pregled čita spremljeni katalog ove trgovine istim pravilima kao sinkronizacija. Ništa se ne sprema i ne šalje dobavljaču.</p>';
    stockDialog.querySelector("[data-stock-rules-restore]").hidden = !(catalog.stock && catalog.stock.recommended);
    renderStockGroups();

    if ("function" === typeof stockDialog.showModal) {
      stockDialog.showModal();
    }
  }

  function closeStockRules() {
    stockDraft = null;
    stockPreview = null;
    stockPreviewTicket++;

    if (stockDialog && stockDialog.open) {
      stockDialog.close();
    }
  }

  function previewStockRules() {
    const problem = stockProblem();
    const out = stockDialog.querySelector("[data-stock-preview-out]");

    showStockError(problem);

    if (problem) {
      return;
    }

    const body = new FormData();
    const ticket = ++stockPreviewTicket;

    body.set("action", "cbc_wizard_stock_preview");
    body.set("cbc_supplier", catalog.supplier);
    body.set("fields", JSON.stringify(fieldsPayload()));
    body.set("rules", JSON.stringify(stockDraft));
    body.set("categories", JSON.stringify(Array.from(catalog.selected)));
    out.innerHTML = '<p class="cdc-stock-rules__muted">Čitam lokalni katalog…</p>';

    post(body)
      .then(function (result) {
        if (ticket !== stockPreviewTicket || !stockDraft) {
          return;
        }

        if (!result || !result.success) {
          out.innerHTML =
            '<p class="cdc-stock-rules__muted">' + esc((result && result.data && result.data.message) || texts.network) + "</p>";
          return;
        }

        stockPreview = result.data;
        out.innerHTML = stockPreviewHtml(result.data);
        renderStockGroups();
      })
      .catch(function () {
        if (ticket === stockPreviewTicket) {
          out.innerHTML = '<p class="cdc-stock-rules__muted">' + esc(texts.network) + "</p>";
        }
      });
  }

  function stockPreviewHtml(r) {
    const totals = r.totals || {};
    const changes = r.changes || {};
    const against = r.contradictions || {};
    let html = "";

    if (!r.complete) {
      html +=
        '<p class="cdc-stock-rules__limit"><span class="dashicons dashicons-warning" aria-hidden="true"></span>Djelomičan pregled: pročitano ' +
        count(r.scanned) +
        " od " +
        count(r.total) +
        " artikala (vremensko ograničenje). Brojevi ispod nisu potpuni.</p>";
    }

    html +=
      '<div class="cdc-stock-rules__totals">' +
      ["instock", "outofstock", "onbackorder", "keep"]
        .map(function (name) {
          return (
            '<span class="cdc-stock-rules__total is-' +
            name +
            '"><strong>' +
            count(totals[name]) +
            "</strong>" +
            esc(STOCK_NAMES[name]) +
            "</span>"
          );
        })
        .join("") +
      "</div>";

    const notes = [];

    notes.push(
      count(r.scanned) +
        " " +
        plural(r.scanned, "artikl", "artikla", "artikala") +
        (Array.from(catalog.selected).length ? " u odabranim kategorijama" : " u katalogu") +
        (r.complete ? "." : " pročitano."),
    );

    if (totals.keep) {
      notes.push(
        "Bez promjene: " +
          count(totals.keep) +
          " (nepoznata vrijednost ili rezultat „Bez promjene”); takvi proizvodi zadržavaju zalihu i objavu, a novi se ne uvoze kao dostupni.",
      );
    }

    if (r.invalid) {
      notes.push("Neispravna količina (nije broj): " + count(r.invalid) + ".");
    }

    if (changes.linked) {
      notes.push(
        "Proizvodi u trgovini: " +
          count(changes.linked) +
          ", promijenit će se status kod " +
          count(changes.change) +
          (changes.transitions && changes.transitions.length
            ? " (" +
              changes.transitions
                .map(function (move) {
                  return (STOCK_NAMES[move[0]] || move[0]) + " → " + (STOCK_NAMES[move[1]] || move[1]) + ": " + count(move[2]);
                })
                .join(", ") +
              ")"
            : "") +
          ".",
      );
    }

    if (changes.quantity) {
      notes.push(
        "Vode količinu (" +
          count(changes.quantity) +
          "): samo status ih ne mijenja, zadržavaju količinu i lokalne prodaje.",
      );
    }

    if (against.count) {
      notes.push(
        "Količina i status se razlikuju kod " +
          count(against.count) +
          " " +
          plural(against.count, "artikla", "artikla", "artikala") +
          "; odlučuje količina" +
          (against.examples && against.examples.length
            ? " (npr. " +
              against.examples
                .map(function (row) {
                  return row[0] + ": " + count(row[1]) + " kom, pravilo " + (STOCK_NAMES[row[2]] || row[2]);
                })
                .join("; ") +
              ")"
            : "") +
          ".",
      );
    }

    html +=
      '<ul class="cdc-stock-rules__notes">' +
      notes
        .map(function (note) {
          return "<li>" + esc(note) + "</li>";
        })
        .join("") +
      "</ul>";

    Object.keys(r.values || {}).forEach(function (key) {
      const block = r.values[key];

      html +=
        '<div class="cdc-stock-rules__values"><div class="cdc-stock-rules__values-head"><strong>' +
        esc(stockFieldName(key)) +
        "</strong><span>" +
        (block.limited ? "Prikazano prvih " + count(block.list.length) + " različitih vrijednosti, ne sve." : count(block.list.length) + " " + plural(block.list.length, "vrijednost", "vrijednosti", "vrijednosti")) +
        "</span></div>" +
        '<div class="cdc-catalog-preview__scroll"><table><thead><tr><th scope="col">Vrijednost</th><th scope="col">Artikala</th><th scope="col">Status</th></tr></thead><tbody>' +
        block.list
          .map(function (row) {
            return (
              "<tr><td>" +
              ("" === row[0] ? '<em class="cdc-stock-rules__muted">(prazno ili nema polja)</em>' : esc(row[0])) +
              "</td><td>" +
              count(row[1]) +
              '</td><td><span class="cdc-stock-rules__state is-' +
              esc(row[2]) +
              '">' +
              esc(STOCK_NAMES[row[2]] || row[2]) +
              "</span></td></tr>"
            );
          })
          .join("") +
        "</tbody></table></div></div>";
    });

    return html;
  }

  function applyStockRules() {
    const problem = stockProblem();

    showStockError(problem);

    if (problem) {
      return;
    }

    catalog.stockRules = copyRules(stockDraft);
    closeStockRules();
    syncStockMode();
  }

  if (stockDialog) {
    // The rules scroll inside the dialog: the shared dropdown floats the open list over it (admin.js).
    const floatStockMenu = function (picker) {
      window.cbcDropdown.place(picker);
    };

    const closeStockMenu = function (picker) {
      window.cbcDropdown.close(picker);
    };

    const closeStockMenus = function (except) {
      stockDialog.querySelectorAll(".cdc-dropdown.is-open").forEach(function (open) {
        if (open !== except) {
          closeStockMenu(open);
        }
      });
    };

    stockDialog.addEventListener(
      "scroll",
      function (e) {
        if (!e.target.closest || !e.target.closest(".cdc-dropdown__menu")) {
          closeStockMenus();
        }
      },
      true
    );
    window.addEventListener("resize", function () {
      closeStockMenus();
    });

    // A choice in one of our dropdowns: the same as a select's change was.
    const stockPick = function (picker, value) {
      const at = stockCondition(picker);
      const group = stockDraft && stockDraft.groups[at.g];

      if (picker.matches("[data-stock-default]")) {
        stockDraft.default = value;
        renderStockGroups();
        staleStockPreview();
        return;
      }

      if (!group) {
        return;
      }

      if (picker.matches("[data-stock-result]")) {
        group.result = value;
        renderStockGroups();
      } else if (picker.matches("[data-stock-field]")) {
        group.when[at.c].field = value;
        renderStockGroups();
      } else if (picker.matches("[data-stock-op]")) {
        const condition = group.when[at.c];
        const before = RANGE_OPS.indexOf(condition.op) >= 0 || LIST_OPS.indexOf(condition.op) >= 0;

        condition.op = value;

        if (before !== (RANGE_OPS.indexOf(condition.op) >= 0 || LIST_OPS.indexOf(condition.op) >= 0)) {
          condition.value = RANGE_OPS.indexOf(condition.op) >= 0 ? ["", ""] : LIST_OPS.indexOf(condition.op) >= 0 ? [] : "";
        }

        renderStockGroups();
      }

      staleStockPreview();
    };

    stockDialog.addEventListener("input", function (e) {
      if (!e.target.matches("[data-stock-value]") || !stockDraft) {
        return;
      }

      const at = stockCondition(e.target);
      const group = stockDraft.groups[at.g];

      if (group && group.when[at.c]) {
        readStockValue(e.target.closest("[data-stock-condition]"), group.when[at.c]);
        staleStockPreview();
      }
    });

    stockDialog.addEventListener("click", function (e) {
      if (e.target === stockDialog || e.target.closest("[data-stock-rules-cancel]")) {
        closeStockRules();
        return;
      }

      const picker = e.target.closest(".cdc-dropdown");
      const trigger = e.target.closest(".cdc-dropdown__trigger");
      const option = e.target.closest(".cdc-dropdown__option");

      closeStockMenus(picker);

      if (picker && trigger) {
        e.preventDefault();

        if (picker.classList.contains("is-open")) {
          closeStockMenu(picker);
        } else {
          picker.classList.add("is-open");
          trigger.setAttribute("aria-expanded", "true");
          floatStockMenu(picker);
        }

        return;
      }

      if (picker && option) {
        e.preventDefault();

        if (!option.classList.contains("is-header") && stockDraft) {
          closeStockMenu(picker);
          stockPick(picker, option.dataset.value || "");
        }

        return;
      }

      if (!stockDraft) {
        return;
      }

      const at = stockCondition(e.target);
      const group = stockDraft.groups[at.g];
      let changed = true;

      if (e.target.closest("[data-stock-rules-apply]")) {
        applyStockRules();
        return;
      }

      if (e.target.closest("[data-stock-preview]")) {
        previewStockRules();
        return;
      }

      if (e.target.closest("[data-stock-rules-restore]")) {
        stockDraft = copyRules(catalog.stock.recommended);
      } else if (e.target.closest("[data-stock-group-add]")) {
        stockDraft.groups.push({ result: "", when: [{ field: "", op: "", value: "" }] });
      } else if (group && e.target.closest("[data-stock-and]")) {
        group.when.splice(at.c + 1, 0, { field: group.when[at.c].field, op: "", value: "" });
      } else if (group && e.target.closest("[data-stock-remove]")) {
        group.when.splice(at.c, 1);

        if (!group.when.length) {
          stockDraft.groups.splice(at.g, 1);
        }
      } else if (group && e.target.closest("[data-stock-group-remove]")) {
        stockDraft.groups.splice(at.g, 1);
      } else if (group && e.target.closest("[data-stock-move]")) {
        const to = at.g + Number(e.target.closest("[data-stock-move]").dataset.stockMove);

        if (to >= 0 && to < stockDraft.groups.length) {
          stockDraft.groups.splice(to, 0, stockDraft.groups.splice(at.g, 1)[0]);
        }
      } else {
        changed = false;
      }

      if (changed) {
        showStockError("");
        renderStockGroups();
        staleStockPreview();
      }
    });

    stockDialog.addEventListener("cancel", function () {
      stockDraft = null;
      stockPreview = null;
    });
  }

  document.addEventListener("click", function (e) {
    if (e.target.closest("[data-stock-rules-open]")) {
      e.preventDefault();
      openStockRules();
    }
  });

  // How the form maps stock: the quantity, the status with its rules, both, or nothing.
  // --- "Atribut proizvoda" (2.1.8): each field its own product attribute, named after the source field until
  // the shop renames it here. The source key never changes.
  const attributeDialog = document.getElementById("cbc-attribute-name");
  let attributeKey = "";

  function attributeKeys() {
    const keys = Object.keys(catalog.targets).filter(function (key) {
      return [].concat(catalog.targets[key] || []).indexOf("attribute") >= 0;
    });

    (catalog.extraRows || []).forEach(function (row) {
      if (row.source && "attribute" === row.target && keys.indexOf(row.source) < 0) {
        keys.push(row.source);
      }
    });

    return keys;
  }

  function attributeName(key) {
    const saved = (catalog.attributeNames || {})[key];
    const field = fieldByKey(key);
    const label = field ? String(field.label || "") : key;

    return saved ? saved : label.replace(/^.*\//, "").replace(/^@/, "") || key;
  }

  function attributeNamesPayload() {
    const out = {};

    attributeKeys().forEach(function (key) {
      out[key] = attributeName(key);
    });

    return out;
  }

  function attributeTwin() {
    const seen = Object.create(null);
    let twin = "";

    attributeKeys().forEach(function (key) {
      const name = attributeName(key).trim();
      const slug = name.toLowerCase();

      if (!twin && seen[slug]) {
        twin = name;
      }

      seen[slug] = true;
    });

    return twin;
  }

  function attributeGear(key) {
    const title = "Naziv atributa: " + attributeName(key);

    return (
      '<button type="button" class="cdc-field-table__gear" data-attribute-name-open data-key="' +
      esc(key) +
      '" title="' +
      esc(title) +
      '" aria-label="' +
      esc(title) +
      '">' +
      '<span class="dashicons dashicons-admin-generic" aria-hidden="true"></span></button>'
    );
  }

  function closeAttributeName() {
    attributeKey = "";

    if (attributeDialog && attributeDialog.open) {
      attributeDialog.close();
    }
  }

  if (attributeDialog) {
    attributeDialog.addEventListener("click", function (e) {
      if (e.target === attributeDialog || e.target.closest("[data-attribute-name-cancel]")) {
        closeAttributeName();
        return;
      }

      if (attributeKey && e.target.closest("[data-attribute-name-apply]")) {
        const input = attributeDialog.querySelector("[data-attribute-name-input]");
        const name = String(input.value || "").trim();
        const field = fieldByKey(attributeKey);

        catalog.attributeNames = catalog.attributeNames || {};

        if (name && name !== attributeName(attributeKey)) {
          catalog.attributeNames[attributeKey] = name;
        } else if (!name) {
          delete catalog.attributeNames[attributeKey];
        }

        const row = fieldRows.querySelector('tr[data-field-key="' + attributeKey + '"]');
        const gear = row && row.querySelector("[data-attribute-name-open]");

        if (gear) {
          gear.outerHTML = attributeGear(attributeKey);
        }

        closeAttributeName();

        if (field && attributeTwin()) {
          showError(saveError, "Dva polja imaju isti naziv atributa „" + attributeTwin() + "”. Promijeni naziv jednoga.", false);
        }
      }
    });
  }

  document.addEventListener("click", function (e) {
    const open = e.target.closest("[data-attribute-name-open]");

    if (!open || !attributeDialog) {
      return;
    }

    attributeKey = open.dataset.key || "";
    const field = fieldByKey(attributeKey);
    attributeDialog.querySelector("[data-attribute-name-text]").textContent =
      "Polje " +
      (field ? field.label : attributeKey) +
      " postaje atribut proizvoda s tim nazivom; vrijednost polja je vrijednost atributa. Izvorno polje se ne mijenja. Prazno vraća izvorni naziv.";
    attributeDialog.querySelector("[data-attribute-name-input]").value = attributeName(attributeKey);

    if ("function" === typeof attributeDialog.showModal) {
      attributeDialog.showModal();
    }
  });

  // --- Selling and sale price options (2.1.8): VAT of the source price and rounding, saved with the mapping.
  const PRICE_TAX = [
    ["incl", "Uključuje PDV"],
    ["excl", "Ne uključuje PDV"],
  ];
  // The purchase price: as before (the VAT of the price rules is added) until the shop chooses.
  const COST_TAX = [
    ["legacy", "Kao dosad (dodaje se PDV iz pravila cijena)"],
    ["excl", "Ne uključuje PDV"],
    ["incl", "Uključuje PDV"],
  ];
  const PRICE_ROUNDING = [
    ["none", "Bez zaokruživanja"],
    ["099", "Na .99 (npr. 999,99 €)"],
    ["round", "Na pune eure"],
  ];
  const priceDialog = document.getElementById("cbc-price-options");
  let priceDraft = null;

  function copyPriceOptions(raw) {
    const out = {};

    PRICE_TARGETS.forEach(function (target) {
      const one = (raw && raw[target]) || {};

      if ("regular_price" === target) {
        out[target] = { tax: ["incl", "excl"].indexOf(one.tax) >= 0 ? one.tax : "legacy" };
        return;
      }

      out[target] = {
        tax: "excl" === one.tax ? "excl" : "incl",
        rounding: ["099", "round"].indexOf(one.rounding) >= 0 ? one.rounding : "none",
      };
    });

    return out;
  }

  // A price field outside the sources the price pass reads is refreshed only with the catalog. An
  // "Atribut proizvoda" field has its attribute name.
  function priceExtras(key, target) {
    if ("attribute" === target) {
      return attributeGear(key);
    }

    if (PRICE_TARGETS.indexOf(target) < 0) {
      return "";
    }

    const field = fieldByKey(key);
    const source = (catalog.sources || []).filter(function (one) {
      return field && one.id === field.source;
    })[0];
    const hint =
      source && false === source.prices
        ? '<span class="dashicons dashicons-clock" data-price-hint title="' +
          esc(texts.priceCatalog || "") +
          '" aria-label="' +
          esc(texts.priceCatalog || "") +
          '"></span>'
        : "";

    return priceGear(target) + hint;
  }

  function priceGear(target) {
    const title = "regular_price" === target ? "PDV nabavne cijene" : "PDV i zaokruživanje";

    return (
      '<button type="button" class="cdc-field-table__gear" data-price-options-open data-target="' +
      esc(target) +
      '" title="' +
      title +
      '" aria-label="' +
      title +
      '">' +
      '<span class="dashicons dashicons-admin-generic" aria-hidden="true"></span></button>'
    );
  }

  function renderPriceOptions() {
    const cost = "regular_price" === priceDraft.target;
    const rounding = priceDialog.querySelector("[data-price-rounding-box]");

    priceDialog.querySelector("[data-price-tax-box]").innerHTML = stockPicker("data-price-tax", "Izvorna cijena", cost ? COST_TAX : PRICE_TAX, priceDraft.tax);
    // The purchase price is rounded by the price rules (Postavke → Cijene), as before.
    rounding.innerHTML = cost ? "" : stockPicker("data-price-rounding", "Zaokruživanje", PRICE_ROUNDING, priceDraft.rounding);
    rounding.hidden = cost;
    priceDialog.querySelector("[data-price-rounding-label]").hidden = cost;
  }

  function openPriceOptions(target) {
    if (!priceDialog || PRICE_TARGETS.indexOf(target) < 0) {
      return;
    }

    catalog.priceOptions = copyPriceOptions(catalog.priceOptions);
    priceDraft = Object.assign({ target: target }, catalog.priceOptions[target]);
    priceDialog.querySelector("[data-price-options-title]").textContent = targetLabel(target) + ("regular_price" === target ? ": PDV" : ": PDV i zaokruživanje");
    priceDialog.querySelector("[data-price-options-text]").textContent =
"regular_price" === target
        ? "Marže, minimalna zarada i zaokruživanje ostaju iz pravila cijena. „Kao dosad” dodaje PDV iz pravila cijena kao do sada. Uključuje ili ne uključuje PDV: PDV se računa prema poreznim postavkama trgovine i poreznoj klasi proizvoda, samo jednom."
        : "selling_price" === target
        ? "Cijena se upisuje kako je dobavljač daje, bez marže i minimalne zarade. PDV se preračunava prema poreznim postavkama trgovine i poreznoj klasi proizvoda, samo jednom."
        : "Akcijska cijena upisuje se samo kad je niža od redovne. Connect uklanja samo akciju koju je sam upisao, kad izvor potvrdi da je završila; ručne akcije ostaju.";
    renderPriceOptions();

    if ("function" === typeof priceDialog.showModal) {
      priceDialog.showModal();
    }
  }

  function closePriceOptions() {
    priceDraft = null;

    if (priceDialog && priceDialog.open) {
      priceDialog.close();
    }
  }

  if (priceDialog) {
    priceDialog.addEventListener("click", function (e) {
      if (e.target === priceDialog || e.target.closest("[data-price-options-cancel]")) {
        closePriceOptions();
        return;
      }

      if (!priceDraft) {
        return;
      }

      if (e.target.closest("[data-price-options-apply]")) {
        catalog.priceOptions[priceDraft.target] =
          "regular_price" === priceDraft.target ? { tax: priceDraft.tax } : { tax: priceDraft.tax, rounding: priceDraft.rounding };
        closePriceOptions();
        return;
      }

      const picker = e.target.closest(".cdc-dropdown");
      const trigger = e.target.closest(".cdc-dropdown__trigger");
      const option = e.target.closest(".cdc-dropdown__option");

      priceDialog.querySelectorAll(".cdc-dropdown.is-open").forEach(function (open) {
        if (open !== picker) {
          open.classList.remove("is-open");
          open.querySelector(".cdc-dropdown__trigger").setAttribute("aria-expanded", "false");
        }
      });

      if (picker && trigger) {
        e.preventDefault();

        const open = !picker.classList.contains("is-open");

        picker.classList.toggle("is-open", open);
        trigger.setAttribute("aria-expanded", open ? "true" : "false");
        return;
      }

      if (picker && option && !option.classList.contains("is-header")) {
        e.preventDefault();

        if (picker.matches("[data-price-tax]")) {
          priceDraft.tax = option.dataset.value || "incl";
        } else {
          priceDraft.rounding = option.dataset.value || "none";
        }

        renderPriceOptions();
      }
    });

    priceDialog.addEventListener("cancel", function () {
      priceDraft = null;
    });
  }

  document.addEventListener("click", function (e) {
    const open = e.target.closest("[data-price-options-open]");

    if (open) {
      e.preventDefault();
      openPriceOptions(open.dataset.target || "");
    }
  });

  function stockGear() {
    return (
      '<button type="button" class="cdc-field-table__gear" data-stock-rules-open title="Pravila statusa zalihe" aria-label="Pravila statusa zalihe">' +
      '<span class="dashicons dashicons-admin-generic" aria-hidden="true"></span></button>'
    );
  }

  function stockParts(quantity, status) {
    const parts = [];

    if (quantity) {
      parts.push("količina iz polja " + sourceLabel(quantity));
    }

    if (status) {
      if (!catalog.stockRules) {
        parts.push("status iz polja " + sourceLabel(status) + ": dodaj pravila");
      } else {
        const groups = catalog.stockRules.groups.length;

        parts.push(
          "status prema " +
            (sameRules(catalog.stockRules, catalog.stock && catalog.stock.recommended) ? "preporučenim" : "prilagođenim") +
            " pravilima (" +
            count(groups) +
            " " +
            plural(groups, "pravilo", "pravila", "pravila") +
            ")",
        );
      }
    }

    return parts;
  }

  // Fields of joined sources whose rows give one product different values (2.1.8): a destination of one
  // value takes none of them, and the shop keeps what it has. Lists (pictures, tags, specifications) take all.
  // Purchase and selling price both mapped: the selling price decides (Pricing\Price_Way).
  function syncPriceWay() {
    const box = document.getElementById("cbc-fields-price-way");

    if (box) {
      box.style.display = stockTargetKey("selling_price") && stockTargetKey("regular_price") ? "flex" : "none";
    }
  }

  function syncSplit() {
    syncPriceWay();

    const box = document.getElementById("cbc-fields-split");

    if (!box) {
      return;
    }

    const split = catalog.split || { fields: [], lists: [] };
    const lists = split.lists || [];
    const parts = [];

    (split.fields || []).forEach(function (field) {
      const targets = [catalog.targets[field.key] || ""].concat(
        (catalog.extraRows || [])
          .filter(function (row) {
            return row.source === field.key;
          })
          .map(function (row) {
            return row.target;
          }),
      );
      const single = targets.filter(function (target) {
        return target && -1 === lists.indexOf(target);
      });

      if (single.length) {
        parts.push(
          sourceLabel(field.key) + " → " + single.map(targetLabel).join(", ") + " (" + Number(field.count || 0).toLocaleString("hr-HR") + " proizvoda)",
        );
      }
    });

    box.style.display = parts.length ? "flex" : "none";
    box.querySelector("[data-cbc-fields-split-text]").textContent = parts.length
      ? "Povezani izvor ima više redaka s različitim vrijednostima za isti proizvod: " +
        parts.join("; ") +
        ". Takva vrijednost se ne upisuje i proizvod zadržava dosadašnju. Odaberi odredište koje prima više vrijednosti (slike, galerija, oznake, specifikacije, atributi) ili drugo polje."
      : "";
  }

  function syncStockMode() {
    syncSplit();

    if (!stockModeBox) {
      return;
    }

    const text = stockModeBox.querySelector("[data-cbc-stock-mode-text]");
    const edit = stockModeBox.querySelector("[data-stock-rules-open]");
    const remap = (catalog.stock && catalog.stock.remap) || "";
    const quantity = stockTargetKey("stock_quantity");
    const status = stockTargetKey("stock_status");

    stockModeBox.classList.remove("cdc-notice--warning");
    edit.hidden = !status;

    // A mapping saved with the removed "Zaliha (dosadašnje ponašanje)" (2.1.7): nothing of this supplier is
    // written into the shop until stock is mapped again (or left out) and saved.
    if (remap) {
      stockModeBox.style.display = "flex";
      stockModeBox.classList.add("cdc-notice--warning");
      text.textContent =
        "Zalihu treba ponovno mapirati. Polje " +
        sourceLabel(remap) +
        " bilo je mapirano na uklonjeno odredište „Zaliha (dosadašnje ponašanje)”. Odaberi „Količina zalihe” i/ili „Status zalihe” ili ostavi zalihu nemapiranu, pa spremi. Do spremanja se proizvodi ovog dobavljača ne mijenjaju." +
        (quantity || status ? " Odabrano: " + stockParts(quantity, status).join(", ") + "." : "");
      return;
    }

    // Stock or price fields saved before 2.1.8 that the catalog and the price list both have (own supplier):
    // the price list's value is still used until the shop picks the source and saves.
    const sources = quantity || status ? (catalog.stock && catalog.stock.sources) || [] : [];
    const price = catalog.priceSource || "";

    if (sources.length || price) {
      const parts = [];

      if (price) {
        parts.push("Polje " + sourceLabel(price) + " (cijena) postoji i u katalogu i u cjeniku. Do sada je sinkronizacija cijena upisivala vrijednost iz cjenika.");
      }

      if (sources.length) {
        parts.push("Polje " + sources.map(sourceLabel).join(", ") + " (zaliha) postoji i u katalogu i u cjeniku. Do sada su pravila zalihe čitala vrijednost iz cjenika.");
      }

      stockModeBox.style.display = "flex";
      stockModeBox.classList.add("cdc-notice--warning");
      text.textContent = catalog.confirmSources
        ? "Izvor polja je potvrđen. Spremi za primjenu: " + sourceChanges(sources, price).map(function (change) { return change.field + " → " + change.after; }).join(", ") + "."
        : "Potvrdi izvor polja. " +
          parts.join(" ") +
          " Za vrijednost iz kataloga potvrdi promjenu, a za vrijednost iz cjenika mapiraj redak tog polja u Cjeniku. Ostala spremanja ne mijenjaju izvor; do potvrde sve radi kao dosad.";

      if (!catalog.confirmSources) {
        text.appendChild(document.createTextNode(" "));
        const button = document.createElement("button");
        button.type = "button";
        button.className = "cdc-btn cdc-btn--ghost cdc-stock-mode__confirm";
        button.textContent = "Potvrdi izvor…";
        button.addEventListener("click", function () {
          confirmSources(sources, price);
        });
        text.appendChild(button);
      }
      return;
    }

    if (!quantity && !status) {
      stockModeBox.style.display = "none";
      return;
    }

    stockModeBox.style.display = "flex";

    const parts = stockParts(quantity, status);

    if (status && !catalog.stockRules) {
      stockModeBox.classList.add("cdc-notice--warning");
    }

    text.textContent =
      "Zaliha: " +
      parts.join(", ") +
      "." +
      (quantity && status ? " Količina odlučuje je li proizvod na zalihi; pravila još određuju narudžbu bez komada." : "");
  }

  // Same-named fields saved before 2.1.8: what each reads now, what it reads after the confirmation, and where it goes.
  function sourceChanges(sources, price) {
    const out = [];

    if (price) {
      out.push({ field: sourceLabel(price), before: "Cjenik", after: "Katalog", target: "Cijena" });
    }

    sources.forEach(function (key) {
      out.push({ field: sourceLabel(key), before: "Cjenik", after: "Katalog", target: "Zaliha" });
    });

    return out;
  }

  // The dialog that confirms a change of source; the change is saved with the next "Spremi".
  function confirmSources(sources, price) {
    const dialog = document.getElementById("cbc-source-confirm");
    const list = dialog ? dialog.querySelector("[data-source-confirm-list]") : null;

    if (!dialog || !list || typeof dialog.showModal !== "function") {
      return;
    }

    list.textContent = "";
    sourceChanges(sources, price).forEach(function (change) {
      const row = document.createElement("li");
      row.textContent = change.field + " (" + change.target + "): " + change.before + " → " + change.after;
      list.appendChild(row);
    });

    dialog.querySelectorAll("[data-source-confirm-close]").forEach(function (button) {
      button.onclick = function () {
        dialog.close();
      };
    });

    dialog.querySelector("[data-source-confirm-apply]").onclick = function () {
      catalog.confirmSources = true;
      dialog.close();
      syncStockMode();
    };

    dialog.showModal();
  }

  // A recompute of the stored catalog after other rules: shown until it is done, then when WooCommerce follows.
  function syncStockRecompute(state) {
    if (!stockRecomputeBox) {
      return;
    }

    const text = stockRecomputeBox.querySelector("[data-cbc-stock-recompute-text]");

    window.clearTimeout(stockPollTimer);

    if (!state) {
      stockRecomputeBox.style.display = "none";
      return;
    }

    catalog.stockPaused = !!state.paused;
    stockRecomputeBox.style.display = "flex";
    text.textContent =
      "Pravila zalihe primjenjuju se na lokalni katalog (bez poziva dobavljaču). Uvoz za to vrijeme čeka. " +
      (state.paused
        ? "Dobavljač je pauziran: cijene i zalihe u WooCommerceu ažuriraju se nakon nastavka rada."
        : "Cijene i zalihe u WooCommerceu ažuriraju se odmah nakon toga, bez opisa i fotografija.");
    stockPollTimer = window.setTimeout(pollStockRecompute, 5000);
  }

  function pollStockRecompute() {
    const body = new FormData();

    body.set("action", "cbc_catalog");
    body.set("cbc_supplier", catalog.supplier);

    post(body)
      .then(function (result) {
        const stock = result && result.success ? result.data.stock : null;
        const state = stock ? stock.recompute : null;

        if (stock) {
          catalog.stockPaused = !!stock.paused;
        }

        if (state) {
          syncStockRecompute(state);
          return;
        }

        syncStockRecompute(null);
        stockRecomputeBox.style.display = "flex";
        stockRecomputeBox.querySelector("[data-cbc-stock-recompute-text]").textContent =
          "Pravila zalihe primijenjena su na lokalni katalog. Cijene i zalihe u WooCommerceu ažuriraju se kroz uvoz cijena i zaliha" +
          (catalog.stockPaused ? " nakon nastavka rada dobavljača." : ".");
      })
      .catch(function () {
        stockPollTimer = window.setTimeout(pollStockRecompute, 15000);
      });
  }

  function renderFields() {
    closeFieldMenus();
    // Mapping Brand adds or drops the brand step of an own supplier.
    syncOrder();

    if (!catalog.fields.length) {
      fieldRows.innerHTML = emptyRow(3, "");
      updateFieldCount();
      return;
    }

    const filtering = !!catalog.fieldQuery.trim() || catalog.fieldMapped;
    const names = sourceNames();
    const row = fieldRowHtml.bind(null, { link: linkTitle(names), names: names });
    let html = "";

    fieldGroups().forEach(function (group) {
      const shown = group.fields.filter(fieldShown);

      if (filtering && !shown.length) {
        return;
      }

      const open = filtering || catalog.fieldOpen.has(group.id);

      html +=
        '<tr class="cdc-field-group" data-field-group="' +
        esc(group.id) +
        '"><td colspan="3"><button type="button" class="cdc-field-group__toggle" aria-expanded="' +
        (open ? "true" : "false") +
        '"><span class="cdc-tree-toggle" aria-hidden="true">' +
        CHEVRON +
        '</span><span class="cdc-field-group__name">' +
        esc(group.name || "Polja") +
        "</span>" +
        (group.file
          ? '<span class="cdc-field-group__file">' + esc(group.file) + "</span>"
          : "") +
        '<span class="cdc-field-group__count">' +
        count(group.fields.length) +
        " " +
        plural(group.fields.length, "polje", "polja", "polja") +
        "</span></button></td></tr>";

      if (open) {
        html += shown.map(row).join("");
      }
    });

    fieldRows.innerHTML =
      (html || emptyRow(3, "Nijedno polje ne odgovara pretrazi.")) +
      extraRowsHtml();

    updateFieldCount();
  }

  // A field the plugin reads from more places (a fallback, a unit) names them on its rule icon.
  function ruleTitle(names, field) {
    return (
      "Čita i: " +
      (field.rule || [])
        .map(function (place) {
          return (names[place.source] || place.source) + " " + place.path;
        })
        .join(", ")
    );
  }

  function fieldRowHtml(ctx, field) {
    const link = ctx.link;
    const rule = field.rule && field.rule.length && !field.merged ? ruleTitle(ctx.names, field) : "";
    // A mapping saved before 2.1.8 on a key that reads several source fields: it keeps working until the
    // shop maps one source field instead (its own row) and saves.
    const merged = field.merged
      ? "Spojeno polje iz starije verzije: Connect čita " +
        (ctx.names[field.source] || field.source) +
        " " +
        field.label +
        ", a kad je prazno: " +
        (field.rule || [])
          .map(function (place) {
            return (ctx.names[place.source] || place.source) + " " + place.path;
          })
          .join(", ") +
        ". Sinkronizacija radi kao dosad. Odaberi odredište na retku izvornog polja i spremi."
      : "";
    const chosen = variationRole(field.key) || catalog.targets[field.key] || "";
    const lines = (field.sample || "").indexOf("\n") !== -1;

    return (
      '<tr data-field-key="' +
      esc(field.key) +
      '">' +
      '<td class="cdc-field-table__source"><span class="cdc-field-table__source-name">' +
      esc(field.label) +
      (field.link
        ? '<span class="dashicons dashicons-admin-links" title="' +
          esc(link) +
          '" aria-label="' +
          esc(link) +
          '"></span>'
        : "") +
      (merged
        ? ' <span class="cdc-badge cdc-badge--unmapped" title="' +
          esc(merged) +
          '">Spojeno: provjeri</span>'
        : "") +
      (rule
        ? '<span class="dashicons dashicons-randomize" title="' +
          esc(rule) +
          '" aria-label="' +
          esc(rule) +
          '"></span>'
        : "") +
      "</span></td>" +
      '<td class="cdc-field-table__values"><span class="cdc-field-table__sample' +
      (lines ? " is-lines" : "") +
      '" title="' +
      esc(field.sample) +
      '">' +
      esc(field.sample || "—") +
      "</span></td>" +
      '<td class="cdc-field-table__woo"><div class="cdc-field-table__pick"><div class="cdc-dropdown" data-field-picker>' +
      '<button type="button" class="cdc-dropdown__trigger' +
      (chosen ? "" : " is-empty") +
      '" aria-haspopup="listbox" aria-expanded="false" aria-label="' +
      esc(field.label) +
      '">' +
      '<span class="cdc-dropdown__trigger-text">' +
      esc(targetLabel(chosen)) +
      "</span>" +
      CHEVRON +
      "</button>" +
      // Built when opened (fieldMenuHtml()): hundreds of rows do not each carry every destination.
      '<ul class="cdc-dropdown__menu" role="listbox"></ul>' +
      "</div>" +
      ("stock_status" === chosen ? stockGear() : "") +
      priceExtras(field.key, chosen) +
      "</div></td>" +
      "</tr>"
    );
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
      '<ul class="cdc-dropdown__menu" role="listbox">' +
      menu +
      "</ul></div>"
    );
  }

  // A field in a list of all fields: its name in the file and the source it is in.
  function fieldName(field) {
    let name = "";

    (catalog.sources || []).forEach(function (source) {
      if (source.id === (field.source || "")) {
        name = source.name;
      }
    });

    return (field.label || field.key) + (name ? " · " + name : "");
  }

  function extraSourceMenu(row) {
    let html =
      '<li class="cdc-dropdown__option' +
      (row.source ? "" : " is-selected") +
      '" role="option" data-value="" aria-selected="' +
      (row.source ? "false" : "true") +
      '">Odaberi polje</li>';

    catalog.fields.forEach(function (field) {
      const on = field.key === row.source;

      html +=
        '<li class="cdc-dropdown__option' +
        (on ? " is-selected" : "") +
        '" role="option" data-value="' +
        esc(field.key) +
        '" aria-selected="' +
        (on ? "true" : "false") +
        '">' +
        esc(fieldName(field)) +
        "</li>";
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
    if (row.target && !wooTarget(row.target)) {
      html += option([row.target, targetLabel(row.target)]);
    }

    return (
      html +
      targetGroupsHtml(
        wooTargets.filter(function (target) {
          return (
            extraAllowed(target[0]) &&
            !(target[4] && target[4].legacy && target[0] !== row.target)
          );
        }),
        option,
      )
    );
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

    return out;
  }

  function updateFieldCount() {
    const used = catalog.fields.filter(function (field) {
      return !!catalog.targets[field.key] || !!variationRole(field.key);
    }).length;

    syncCreateNotice();
    syncSkuReview();
    syncStockMode();

    fieldCount.textContent =
      "Preuzima se " +
      count(used) +
      " od " +
      count(catalog.fields.length) +
      " " +
      plural(catalog.fields.length, "polja", "polja", "polja");
    syncSummary();
  }

  const fieldSearch = document.getElementById("cbc-field-search");
  const fieldMappedOnly = document.getElementById("cbc-field-mapped");

  if (fieldSearch) {
    fieldSearch.addEventListener("input", function () {
      catalog.fieldQuery = fieldSearch.value;
      renderFields();
    });
  }

  if (fieldMappedOnly) {
    fieldMappedOnly.addEventListener("change", function () {
      catalog.fieldMapped = fieldMappedOnly.checked;
      renderFields();
    });
  }

  const restoreButton = document.getElementById("cbc-field-restore");

  // The recommended mapping again (Quick Connect's own, an own supplier's suggestions); saved on "Spremi".
  if (restoreButton) {
    restoreButton.addEventListener("click", function () {
      if (!catalog.loaded) {
        return;
      }

      const valid = new Set(
        wooTargets.map(function (target) {
          return target[0];
        }),
      );

      catalog.extraRows = [];
      catalog.fields.forEach(function (field) {
        const target = String(field.recommended || "");

        if (!variationRole(field.key)) {
          catalog.targets[field.key] = valid.has(target) ? target : "";
        }
      });

      renderFields();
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

  fieldRows.addEventListener("input", function (e) {
    const input = e.target.closest("[data-field-picker] .cdc-dropdown__search input");

    if (input) {
      filterTargetMenu(input.closest(".cdc-dropdown__menu"), input.value);

      if (window.cbcDropdown) {
        window.cbcDropdown.place(input.closest("[data-field-picker]"));
      }
    }
  });

  fieldRows.addEventListener("keydown", function (e) {
    if (e.target.closest("[data-field-picker] .cdc-dropdown__search") && "Escape" !== e.key) {
      e.stopPropagation();

      if ("Enter" === e.key) {
        e.preventDefault();
      }
    }
  });

  // One WooCommerce field takes one supplier field (unless the destination takes several); picking it
  // again moves it here.
  fieldRows.addEventListener("click", function (e) {
    const group = e.target.closest(".cdc-field-group__toggle");

    if (group) {
      e.preventDefault();

      const id = group.closest("[data-field-group]").dataset.fieldGroup;

      if (catalog.fieldQuery.trim() || catalog.fieldMapped) {
        return;
      }

      if (catalog.fieldOpen.has(id)) {
        catalog.fieldOpen.delete(id);
      } else {
        catalog.fieldOpen.add(id);
      }

      renderFields();
      return;
    }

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
        const row = dropdown.closest("tr[data-field-key]");
        const menu = dropdown.querySelector(".cdc-dropdown__menu");

        // Built on opening, with what is taken now.
        if (row && menu) {
          menu.innerHTML = fieldMenuHtml(row.dataset.fieldKey);
        }

        dropdown.classList.add("is-open");
        trigger.setAttribute("aria-expanded", "true");

        if (window.cbcDropdown) {
          window.cbcDropdown.place(dropdown);
        }

        const search = menu && menu.querySelector(".cdc-dropdown__search input");

        if (search) {
          search.focus({ preventScroll: true });
        }
      }

      return;
    }

    if (e.target.closest(".cdc-dropdown__search")) {
      return;
    }

    if (!option || !dropdown || option.classList.contains("is-header")) {
      return;
    }

    e.preventDefault();
    e.stopPropagation();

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
    const used = catalog.fields.filter(function (field) {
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
    setSummary("fields", count(used) + " od " + count(catalog.fields.length));

    const margin = defaultMargin();

    setSummary("margin", margin.value + " % (" + margin.from + ")");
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
      .querySelectorAll('[data-footer-step="5"] [data-wizard="prev"]')
      .forEach(function (button) {
        button.disabled = on;
      });
  }

  // A tab saves the whole choice, so it needs the catalog and at least one category.
  function readyToSave() {
    if (!catalog.loaded) {
      showError(saveError, texts.notLoaded, false);
      return false;
    }

    if (0 === selection().products) {
      showTab("categories");
      showError(catalogError, texts.noCategories, false);
      return false;
    }

    return true;
  }

  function save(skip) {
    const body = new FormData();

    hideNotice(saveError);
    hideNotice(saveSuccess);

    // An own supplier saves on its categories or brand step; the save notice is on the Polja step.
    if (!tabs && 3 === currentStep() && !categoriesReady()) {
      return;
    }

    if (!fieldsReady()) {
      if (!tabs && 5 !== currentStep()) {
        goToStep(5);
      }

      return;
    }

    if (tabs && !readyToSave()) {
      return;
    }

    body.set("action", "cbc_save_supplier");
    body.set("cbc_supplier", catalog.supplier);

    const customLabel = form.querySelector(
      '[name="credentials[custom][label]"]',
    );

    if (customLabel && isCustom(catalog.supplier)) {
      body.set("cbc_custom_label", customLabel.value);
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

    if (stockTargetKey("stock_status") && catalog.stockRules) {
      payload.stock_rules = catalog.stockRules;
    }

    if (stockTargetKey("regular_price") || stockTargetKey("selling_price") || stockTargetKey("sale_price")) {
      payload.price_options = copyPriceOptions(catalog.priceOptions);
    }

    payload.attribute_names = attributeNamesPayload();

    if (skuApply && skuApply.checked && skuReview.style.display !== "none") {
      payload.sku_apply = true;
    }

    // Only a confirmed dialog changes the source of same-named fields saved before 2.1.8.
    if (catalog.confirmSources) {
      payload.confirm_sources = true;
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

          if (!tabs && 5 !== currentStep()) {
            goToStep(5);
          }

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
        catalog.configured = true;
        catalog.identity = catalog.identity || skuKey();
        if (payload.sku_apply) {
          catalog.skuApplied = skuKey();
        }

        catalog.skuSeen = null;
        hideSkuReview();
        syncSkuReview();
        showNotice(saveSuccess, texts.savedSettings);

        // Only a confirmed save changes the source of same-named fields (2.1.8); any other save keeps the notice.
        if (payload.confirm_sources) {
          catalog.priceSource = "";
          if (catalog.stock) {
            catalog.stock.sources = [];
          }
        }
        catalog.confirmSources = false;
        syncStockMode();

        if (payload.stock_rules && !sameRules(payload.stock_rules, catalog.stockSaved)) {
          catalog.stockSaved = copyRules(payload.stock_rules);
          pollStockRecompute();
        }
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

    // A connected own supplier continues on the Polja step; otherwise at the connection.
    if (keys && keys.confirmed) {
      enterCatalog(settings.resume, "");
    } else {
      goToStep(2);
    }
  } else if (settings.resume) {
    const radio = form.querySelector(
      'input[name="cbc_supplier"][value="' + settings.resume + '"]',
    );

    if (radio) {
      radio.checked = true;
      syncSupplierFields();
      enterCatalog(settings.resume, "");
    }
  }
})();
