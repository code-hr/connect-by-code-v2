/**
 * R04g, wizard.js without a browser: the wizard (first connection, opened at the catalog) the sandbox rendered (items.php js-prep) runs in
 * jsdom with the plugin's wizard.js; the AJAX answers are the sandbox's own (loading, then done). While
 * item detail fields are learned the status says so; a mapping the merchant chose meanwhile (unsaved)
 * stays when the new fields arrive; the status goes away; nothing but cbc_catalog is asked.
 *
 * node items-js.cjs DIR PLUGIN JSDOM_DIR
 */
"use strict";

const fs = require("fs");
const path = require("path");
const [dir, plugin, jsdomDir] = process.argv.slice(2);
const { JSDOM } = require(path.join(jsdomDir, "node_modules", "jsdom"));

let ok = 0;
let fail = 0;
function check(pass, label, detail) {
  if (pass) {
    ok++;
    console.log("OK    " + label);
  } else {
    fail++;
    console.log("FAIL  " + label + (detail ? ": " + detail : ""));
  }
}

const page = fs.readFileSync(path.join(dir, "page.html"), "utf8");
const data = JSON.parse(fs.readFileSync(path.join(dir, "data.json"), "utf8"));
const loading = fs.readFileSync(path.join(dir, "loading.json"), "utf8");
const done = fs.readFileSync(path.join(dir, "done.json"), "utf8");

const dom = new JSDOM("<!DOCTYPE html><html><body>" + page + "</body></html>", {
  runScripts: "outside-only",
  url: "https://cbc-sandbox.invalid/wp-admin/admin.php?page=connect-by-code-add-supplier&supplier=microline",
  pretendToBeVisual: true,
});
const win = dom.window;
const asked = [];
let catalogCalls = 0;
// Two answers while the fields are learned, then the finished one.
const answers = [loading, loading];

win.cbcWizard = data;
win.HTMLElement.prototype.scrollIntoView = function () {};
win.HTMLDialogElement && (win.HTMLDialogElement.prototype.showModal = function () { this.open = true; });
const realTimeout = win.setTimeout.bind(win);
win.setTimeout = function (fn, ms) {
  return realTimeout(fn, Math.min(ms || 0, 30));
};
win.fetch = function (url, options) {
  const action = options && options.body && options.body.get ? String(options.body.get("action")) : "";
  asked.push(action);
  let body = '{"success":true,"data":{}}';

  if ("cbc_catalog" === action) {
    catalogCalls++;
    body = answers.length ? answers.shift() : done;
  }

  return Promise.resolve({ json: () => Promise.resolve(JSON.parse(body)) });
};

win.eval(fs.readFileSync(path.join(plugin, "assets", "js", "wizard.js"), "utf8"));

const wait = (ms) => new Promise((r) => setTimeout(r, ms));
async function until(test, limit) {
  const end = Date.now() + (limit || 5000);
  while (Date.now() < end) {
    if (test()) {
      return true;
    }
    await wait(10);
  }
  return false;
}

const doc = win.document;
const status = () => doc.getElementById("cbc-field-status");
const statusText = () => (status() ? status().textContent.trim() : "");
const shown = () => !!status() && "none" !== status().style.display;
const groupCount = (name) => {
  for (const row of doc.querySelectorAll("tr.cdc-field-group")) {
    if (row.querySelector(".cdc-field-group__name").textContent.trim() === name) {
      return parseInt(row.querySelector(".cdc-field-group__count").textContent.replace(/\D/g, ""), 10);
    }
  }
  return 0;
};

(async function () {
  const loadingData = JSON.parse(loading).data;
  const detailsName = (loadingData.sources || []).filter((s) => "detalji" === s.id).map((s) => s.name)[0] || "Detalji artikla";

  await until(() => doc.querySelectorAll("#cbc-field-rows tr[data-field-key]").length > 0 || doc.querySelectorAll("tr.cdc-field-group").length > 0);
  await until(() => shown());
  check(shown() && statusText() === data.texts.itemFieldsLoading, "status: „" + data.texts.itemFieldsLoading + "” dok se polja detalja otkrivaju", statusText());
  check(groupCount(detailsName) <= 1, "prije otkrivanja: Detalji artikla bez polja odgovora", String(groupCount(detailsName)));

  // The merchant maps a catalog field meanwhile (not saved): open its picker, take the first free destination.
  const row = Array.from(doc.querySelectorAll("#cbc-field-rows tr[data-field-key]")).find(
    (tr) => !tr.classList.contains("is-locked") && tr.querySelector(".cdc-dropdown__trigger.is-empty"),
  );
  let chosen = "";
  let key = "";

  if (row) {
    key = row.dataset.fieldKey;
    row.querySelector(".cdc-dropdown__trigger").dispatchEvent(new win.MouseEvent("click", { bubbles: true }));
    const option = Array.from(row.querySelectorAll(".cdc-dropdown__option")).find(
      (li) => li.dataset.value && !li.classList.contains("is-header") && !li.classList.contains("is-taken"),
    );

    if (option) {
      option.dispatchEvent(new win.MouseEvent("click", { bubbles: true }));
      const again = doc.querySelector('#cbc-field-rows tr[data-field-key="' + key + '"] .cdc-dropdown__trigger-text');
      chosen = again ? again.textContent.trim() : "";
    }
  }
  check("" !== chosen, "mapiranje: korisnik odabire odredište tijekom učitavanja", key);

  await until(() => !shown() && groupCount(detailsName) >= 10, 8000);
  check(!shown(), "status nestaje kad su polja otkrivena", statusText());
  check(groupCount(detailsName) >= 10, "polja Detalja artikla stižu bez ponovnog otvaranja (" + groupCount(detailsName) + ")");

  const after = doc.querySelector('#cbc-field-rows tr[data-field-key="' + key + '"] .cdc-dropdown__trigger-text');
  check(!!after && after.textContent.trim() === chosen, "mapiranje: nespremljeni odabir ostaje nakon osvježavanja polja", after ? after.textContent.trim() : "redak nije vidljiv");

  const calls = catalogCalls;
  await wait(300);
  check(catalogCalls === calls && catalogCalls === 3, "nakon otkrivanja nema daljnjih upita (cbc_catalog " + catalogCalls + "×)");
  check(asked.every((a) => "cbc_catalog" === a), "samo lokalni upiti stranice (cbc_catalog), bez drugih radnji", asked.join(","));

  console.log("SUMMARY ok=" + ok + " fail=" + fail);
  win.close();
  process.exit(0);
})().catch(function (error) {
  console.log("FAIL  " + error.stack);
  process.exit(1);
});
