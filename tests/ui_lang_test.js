/* Oberflächen-Test Sprache (Deutsch/Englisch, Server-Modus lokal): Browsersprache, Umschalter, Datumsformate,
   fehlende Übersetzungen, Fehlermeldungen vom Server und Sprache der Mails (Empfänger, sonst Auslöser).
   Voraussetzung: VACAYSYNC_DATA=.localdata php -S 127.0.0.1:8787 -t public
   Aufruf: node tests/ui_lang_test.js [Screenshot-Ordner] */
const { chromium, devices } = require("playwright");
const fs = require("fs"), path = require("path");
const BASE = process.env.BASE || "http://127.0.0.1:8787/";
const DATA = process.env.DATA || ".localdata";
const SHOTS = process.argv[2] || null;
const MAILDIR = path.join(DATA, "mail");
const tag = Math.random().toString(36).slice(2, 8);
const A_MAIL = `lang-admin-${tag}@example.org`, B_MAIL = `lang-bea-${tag}@example.org`, G_MAIL = `lang-gast-${tag}@example.org`;

let ok = 0, bad = 0;
const check = (c, label) => { if (c){ ok++; console.log("  ok  ", label); } else { bad++; console.log("  FAIL", label); } };
const mails = () => fs.existsSync(MAILDIR) ? fs.readdirSync(MAILDIR).filter(f => f.endsWith(".eml")).sort() : [];
async function mailTo(addr, before, ms = 4000){
  const end = Date.now() + ms;
  while (Date.now() < end){
    for (const f of mails().filter(f => !before.includes(f))){ const t = fs.readFileSync(path.join(MAILDIR, f), "utf8"); if (t.includes("To: " + addr)) return t; }
    await new Promise(r => setTimeout(r, 100));
  }
  return null;
}
/* Text- und HTML-Teil einer Mail (HTML ist base64) */
function mailParts(raw){
  const html = Buffer.from((raw.split("Content-Transfer-Encoding: base64")[1] || "").split("--vs-")[0].replace(/\s+/g, ""), "base64").toString("utf8");
  return {text: raw.split("Content-Transfer-Encoding: base64")[0], html};
}
function resetRate(){ require("child_process").execFileSync("python3", ["-c", `import sqlite3;c=sqlite3.connect("${DATA}/vacaysync.sqlite");c.execute("DELETE FROM rate");c.commit()`]); }
const toastText = async page => { await page.waitForSelector("#toast:not([hidden])", {timeout: 5000}).catch(() => {}); return (await page.textContent("#toast")) || ""; };
const shot = async (page, name) => { if (SHOTS) await page.screenshot({path: path.join(SHOTS, name + ".png"), fullPage: false}); };
const missing = page => page.evaluate(() => [...MISSING]);
const noHScroll = page => page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1);

