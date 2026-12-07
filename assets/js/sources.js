/**
 * Universal connection sources. The main catalog keeps the connection form.
 * Another source reuses a profile or opens its own login for its own server.
 */
(function () {
  "use strict";

  const PURPOSES = [
    ["catalog", "Katalog"],
    ["price", "Cijene"],
    ["stock", "Dostupnost"],
    ["images", "Fotografije"],
    ["specs", "Specifikacije"],
    ["extra", "Dodatni podaci"],
  ];

  const FORMATS = [
    ["auto", "Automatski"],
    ["xml", "XML"],
    ["json", "JSON"],
    ["csv", "CSV"],
    ["zip", "ZIP"],
  ];

  const AUTH = {
    query: "Prijava u adresi",
    embedded: "Prijava u adresi",
    basic: "Korisnik i lozinka",
    header: "Ključ u zaglavlju",
    none: "Bez prijave",
    mtls: "Certifikat",
    password: "Korisnik i lozinka",
  };

  const MODES = [
    ["link", "Link", "Adresa kataloga", "dashicons-admin-links"],
    ["cert", "Certifikat", "HTTPS i certifikat", "dashicons-lock"],
    ["ftp", "FTP/SFTP", "Poslužitelj i putanja", "dashicons-portfolio"],
  ];

  const LOGINS = [
    ["embedded", "Pristup je u linku", "dashicons-admin-links"],
    ["none", "Bez prijave", "dashicons-unlock"],
    ["basic", "Korisnik i lozinka", "dashicons-admin-users"],
    ["header", "Ključ u zaglavlju", "dashicons-admin-network"],
  ];

  const CERTS = [
    ["p12", ".p12 paket", "dashicons-lock"],
    ["pem", "PEM datoteke", "dashicons-media-text"],
  ];

  const CHEVRON =
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="6 9 12 15 18 9"></polyline></svg>';

  const lists = new Map();

  function settings() {
    return window.cbcWizard || {};
  }

  function field(block, name) {
    return block.querySelector('[name="credentials[custom][' + name + ']"]');
  }

  function value(block, name) {
    const input = field(block, name);

    return input ? input.value.trim() : "";
  }

  function mode(block) {
    const chosen = block.querySelector(
      'input[name="credentials[custom][mode]"]:checked',
    );

    return chosen ? chosen.value : "link";
  }

  function ftp(block) {
    return "ftp" === mode(block);
  }

  function offerPurpose(purpose) {
    return "price" === purpose || "stock" === purpose || "offers" === purpose;
  }

  function blankDraft() {
    return {
      mode: "link",
      auth: "embedded",
      host: "",
      port: "22",
      user: "",
      password: "",
      header: "",
      token: "",
      passphrase: "",
      certMode: "p12",
      hostKey: "",
      hostKeyNext: "",
      files: {},
      fileNames: {},
    };
  }

  function blankRow(purpose) {
    return {
      key: "n" + Math.random().toString(16).slice(2),
      id: "",
      origin: "",
      name: PURPOSES.find(function (item) {
        return item[0] === purpose;
      })[1],
      purpose: purpose,
      locator: "",
      format: "auto",
      profile: "",
      required: "catalog" === purpose,
      open: true,
      draft: null,
    };
  }

  function readLocal(block) {
    const rows = [blankRow("catalog")];
    const catalog = value(block, ftp(block) ? "catalog_path" : "url");
    const offers = value(block, ftp(block) ? "offers_path" : "offers_url");

    rows[0].locator = catalog;

    if (offers) {
      const extra = blankRow("price");

      extra.locator = offers;
      extra.required = false;
      rows.push(extra);
    }

    return rows;
  }

  function mainProfile(state) {
    return state.profiles.length ? state.profiles[0] : null;
  }

  function reusesMain(state, row) {
    if ("new" === row.profile) {
      return false;
    }

    const main = mainProfile(state);

    return !row.profile || !main || row.profile === main.id;
  }

  function profileOf(state, row) {
    if (!row.profile || "new" === row.profile) {
      return null;
    }

    return (
      state.profiles.find(function (profile) {
        return profile.id === row.profile;
      }) || null
    );
  }

  function rowFtp(state, row) {
    if ("new" === row.profile) {
      return row.draft && "ftp" === row.draft.mode;
    }

    const profile = profileOf(state, row);

    if (profile) {
      return "sftp" === profile.transport || "ftp" === profile.transport;
    }

    return ftp(state.block);
  }

  function writeLocal(state) {
    const block = state.block;
    const rows = state.rows;
    const catalog = rows.find(function (row) {
      return "catalog" === row.purpose;
    });
    const offer = rows.find(function (row) {
      return offerPurpose(row.purpose) && reusesMain(state, row);
    });
    const catalogInput = field(block, ftp(block) ? "catalog_path" : "url");
    const offerInput = field(block, ftp(block) ? "offers_path" : "offers_url");
    const otherCatalog = field(block, ftp(block) ? "url" : "catalog_path");
    const otherOffer = field(block, ftp(block) ? "offers_url" : "offers_path");

    if (catalogInput) {
      catalogInput.value = catalog ? catalog.locator.trim() : "";
    }

    if (offerInput) {
      offerInput.value = offer ? offer.locator.trim() : "";
    }

    if (otherCatalog) {
      otherCatalog.value = "";
    }

    if (otherOffer) {
      otherOffer.value = "";
    }
  }

  function pending(state) {
    let reusedOffer = false;

    return state.rows.filter(function (row) {
      if ("catalog" === row.purpose || row.id) {
        return false;
      }

      if (offerPurpose(row.purpose) && reusesMain(state, row) && !reusedOffer) {
        reusedOffer = true;
        return false;
      }

      return true;
    });
  }

  function notice(message) {
    const box = document.getElementById("cbc-connection-error");

    if (!box) {
      return;
    }

    const text = box.querySelector("[data-cbc-error-text]");

    if (text) {
      text.textContent = message;
    }

    box.style.display = "flex";
  }

  function hideNotice() {
    const box = document.getElementById("cbc-connection-error");

    if (box) {
      box.style.display = "none";
    }
  }

  function locatorOk(state, row) {
    const locator = row.locator.trim();

    if ("" === locator) {
      return false;
    }

    if (rowFtp(state, row)) {
      return !locator.includes(" ") && !locator.includes("..");
    }

    let url;

    try {
      url = new URL(locator);
    } catch (error) {
      return false;
    }

    if ("https:" !== url.protocol && "http:" !== url.protocol) {
      return false;
    }

    const profile = profileOf(state, row);

    if (profile && profile.host && url.hostname.toLowerCase() !== profile.host.toLowerCase()) {
      return false;
    }

    if ("new" === row.profile && row.draft) {
      const secret = "cert" === row.draft.mode || "basic" === row.draft.auth || "header" === row.draft.auth;

      if (secret && "https:" !== url.protocol) {
        return false;
      }
    }

    return true;
  }

  function draftReady(row) {
    const draft = row.draft || blankDraft();

    if ("ftp" === draft.mode) {
      return "" !== draft.host.trim() && "" !== draft.user.trim() && "" !== draft.password;
    }

    if ("cert" === draft.mode) {
      return "pem" === draft.certMode
        ? !!(draft.files.client && draft.files.key)
        : !!draft.files.p12;
    }

    if ("basic" === draft.auth) {
      return "" !== draft.user.trim() && "" !== draft.password;
    }

    if ("header" === draft.auth) {
      return "" !== draft.header.trim() && "" !== draft.token;
    }

    return true;
  }

  function post(action, fields) {
    const body = new FormData();
    const config = settings();

    body.set("action", action);
    body.set("nonce", config.nonce || "");
    Object.keys(fields).forEach(function (key) {
      if (undefined !== fields[key] && null !== fields[key]) {
        body.set(key, fields[key]);
      }
    });

    return fetch(config.ajaxUrl, {
      method: "POST",
      credentials: "same-origin",
      body: body,
    }).then(function (response) {
      return response.json();
    });
  }

  function supplierId() {
    const input = document.getElementById("cbc-custom-id");
    const posted = document.querySelector('input[name="cbc_supplier"]');

    if (input && /^c[a-f0-9]{8}$/.test(input.value)) {
      return input.value;
    }

    if (posted && /^c[a-f0-9]{8}$/.test(posted.value)) {
      return posted.value;
    }

    return "";
  }

  function profileLabel(profile) {
    const transport = "sftp" === profile.transport || "ftp" === profile.transport ? "SFTP" : "HTTPS";

    return (profile.host || "Prijava") + " · " + transport + " · " + (AUTH[profile.auth] || "Prijava");
  }

  function purposeLabel(purpose) {
    const found = PURPOSES.find(function (item) {
      return item[0] === purpose;
    });

    return found ? found[1] : purpose;
  }

  function park(state) {
    if (!state.held) {
      state.held = {
        mode: document.createDocumentFragment(),
        auth: document.createDocumentFragment(),
      };
    }

    ["mode", "auth"].forEach(function (key) {
      const slot = state.root.querySelector("[data-cbc-main-" + key + "]");

      if (!slot) {
        return;
      }

      while (slot.firstChild) {
        state.held[key].appendChild(slot.firstChild);
      }
    });
  }

  function unpark(state) {
    const modeSlot = state.root.querySelector("[data-cbc-main-mode]");
    const authSlot = state.root.querySelector("[data-cbc-main-auth]");

    if (!modeSlot || !authSlot) {
      return;
    }

    if (!state.seeded) {
      const mode = field(state.block, "mode");
      const modeRow = mode && mode.closest(".cdc-form-row");

      if (modeRow) {
        modeSlot.appendChild(modeRow);
      }

      [
        "auth",
        "user",
        "password",
        "header",
        "token",
        "cert_mode",
        "p12",
        "client_file",
        "key_file",
        "ca_file",
        "passphrase",
        "host",
        "port",
        "host_key",
        "host_key_next",
      ].forEach(function (name) {
        const input = field(state.block, name);
        const row = input && input.closest(".cdc-form-row");

        if (row) {
          authSlot.appendChild(row);
        }
      });
      state.seeded = true;
      return;
    }

    modeSlot.appendChild(state.held.mode);
    authSlot.appendChild(state.held.auth);
    state.held.mode = document.createDocumentFragment();
    state.held.auth = document.createDocumentFragment();
  }

  function render(state) {
    const list = state.root.querySelector("[data-cbc-source-list]");

    park(state);
    list.replaceChildren();
    state.rows.forEach(function (row, index) {
      list.appendChild(card(state, row, index));
    });
    unpark(state);
  }

  function card(state, row, index) {
    const article = document.createElement("article");
    const head = document.createElement("div");
    const title = document.createElement("strong");
    const body = document.createElement("div");
    const edit = document.createElement("div");
    const primary = 0 === index;

    article.className = "cdc-source" + (primary ? " is-main" : "") + (row.open ? "" : " is-collapsed");
    head.className = "cdc-source__head";
    title.textContent = primary ? "Glavni katalog" : row.name || "Izvor";
    head.appendChild(title);
    head.appendChild(
      tools(
        state,
        row,
        article,
        !primary && (!row.id || "declared" === row.origin || "" === row.origin),
      ),
    );

    body.className = "cdc-source__body";
    edit.className = "cdc-source__edit";

    if (primary) {
      const modeSlot = document.createElement("div");
      const authSlot = document.createElement("div");

      modeSlot.className = "cdc-source__slot";
      modeSlot.dataset.cbcMainMode = "";
      authSlot.className = "cdc-source__slot cdc-source__slot--auth";
      authSlot.dataset.cbcMainAuth = "";
      edit.append(addressField(state, row), formatField(row));
      body.append(modeSlot, edit, authSlot);
    } else {
      edit.append(
        labeled("Naziv", textInput(row, "name", "text"), "cdc-source__name"),
        labeled("Namjena", dropdown("purpose", PURPOSES, row.purpose), "cdc-source__purpose-field"),
        labeled("Pristupni podaci", profileDropdown(state, row), "cdc-source__access"),
      );

      if ("new" === row.profile) {
        edit.appendChild(connectionMode(state, row));
      }

      edit.append(addressField(state, row), formatField(row));

      if ("new" === row.profile) {
        edit.appendChild(loginBlock(state, row));
      }

      if (row.id && "declared" === row.origin) {
        const save = document.createElement("button");

        save.type = "button";
        save.className = "cdc-btn cdc-btn--primary cdc-btn--sm cdc-source__save";
        save.textContent = "Spremi izvor";
        save.addEventListener("click", function () {
          saveDeclared(state, row, save);
        });
        edit.appendChild(save);
      }

      body.appendChild(edit);
    }

    article.append(head, body);
    bind(state, row, edit);

    return article;
  }

  function tools(state, row, article, removable) {
    const bar = document.createElement("div");
    const toggle = document.createElement("button");

    bar.className = "cdc-source__tools";
    toggle.type = "button";
    toggle.className = "cdc-btn cdc-btn--ghost cdc-source__toggle";
    toggle.setAttribute("aria-expanded", row.open ? "true" : "false");
    toggle.setAttribute("aria-label", row.open ? "Sažmi izvor" : "Proširi izvor");
    toggle.innerHTML = '<span class="dashicons dashicons-arrow-up-alt2" aria-hidden="true"></span>';
    toggle.addEventListener("click", function () {
      row.open = !row.open;
      article.classList.toggle("is-collapsed", !row.open);
      toggle.setAttribute("aria-expanded", row.open ? "true" : "false");
      toggle.setAttribute("aria-label", row.open ? "Sažmi izvor" : "Proširi izvor");
    });
    bar.appendChild(toggle);

    if (removable) {
      const remove = document.createElement("button");

      remove.type = "button";
      remove.className = "cdc-btn cdc-btn--ghost";
      remove.innerHTML = '<span class="dashicons dashicons-trash" aria-hidden="true"></span> Ukloni';
      remove.addEventListener("click", function () {
        removeRow(state, row);
      });
      bar.appendChild(remove);
    }

    return bar;
  }

  function addressField(state, row) {
    const input = textInput(row, "locator", "text");

    input.placeholder = row.id && "" === row.locator.trim() ? "Spremljena adresa ostaje dok je ovo prazno" : "";
    input.className = "cdc-form-input";

    return labeled(rowFtp(state, row) ? "Putanja" : "Adresa", input, "cdc-source__locator");
  }

  function formatField(row) {
    return labeled("Format", dropdown("format", FORMATS, row.format || "auto"), "cdc-source__format");
  }

  function profileDropdown(state, row) {
    const options = state.profiles.map(function (profile) {
      return [profile.id, profileLabel(profile)];
    });

    if (!options.length) {
      options.push(["", "Prijava glavnog kataloga"]);
    }

    options.push(["new", "Nova prijava"]);

    return dropdown("profile", options, row.profile || (state.profiles[0] ? state.profiles[0].id : ""));
  }

  function connectionMode(state, row) {
    const draft = row.draft || blankDraft();
    const mode = choices("Način povezivanja", "mode", MODES, draft.mode, row, state);

    row.draft = draft;
    mode.classList.add("cdc-source__profile");

    return mode;
  }

  function loginBlock(state, row) {
    const draft = row.draft || blankDraft();
    const panel = document.createElement("div");
    const fields = document.createElement("div");

    row.draft = draft;
    panel.className = "cdc-source__login";
    fields.className = "cdc-source__fields";

    if ("link" === draft.mode) {
      panel.appendChild(choices("Način prijave", "auth", LOGINS, draft.auth, row, state));
    }

    if ("cert" === draft.mode) {
      panel.appendChild(choices("Certifikat", "certMode", CERTS, draft.certMode, row, state));
    }

    if ("ftp" === draft.mode) {
      fields.append(
        labeled("Korisničko ime", draftInput(draft, "user", "text"), ""),
        labeled("Lozinka", draftInput(draft, "password", "password"), ""),
        labeled("Poslužitelj", draftInput(draft, "host", "text"), ""),
        labeled("Port", draftInput(draft, "port", "text"), ""),
        labeled("Host ključ", draftInput(draft, "hostKey", "text"), ""),
        labeled("Rezervni host ključ", draftInput(draft, "hostKeyNext", "text"), ""),
      );
    } else if ("basic" === draft.auth && "link" === draft.mode) {
      fields.append(
        labeled("Korisničko ime", draftInput(draft, "user", "text"), ""),
        labeled("Lozinka", draftInput(draft, "password", "password"), ""),
      );
    } else if ("header" === draft.auth && "link" === draft.mode) {
      fields.append(
        labeled("Ime zaglavlja", draftInput(draft, "header", "text"), ""),
        labeled("Ključ", draftInput(draft, "token", "password"), ""),
      );
    } else if ("cert" === draft.mode) {
      if ("pem" === draft.certMode) {
        fields.append(
          labeled("client.pem", fileInput(draft, "client", ".pem,.crt"), "is-wide"),
          labeled("key.pem", fileInput(draft, "key", ".pem,.key"), "is-wide"),
          labeled("ca.pem", fileInput(draft, "ca", ".pem,.crt"), "is-wide"),
        );
      } else {
        fields.append(labeled("Certifikat (.p12)", fileInput(draft, "p12", ".p12,.pfx"), "is-wide"));
      }

      fields.append(labeled("Lozinka certifikata", draftInput(draft, "passphrase", "password"), "is-wide"));
    }

    if (fields.childElementCount) {
      panel.appendChild(fields);
    }

    return panel;
  }

  function choices(label, key, options, selected, row, state) {
    const wrap = document.createElement("div");
    const span = document.createElement("span");
    const group = document.createElement("div");

    wrap.className = "cdc-source__choices";
    span.className = "cdc-form-label";
    span.textContent = label;
    group.className = "cdc-choice-group cdc-supplier-grid" + ("auth" === key ? " cdc-choice-group--auth" : "");

    options.forEach(function (option) {
      const item = document.createElement("label");
      const input = document.createElement("input");
      const inner = document.createElement("div");
      const icon = document.createElement("span");
      const name = document.createElement("strong");

      item.className = "cdc-choice cdc-supplier-card" + (option[0] === selected ? " is-selected" : "");
      input.type = "radio";
      input.name = "cbc_profile_" + row.key + "_" + key;
      input.value = option[0];
      input.checked = option[0] === selected;
      input.addEventListener("change", function () {
        row.draft[key] = option[0];
        render(state);
      });
      const logo = document.createElement("div");

      inner.className = "cdc-supplier-card__inner";
      logo.className = "cdc-supplier-card__logo";
      icon.className = "dashicons " + option[option.length - 1];
      icon.setAttribute("aria-hidden", "true");
      name.className = "cdc-supplier-card__name";
      name.textContent = option[1];
      logo.appendChild(icon);
      inner.append(logo, name);

      if (option.length > 3) {
        const type = document.createElement("span");

        type.className = "cdc-supplier-card__type";
        type.textContent = option[2];
        inner.appendChild(type);
      }

      item.append(input, inner);
      group.appendChild(item);
    });

    wrap.append(span, group);

    return wrap;
  }

  function labeled(text, control, className) {
    const interactive = control.matches(
      ".cdc-dropdown, .cdc-form-input-wrap, .cdc-form-file",
    );
    const label = document.createElement(interactive ? "div" : "label");
    const span = document.createElement("span");

    span.textContent = text;
    label.className = className || "";
    label.append(span, control);

    return label;
  }

  function textInput(row, key, type) {
    const input = document.createElement("input");

    input.type = type;
    input.value = row[key] || "";
    input.dataset.field = key;
    input.className = "cdc-form-input";

    return input;
  }

  function draftInput(draft, key, type) {
    const input = document.createElement("input");

    input.type = "text" === type ? "text" : "text";
    input.className = "cdc-form-input";
    input.value = draft[key] || "";
    input.dataset.draft = key;
    input.addEventListener("input", function () {
      draft[key] = input.value;
    });

    if ("password" !== type) {
      return input;
    }

    input.type = "password";
    input.autocomplete = "new-password";

    const wrap = document.createElement("div");
    const toggle = document.createElement("button");

    wrap.className = "cdc-form-input-wrap";
    toggle.type = "button";
    toggle.className = "cdc-form-input-toggle";
    toggle.setAttribute("aria-label", "Prikaži ili sakrij");
    toggle.innerHTML = '<span class="dashicons dashicons-visibility" aria-hidden="true"></span>';
    wrap.append(input, toggle);

    return wrap;
  }

  function fileInput(draft, key, accept) {
    const wrap = document.createElement("div");
    const input = document.createElement("input");
    const button = document.createElement("label");
    const name = document.createElement("span");
    const stored = draft.fileNames[key] || "";

    wrap.className = "cdc-form-file" + (stored ? " has-file" : "");
    input.type = "file";
    input.className = "cdc-form-file-input";
    input.accept = accept;
    input.id = "cbc-profile-file-" + key + "-" + Math.random().toString(16).slice(2);
    input.addEventListener("change", function () {
      const file = input.files && input.files[0];

      draft.files[key] = file || null;
      draft.fileNames[key] = file ? file.name : "";
    });
    button.className = "cdc-form-file__btn";
    button.htmlFor = input.id;
    button.innerHTML = '<span class="dashicons dashicons-upload" aria-hidden="true"></span> Odaberi datoteku';
    name.className = "cdc-form-file__name";
    name.dataset.empty = "Nije odabrana datoteka";
    name.textContent = stored || "Nije odabrana datoteka";

    if (stored) {
      name.dataset.stored = stored;
    }

    wrap.append(input, button, name);

    return wrap;
  }

  function dropdown(fieldName, options, value) {
    const wrap = document.createElement("div");
    const hidden = document.createElement("input");
    const trigger = document.createElement("button");
    const menu = document.createElement("ul");
    const current = options.find(function (option) {
      return option[0] === value;
    }) || options[0];

    wrap.className = "cdc-dropdown";
    wrap.dataset.sourceDropdown = "";
    hidden.type = "hidden";
    hidden.dataset.field = fieldName;
    hidden.value = current ? current[0] : "";
    trigger.type = "button";
    trigger.className = "cdc-dropdown__trigger";
    trigger.setAttribute("aria-haspopup", "listbox");
    trigger.setAttribute("aria-expanded", "false");
    trigger.innerHTML = '<span class="cdc-dropdown__trigger-text">' + escapeText(current ? current[1] : "") + "</span>" + CHEVRON;
    menu.className = "cdc-dropdown__menu";
    menu.setAttribute("role", "listbox");
    options.forEach(function (option) {
      const item = document.createElement("li");

      item.className = "cdc-dropdown__option" + (option[0] === hidden.value ? " is-selected" : "");
      item.setAttribute("role", "option");
      item.dataset.value = option[0];
      item.setAttribute("aria-selected", option[0] === hidden.value ? "true" : "false");
      item.textContent = option[1];
      menu.appendChild(item);
    });
    wrap.append(hidden, trigger, menu);

    return wrap;
  }

  function escapeText(value) {
    return String(value)
      .replace(/&/g, "&amp;")
      .replace(/</g, "&lt;")
      .replace(/>/g, "&gt;");
  }

  function bind(state, row, edit) {
    edit.querySelectorAll("[data-field]").forEach(function (control) {
      control.addEventListener("input", function () {
        row[control.dataset.field] = control.value;

        if ("profile" === control.dataset.field) {
          if ("new" === row.profile && !row.draft) {
            row.draft = blankDraft();
          }

          render(state);
          return;
        }

        writeLocal(state);
        const title = edit.closest(".cdc-source").querySelector(".cdc-source__head strong");

        if (title && "name" === control.dataset.field && !edit.closest(".cdc-source").classList.contains("is-main")) {
          title.textContent = row.name || "Izvor";
        }
      });
    });
  }

  function removeRow(state, row) {
    const finish = function () {
      state.rows = state.rows.filter(function (item) {
        return item !== row;
      });
      writeLocal(state);
      render(state);
    };

    if (!row.id) {
      finish();
      return;
    }

    post("cbc_connection_source_remove", {
      cbc_supplier: supplierId(),
      source: row.id,
    }).then(function (result) {
      if (!result || !result.success) {
        notice((result && result.data && result.data.message) || "Izvor se nije uklonio.");
        return;
      }

      finish();
    });
  }

  function saveDeclared(state, row, button) {
    if (row.locator.trim() && !locatorOk(state, row)) {
      notice("Adresa izvora mora odgovarati odabranoj prijavi i njenom poslužitelju.");
      return;
    }

    if ("new" === row.profile && !draftReady(row)) {
      notice("Upiši podatke nove prijave.");
      return;
    }

    button.disabled = true;
    payload(state, row)
      .then(function (fields) {
        return post("cbc_connection_source_save", fields);
      })
      .then(function (result) {
        button.disabled = false;

        if (!result || !result.success) {
          notice((result && result.data && result.data.message) || "Izvor se nije spremio.");
          return;
        }

        rememberProfile(state, result.data && result.data.source);
        hideNotice();
        render(state);
      })
      .catch(function (error) {
        button.disabled = false;
        notice(error && error.message ? error.message : "Izvor se nije spremio.");
      });
  }

  function fileBase64(file) {
    return new Promise(function (resolve, reject) {
      if (!file) {
        resolve("");
        return;
      }

      if (file.size <= 0 || file.size > 65536) {
        reject(new Error("Datoteka certifikata nije valjana."));
        return;
      }

      const reader = new FileReader();

      reader.onload = function () {
        const text = String(reader.result || "");
        const comma = text.indexOf(",");

        resolve(comma >= 0 ? text.slice(comma + 1) : text);
      };
      reader.onerror = function () {
        reject(new Error("Certifikat se nije pročitao."));
      };
      reader.readAsDataURL(file);
    });
  }

  function profileBody(row) {
    const draft = row.draft || blankDraft();
    const body = {
      mode: draft.mode || "link",
      auth: draft.auth || "embedded",
      host: (draft.host || "").trim(),
      port: draft.port || "22",
      user: (draft.user || "").trim(),
      password: draft.password || "",
      header: (draft.header || "").trim(),
      token: draft.token || "",
      passphrase: draft.passphrase || "",
      cert_mode: draft.certMode || "p12",
      host_key: (draft.hostKey || "").trim(),
      host_key_next: (draft.hostKeyNext || "").trim(),
    };

    return Promise.all([
      fileBase64(draft.files.p12),
      fileBase64(draft.files.client),
      fileBase64(draft.files.key),
      fileBase64(draft.files.ca),
    ]).then(function (parts) {
      body.p12 = parts[0];
      body.client_file = parts[1];
      body.key_file = parts[2];
      body.ca_file = parts[3];

      return body;
    });
  }

  function payload(state, row) {
    const fields = {
      cbc_supplier: supplierId(),
      source: row.id || "",
      name: row.name,
      purpose: row.purpose,
      format: row.format || "auto",
      required: row.required ? "1" : "",
    };

    if (row.locator.trim()) {
      fields.locator = row.locator.trim();
    }

    if ("new" === row.profile) {
      return profileBody(row).then(function (profile) {
        fields.profile = JSON.stringify(profile);

        return fields;
      });
    }

    fields.profile_id = row.profile || (state.profiles[0] ? state.profiles[0].id : "");

    return Promise.resolve(fields);
  }

  function rememberProfile(state, source) {
    if (!source || !source.profile_id) {
      return;
    }

    if (
      !state.profiles.some(function (profile) {
        return profile.id === source.profile_id;
      })
    ) {
      state.profiles.push({
        id: source.profile_id,
        host: source.host || "",
        auth: source.auth || "",
        transport: source.transport || "",
      });
    }
  }

  function requiredMissing(article) {
    if (!article) {
      return false;
    }

    return Array.from(article.querySelectorAll("[data-cbc-required]")).some(function (input) {
      const holder = input.closest(".cdc-form-row");

      if (holder && holder.hidden) {
        return false;
      }

      if ("file" === input.type) {
        const picked = input.files && input.files[0];
        const wrap = input.closest(".cdc-form-file");

        return !picked && !(wrap && wrap.classList.contains("has-file"));
      }

      return "" === input.value.trim();
    });
  }

  function needsAttention(state, row, article) {
    if ("" === (row.name || "").trim() && article && !article.classList.contains("is-main")) {
      return true;
    }

    if (!locatorOk(state, row)) {
      return true;
    }

    if ("new" === row.profile && !draftReady(row)) {
      return true;
    }

    return requiredMissing(article);
  }

  function addRow(state) {
    const cards = state.root.querySelectorAll(".cdc-source");

    state.rows.forEach(function (row, index) {
      row.open = needsAttention(state, row, cards[index]);
    });

    const used = state.rows.some(function (row) {
      return offerPurpose(row.purpose);
    });
    const row = blankRow(used ? "extra" : "price");

    if (state.profiles[0]) {
      row.profile = state.profiles[0].id;
    }

    row.open = true;
    state.rows.push(row);
    render(state);
  }

  function applyRemote(state, profiles, sources) {
    state.profiles = profiles.filter(function (profile) {
      return profile && profile.id;
    });

    if (!sources.length) {
      return;
    }

    const rows = [];

    sources.forEach(function (source) {
      rows.push({
        key: source.id || "n" + rows.length,
        id: "declared" === source.origin ? source.id : "",
        origin: source.origin || "legacy",
        name: source.name || purposeLabel(source.purpose),
        purpose: source.purpose || "extra",
        locator: "",
        format: source.format || "auto",
        profile: source.profile_id || "",
        required: !!source.required,
        open: "catalog" === source.purpose,
        draft: null,
      });
    });

    const local = readLocal(state.block);
    const catalog = rows.find(function (row) {
      return "catalog" === row.purpose;
    });
    const offer = rows.find(function (row) {
      return offerPurpose(row.purpose);
    });

    if (catalog) {
      catalog.locator = local[0].locator;
      catalog.purpose = "catalog";
      catalog.open = true;
    } else if (local[0].locator) {
      rows.unshift(local[0]);
    }

    if (offer && local[1]) {
      offer.locator = local[1].locator;

      if ("offers" === offer.purpose) {
        offer.purpose = "price";
      }
    }

    state.rows = rows.length ? rows : local;
    writeLocal(state);
    render(state);
  }

  function load(state) {
    const id = supplierId();

    if (!/^c[a-f0-9]{8}$/.test(id)) {
      return;
    }

    post("cbc_connection_sources", { cbc_supplier: id }).then(function (result) {
      if (!result || !result.success) {
        return;
      }

      applyRemote(state, result.data.profiles || [], result.data.sources || []);
    });
  }

  function mount(root) {
    const block = root.closest("[data-supplier-fields]");

    if (!block || lists.has(block)) {
      return;
    }

    const state = {
      root: root,
      block: block,
      rows: readLocal(block),
      profiles: [],
      seeded: false,
      held: null,
    };

    lists.set(block, state);
    writeLocal(state);
    render(state);
    root.querySelector("[data-cbc-source-add]").addEventListener("click", function () {
      addRow(state);
    });
    block.addEventListener("change", function (event) {
      if (event.target && event.target.name === "credentials[custom][mode]") {
        const kept = state.rows.filter(function (row) {
          return row.id || "new" === row.profile;
        });

        state.rows = readLocal(block);
        kept.forEach(function (row) {
          if (
            !state.rows.some(function (item) {
              return item === row || (row.id && item.id === row.id);
            })
          ) {
            state.rows.push(row);
          }
        });
        render(state);
      }
    });
    load(state);
  }

  function activeState() {
    const block = document.querySelector('[data-supplier-fields="custom"]:not([hidden])');

    return block ? lists.get(block) : null;
  }

  function closeMenus(except) {
    document.querySelectorAll("[data-cbc-sources] .cdc-dropdown.is-open").forEach(function (dropdown) {
      if (dropdown === except) {
        return;
      }

      dropdown.classList.remove("is-open");
      const trigger = dropdown.querySelector(".cdc-dropdown__trigger");

      if (trigger) {
        trigger.setAttribute("aria-expanded", "false");
      }

      if (window.cbcDropdown) {
        window.cbcDropdown.close(dropdown);
      }
    });
  }

  document.addEventListener("click", function (event) {
    const trigger = event.target.closest("[data-source-dropdown] .cdc-dropdown__trigger");
    const option = event.target.closest("[data-source-dropdown] .cdc-dropdown__option");

    if (!trigger && !option) {
      if (!event.target.closest("[data-source-dropdown]")) {
        closeMenus(null);
      }

      return;
    }

    event.preventDefault();
    event.stopPropagation();

    if (trigger) {
      const dropdown = trigger.closest(".cdc-dropdown");
      const open = dropdown.classList.contains("is-open");

      closeMenus(dropdown);

      if (!open) {
        dropdown.classList.add("is-open");
        trigger.setAttribute("aria-expanded", "true");

        if (window.cbcDropdown) {
          window.cbcDropdown.place(dropdown);
        }
      }

      return;
    }

    const dropdown = option.closest(".cdc-dropdown");
    const hidden = dropdown.querySelector("input[type='hidden']");

    dropdown.querySelectorAll(".cdc-dropdown__option").forEach(function (item) {
      const on = item === option;

      item.classList.toggle("is-selected", on);
      item.setAttribute("aria-selected", on ? "true" : "false");
    });

    if (hidden) {
      hidden.value = option.dataset.value || "";
      hidden.dispatchEvent(new Event("input", { bubbles: true }));
    }

    const text = dropdown.querySelector(".cdc-dropdown__trigger-text");

    if (text) {
      text.textContent = option.textContent.trim();
    }

    closeMenus(null);
  });

  window.cbcSyncSources = function () {
    const state = activeState();

    if (!state) {
      return true;
    }

    const catalog = state.rows.find(function (row) {
      return "catalog" === row.purpose;
    });

    if (!catalog || !locatorOk(state, catalog)) {
      notice(ftp(state.block) ? "Upiši putanju glavnog kataloga." : "Upiši adresu glavnog kataloga.");
      return false;
    }

    const broken = state.rows.some(function (row) {
      if (row === catalog || "" === row.locator.trim()) {
        return false;
      }

      return !locatorOk(state, row) || ("new" === row.profile && !draftReady(row));
    });

    if (broken) {
      notice("Provjeri adresu i prijavu dodatnog izvora. Prijava vrijedi samo za svoj poslužitelj.");
      return false;
    }

    writeLocal(state);
    hideNotice();
    return true;
  };

  window.cbcFlushSources = function (supplier) {
    const state = activeState();

    if (!state || !/^c[a-f0-9]{8}$/.test(supplier)) {
      return Promise.resolve();
    }

    const extra = pending(state).filter(function (row) {
      return row.locator.trim() && locatorOk(state, row);
    });

    if (!extra.length) {
      return Promise.resolve();
    }

    return post("cbc_connection_sources", { cbc_supplier: supplier }).then(function (result) {
      if (!result || !result.success) {
        throw new Error((result && result.data && result.data.message) || "Izvori se nisu mogli pročitati.");
      }

      state.profiles = result.data.profiles || [];

      if (
        extra.some(function (row) {
          return "new" !== row.profile;
        }) &&
        !state.profiles.length
      ) {
        throw new Error("Prijava glavnog kataloga još nije spremna.");
      }

      return extra.reduce(function (chain, row) {
        return chain.then(function () {
          if ("new" !== row.profile && !row.profile && state.profiles[0]) {
            row.profile = state.profiles[0].id;
          }

          return payload(state, row).then(function (fields) {
            return post("cbc_connection_source_add", fields).then(function (saved) {
              if (!saved || !saved.success) {
                throw new Error((saved && saved.data && saved.data.message) || "Dodatni izvor nije spremljen.");
              }

              const source = saved.data && saved.data.source;

              row.id = source ? source.id : row.id;
              row.origin = "declared";
              row.profile = source && source.profile_id ? source.profile_id : row.profile;
              row.draft = null;
              rememberProfile(state, source);
            });
          });
        });
      }, Promise.resolve()).then(function () {
        render(state);
      });
    });
  };

  document.addEventListener("DOMContentLoaded", function () {
    document.querySelectorAll("[data-cbc-sources]").forEach(mount);
  });
})();