(async () => {
  const browser = await chromium.launch();
  resetRate();
  const errors = [];
  const watch = p => { p.on("pageerror", e => errors.push(e.message)); return p; };

  console.log("Browser auf Englisch: Admin legt Plan an");
  const adm = watch(await (await browser.newContext({viewport: {width: 1280, height: 900}, locale: "en-US"})).newPage());
  await adm.goto(BASE); await adm.waitForSelector("#newPlanForm");
  check(await adm.evaluate(() => document.documentElement.lang) === "en", "html lang=en");
  check(/Plan vacation together/.test(await adm.textContent("h1")), "Startseite auf Englisch");
  check(await adm.title() === "VacaySync – Plan vacation together", "Titel auf Englisch");
  check(await adm.isVisible('.langbtn[data-v="en"][aria-pressed="true"]'), "Umschalter zeigt EN aktiv");
  const opts = await adm.$$eval("#np-state option", o => o.map(x => x.textContent));
  check(opts.includes("Bavaria") && opts.includes("North Rhine-Westphalia"), "Bundesländer auf Englisch");
  await adm.fill("#np-name", `Lang ${tag}`); await adm.fill("#np-admin", "Alice"); await adm.fill("#np-email", A_MAIL);
  let before = mails();
  await adm.click('#newPlanForm button[type="submit"]'); await adm.waitForSelector(".join-cta");
  const planUrl = adm.url();
  let m = await mailTo(A_MAIL, before);
  check(!!m && /Your VacaySync access/.test(mailParts(m).html) && /You saved this address/.test(m), "Mail an Admin (Browser Englisch) auf Englisch");
  check(!!m && /<html lang="en">/.test(mailParts(m).html), "HTML-Mail mit lang=en");
  check(/Your admin access/.test(await adm.textContent("#app")), "Planansicht auf Englisch");
  check(/Add dates by [A-Z][a-z]{2} \d{1,2}/.test(await adm.textContent(".hero")), "Datum im englischen Format (z. B. Dec 16)");

  console.log("Admin trägt einen Gast mit Adresse ein (Gast-Sprache unbekannt: Mail in Admin-Sprache)");
  await adm.click('[data-act="guest-add"]'); await adm.fill("#guest-name", "Gina"); await adm.fill("#guest-email", G_MAIL);
  before = mails();
  await adm.click('#guestForm button[type="submit"]');
  m = await mailTo(G_MAIL, before);
  check(!!m && /Alice added you to the vacation plan/.test(m), "Einladung an Gast auf Englisch (Sprache des Admins)");

  console.log("Browser auf Deutsch: Bea trägt sich mit Adresse ein");
  const bea = watch(await (await browser.newContext({viewport: {width: 1280, height: 900}, locale: "de-DE"})).newPage());
  await bea.goto(planUrl); await bea.waitForSelector("#joinForm");
  check(await bea.evaluate(() => document.documentElement.lang) === "de", "html lang=de");
  check(/Trag dich in die Liste ein/.test(await bea.textContent("#join-title")), "Eintragen-Pop-up auf Deutsch");
  await bea.fill("#join-name", "Bea"); await bea.selectOption("#join-state", "BY"); await bea.fill("#join-email", B_MAIL);
  before = mails();
  await bea.click('#joinForm button[type="submit"]');
  m = await mailTo(B_MAIL, before);
  check(!!m && /Dein Zugang zu VacaySync/.test(mailParts(m).html), "Mail an Bea (Browser Deutsch) auf Deutsch");
  await bea.waitForSelector("#my-state");
  check(/\d{1,2}\.\d{1,2}\./.test(await bea.textContent(".hero")), "Datum im deutschen Format (z. B. 16.12.)");

  console.log("Admin (Englisch) schickt Bea den Link neu: Mail in Beas Sprache");
  await adm.reload(); await adm.waitForSelector('[data-act="resend-link"]');
  resetRate(); before = mails();
  const beaRow = adm.locator(".people li", {hasText: "Bea"});
  await beaRow.locator('[data-act="resend-link"]').click();
  m = await mailTo(B_MAIL, before);
  check(!!m && /Alice schickt dir deinen Link zum Urlaubsplan/.test(m), "Link neu an Bea auf Deutsch (Empfängersprache)");

  console.log("Fehlermeldung vom Server in der Sprache der Anfrage");
  const err = await adm.evaluate(async () => { const r = await fetch("api.php?a=requestLogin", {method: "POST", headers: {"Content-Type": "application/json", "X-Lang": "en"}, body: JSON.stringify({email: "kaputt"})}); return (await r.json()).error; });
  check(err === "Please enter a valid email address.", "Fehlermeldung auf Englisch");
  const errDe = await adm.evaluate(async () => { const r = await fetch("api.php?a=requestLogin", {method: "POST", headers: {"Content-Type": "application/json"}, body: JSON.stringify({email: "kaputt"})}); return (await r.json()).error; });
  check(errDe === "Bitte gib eine gültige E-Mail-Adresse ein.", "Ohne X-Lang: Fehlermeldung auf Deutsch");

  console.log("Alle Ansichten ohne fehlende Übersetzung (Englisch)");
  await adm.click('[data-act="tab"][data-v="year"]'); await adm.waitForSelector(".year");
  check(/December/.test(await adm.textContent(".year")) && /Mo\s*Tu\s*We/.test(await adm.textContent(".year .mgrid")), "Kalender: englische Monats- und Wochentagsnamen");
  await adm.click('[data-act="edit-plan"]'); await adm.waitForSelector("#planForm");
  await adm.click('[data-act="edit-plan"]');
  await adm.selectOption("#act-as", {label: "Gina"});
  await adm.click('[data-act="pk-open"]'); await adm.waitForSelector(".pk");
  await adm.click('[data-act="pk-view"][data-v="strip"]'); await adm.click('[data-act="pk-close"]');
  await adm.click('[data-act="tab"][data-v="line"]');
  for (let i = 0; i < 4; i++) await adm.click('[data-act="zoom"][data-v="1"]');
  check((await missing(adm)).length === 0, "Admin-Ansichten: keine fehlenden Übersetzungen " + JSON.stringify(await missing(adm)));

  console.log("Umschalten auf Deutsch wird gemerkt");
  await adm.click('.langbtn[data-v="de"]'); await adm.waitForLoadState("load"); await adm.waitForSelector(".hero");
  check(await adm.evaluate(() => document.documentElement.lang) === "de" && /Einstellungen/.test(await adm.textContent(".hero")), "Nach Umschalten: Deutsch");
  await adm.reload(); await adm.waitForSelector(".hero");
  check(await adm.evaluate(() => document.documentElement.lang) === "de", "Wahl bleibt nach Neuladen");
  await adm.click('.langbtn[data-v="en"]'); await adm.waitForLoadState("load"); await adm.waitForSelector(".hero");
  check(await adm.evaluate(() => document.documentElement.lang) === "en", "Zurück auf Englisch");

  console.log("Handy, Englisch: Demo und Zeitraum-Auswahl");
  const ph = watch(await (await browser.newContext({...devices["iPhone 13"], locale: "en-GB"})).newPage());
  await ph.goto(BASE + "#demo"); await ph.waitForSelector(".demobar");
  check(/Remote team summer/.test(await ph.textContent("h1")), "Demo auf Englisch");
  check(await noHScroll(ph), "Handy: kein seitliches Scrollen");
  await ph.click('[data-act="pk-open"]'); await ph.waitForSelector(".pk");
  for (const v of ["week", "multi", "month"]) await ph.click(`[data-act="pk-view"][data-v="${v}"]`);
  await ph.click('[data-act="pk-close"]');
  check((await missing(ph)).length === 0, "Handy-Demo: keine fehlenden Übersetzungen " + JSON.stringify(await missing(ph)));

  console.log("Andere Browsersprache (Französisch): Englisch");
  const fr = watch(await (await browser.newContext({locale: "fr-FR"})).newPage());
  await fr.goto(BASE); await fr.waitForSelector("#newPlanForm");
  check(await fr.evaluate(() => document.documentElement.lang) === "en", "fr-FR bekommt Englisch");

  check(errors.length === 0, "Keine Skriptfehler " + JSON.stringify(errors));
  await browser.close(); console.log(`\n${ok} ok, ${bad} fehlgeschlagen`); process.exit(bad ? 1 : 0);
})();
