/* Oberflächen-Test für den Zugang per E-Mail (Server-Modus, lokal).
   Voraussetzung: VACAYSYNC_DATA=.localdata php -S 127.0.0.1:8787 -t public
   Aufruf: node tests/ui_email_test.js [Screenshot-Ordner] */
const { chromium, devices } = require("playwright");
const fs = require("fs"), path = require("path");
const BASE = process.env.BASE || "http://127.0.0.1:8787/";
const DATA = process.env.DATA || ".localdata";
const SHOTS = process.argv[2] || null;
const MAILDIR = path.join(DATA, "mail");
const tag = Math.random().toString(36).slice(2, 8);
const A_MAIL = `ui-admin-${tag}@example.org`, B_MAIL = `ui-bea-${tag}@example.org`;

let ok = 0, bad = 0;
const check = (c, label) => { if (c){ ok++; console.log("  ok  ", label); } else { bad++; console.log("  FAIL", label); } };
const mails = () => fs.existsSync(MAILDIR) ? fs.readdirSync(MAILDIR).filter(f => f.endsWith(".eml")).sort() : [];
async function mailTo(addr, before, ms = 3000){
  const end = Date.now() + ms;
  while (Date.now() < end){
    for (const f of mails().filter(f => !before.includes(f))){ const t = fs.readFileSync(path.join(MAILDIR, f), "utf8"); if (t.includes("To: " + addr)) return t; }
    await new Promise(r => setTimeout(r, 100));
  }
  return null;
}
const loginLink = t => (t?.match(/http:\/\/\S+#login-[a-f0-9]{64}/) || [])[0];
/* Rate-Tabelle leeren: alle Tests laufen von derselben IP */
function resetRate(){ require("child_process").execFileSync("python3", ["-c", `import sqlite3;c=sqlite3.connect("${DATA}/vacaysync.sqlite");c.execute("DELETE FROM rate");c.commit()`]); }
const toastText = async page => { await page.waitForSelector("#toast:not([hidden])", {timeout: 5000}).catch(() => {}); return (await page.textContent("#toast")) || ""; };
const shot = async (page, name) => { if (SHOTS) await page.screenshot({path: path.join(SHOTS, name + ".png"), fullPage: true}); };
const noHScroll = page => page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1);

(async () => {
  const browser = await chromium.launch();
  resetRate();

  console.log("Admin legt Plan mit E-Mail an");
  const admCtx = await browser.newContext({viewport: {width: 1280, height: 900}, locale: "de-DE"});
  const adm = await admCtx.newPage();
  await adm.goto(BASE); await adm.waitForSelector("#newPlanForm");
  check(await adm.isVisible("#np-email"), "Neuer Plan: E-Mail-Feld sichtbar");
  check(await adm.isVisible(".req-card summary"), "Startseite: „Link per E-Mail neu anfordern“ sichtbar");
  /* halb getippte Adresse unter „Link neu anfordern“ (wieder zugeklappt) darf „Plan erstellen“ nicht blockieren */
  await adm.click(".req-card summary"); await adm.fill("#req-email", "anna.admin"); await adm.click(".req-card summary");
  await adm.fill("#np-name", `UI-Plan ${tag}`); await adm.fill("#np-admin", "Anna Admin"); await adm.fill("#np-email", A_MAIL);
  let before = mails();
  await adm.click('#newPlanForm button[type="submit"]');
  check(await adm.waitForSelector(".join-cta", {timeout: 5000}).then(() => true, () => false), "Halb getippte Adresse unter „Link neu anfordern“ blockiert „Plan erstellen“ nicht");
  check(!(await adm.isVisible("#joinForm")), "Admin: Eintragen-Pop-up geht nicht von selbst auf");
  const planUrl = adm.url();
  let m = await mailTo(A_MAIL, before); check(!!m && m.includes(`UI-Plan ${tag}`), "Mail an den Admin mit Planname");
  await adm.waitForSelector("text=Dein Admin-Zugang");
  await adm.click('details[data-open="access"] summary');
  await adm.waitForSelector("text=Deine E-Mail:");
  check(true, "Admin ohne Eintrag sieht „Dein Admin-Zugang“ mit „E-Mail hinterlegt“");
  check(!(await adm.isVisible("#joinForm #req-email")), "Admin sieht in der Eintragen-Karte kein „neu anfordern“");
  await shot(adm, "1-admin-plan");

  console.log("Bea trägt sich selbst ein");
  const beaCtx = await browser.newContext({viewport: {width: 1280, height: 900}, locale: "de-DE"});
  const bea = await beaCtx.newPage();
  await bea.goto(planUrl); await bea.waitForSelector("#joinForm");
  check(await bea.isVisible(".join-pk #join-email"), "Plan-Link öffnet das Eintragen als Pop-up, mit E-Mail-Feld");
  check(/Erstellt von Anna Admin/.test(await bea.textContent(".hero")), "Hero zeigt „Erstellt von Anna Admin“");
  await bea.fill("#join-name", "Bea UI"); await bea.selectOption("#join-state", "HE"); await bea.fill("#join-email", B_MAIL);
  await shot(bea, "2-join-form");
  before = mails();
  await bea.click('#joinForm button[type="submit"]');
  const t1 = await toastText(bea);
  m = await mailTo(B_MAIL, before);
  check(/per E-Mail unterwegs/.test(t1) || !!m, `Toast nach dem Eintragen („${t1.trim().slice(0, 60)}…“)`);
  check(!!loginLink(m), "Mail an Bea enthält den Anmeldelink");
  await bea.waitForSelector("text=Meine Wünsche");
  await bea.click('details[data-open="account"] summary');
  check(await bea.isVisible("text=Deine E-Mail:"), "„Konto & Daten“: E-Mail hinterlegt");
  /* einen Urlaubstag eintragen, um ihn später wiederzuerkennen */
  await bea.click("text=Zeitraum per Datum eingeben");
  const y = await bea.getAttribute("#ar-from", "min").then(v => v.slice(0, 4));
  await bea.fill("#ar-from", `${y}-07-06`); await bea.fill("#ar-to", `${y}-07-10`);
  await bea.click('#addRangeForm button[type="submit"]');
  await bea.waitForSelector(".ranges .range");
  await bea.waitForTimeout(800);

  console.log("Bea löscht ihre Browserdaten und fordert den Link neu an");
  await bea.evaluate(() => localStorage.clear());
  await bea.goto(planUrl); await bea.reload(); await bea.waitForSelector("#joinForm");
  check(await bea.isVisible(".join-pk summary:has-text('Link per E-Mail neu anfordern')"), "Plan-Seite nach dem Löschen: „neu anfordern“ sichtbar");
  await bea.click(".join-pk summary:has-text('Link per E-Mail neu anfordern')");
  resetRate(); before = mails();
  await bea.fill("#req-email", B_MAIL.toUpperCase()); await bea.click('[data-act="req-send"]');
  await bea.waitForSelector("#reqForm [role=status]");
  check((await bea.textContent("#reqForm [role=status]")).includes("Wenn die Adresse bei VacaySync hinterlegt ist"), "Gleiche Bestätigung wie immer");
  await shot(bea, "3-request-sent");
  m = await mailTo(B_MAIL, before); const link = loginLink(m); check(!!link, "Neue Mail mit Anmeldelink");
  await bea.goto(link); await bea.waitForLoadState("load");
  const t2 = await toastText(bea);
  check(/Willkommen zurück, Bea UI/.test(t2), `Begrüßung nach dem Einlösen („${t2.trim()}“)`);
  await bea.waitForSelector(".ranges .range");
  check((await bea.textContent(".ranges .range")).includes("6.7. – 10.7.") && !(await bea.isVisible("#joinForm")), "Derselbe Eintrag mit dem Zeitraum 6.7.–10.7., keine Eintragen-Karte");
  check(!(await bea.url()).includes("login-"), "Token steht danach nicht mehr in der Adresszeile");
  await shot(bea, "4-bea-back");
  await bea.goto(link); await bea.waitForLoadState("load");
  const t3 = await toastText(bea);
  check(/abgelaufen oder wurde schon benutzt/.test(t3), "Zweites Öffnen: Link verbraucht");

  console.log("Admin verliert seinen Zugang und holt ihn zurück");
  const adm2Ctx = await browser.newContext({viewport: {width: 1280, height: 900}, locale: "de-DE"});
  const adm2 = await adm2Ctx.newPage();
  await adm2.goto(BASE); await adm2.waitForSelector(".req-card");
  check(!(await adm2.isVisible(`text=UI-Plan ${tag}`)), "Neuer Browser kennt den Plan nicht");
  await adm2.click(".req-card summary");
  resetRate(); before = mails();
  await adm2.fill("#req-email", A_MAIL); await adm2.click('[data-act="req-send"]');
  await adm2.waitForSelector("#reqForm [role=status]");
  m = await mailTo(A_MAIL, before); check(!!loginLink(m), "Mail an den Admin");
  await adm2.goto(loginLink(m)); await adm2.waitForLoadState("load");
  await adm2.waitForSelector("button[data-act=edit-plan]", {timeout: 8000}).catch(() => {});
  check(adm2.url().includes("#p-") && await adm2.isVisible("button[data-act=edit-plan]"), "Admin landet in seinem Plan und hat wieder „Einstellungen“");
  check(await adm2.isVisible("text=Personen in der Liste"), "Admin sieht wieder die persönlichen Links");
  await shot(adm2, "5-admin-back");

  console.log("Fremder Link in einem Browser, der schon jemand anderes ist");
  resetRate(); before = mails();
  await adm2.evaluate(async email => { await fetch("api.php?a=requestLogin", {method: "POST", headers: {"Content-Type": "application/json"}, body: JSON.stringify({email})}); }, B_MAIL);
  m = await mailTo(B_MAIL, before);
  const idBefore = await adm2.evaluate(() => JSON.parse(localStorage.getItem("vacaysync-id")).uid);
  let dialogMsg = null; adm2.once("dialog", d => { dialogMsg = d.message(); d.dismiss(); });
  await adm2.goto(loginLink(m)); await adm2.waitForTimeout(1500);
  check(dialogMsg && dialogMsg.includes("Bea UI"), "Rückfrage vor dem Wechsel");
  check(await adm2.evaluate(() => JSON.parse(localStorage.getItem("vacaysync-id")).uid) === idBefore && /Nichts geändert/.test(await toastText(adm2)), "Abgelehnt: bleibt der Admin");
  await adm2.goto(planUrl); await adm2.waitForSelector("button[data-act=edit-plan]");
  check(true, "… und verwaltet den Plan weiter");

  console.log("Handy-Breite");
  const phoneCtx = await browser.newContext({...devices["iPhone 13"], locale: "de-DE"});
  const ph = await phoneCtx.newPage();
  await ph.goto(BASE); await ph.waitForSelector(".req-card");
  await ph.click(".req-card summary"); await ph.waitForSelector("#req-email");
  check(await noHScroll(ph), "Startseite ohne waagerechtes Scrollen");
  await shot(ph, "6-phone-home");
  await ph.goto(planUrl); await ph.waitForSelector("#joinForm");
  await ph.click(".join-pk summary:has-text('Link per E-Mail neu anfordern')");
  check(await noHScroll(ph), "Plan-Seite (Eintragen) ohne waagerechtes Scrollen");
  await shot(ph, "7-phone-join");
  check((await ph.textContent(".join-pk")).includes("Sie hat deinen persönlichen Link"), "Pop-up sagt: Ohne E-Mail schickt dir der Admin den Link");
  await ph.fill("#join-name", "Handy"); await ph.click('#joinForm button[type="submit"]');
  await ph.waitForSelector("text=Meine Wünsche");
  check(!(await ph.isVisible("#joinForm")), "Ohne E-Mail lässt sich jemand selbst eintragen (E-Mail ist optional)");
  await ph.click('details[data-open="access"] summary'); await ph.fill("#em-email", `ui-handy-${tag}@example.org`); resetRate(); await ph.click('#emailForm button[type="submit"]');
  await ph.waitForSelector(".mail-addr", {state: "attached"});
  check(!(await ph.isVisible("#emailForm")), "Nach dem Hinterlegen: Adresse nicht mehr offen in „Meine Wünsche“");
  await ph.click('details[data-open="account"] summary');
  check(await ph.isVisible('details[data-open="account"] .mail-addr') && await noHScroll(ph), "„Konto & Daten“ zeigt die eigene Adresse, ohne waagerechtes Scrollen");
  await ph.click('[data-act="email-edit"]'); await ph.fill("#em-email", `ui-handy2-${tag}@example.org`); await ph.click('#emailForm button[type="submit"]');
  await ph.waitForSelector(`.mail-addr:has-text("ui-handy2-${tag}")`);
  check(true, "Eigene Adresse unter „Konto & Daten“ geändert");
  await ph.locator('details[data-open="account"]').scrollIntoViewIfNeeded();
  if (SHOTS) await ph.locator('details[data-open="account"]').screenshot({path: path.join(SHOTS, "8-phone-account.png")});
  check(await ph.isVisible('[data-act="email-remove"]'), "Entfernen geht auch, wenn man in einer fremden Liste ist");
  await ph.click('[data-act="email-remove"]');
  await ph.waitForSelector("#emailForm");
  check(/Adresse entfernt/.test(await toastText(ph)), "Adresse entfernt, Hinweis erscheint");
  await ph.reload(); await ph.waitForSelector("text=Meine Wünsche"); await ph.waitForTimeout(800);
  check(await ph.isVisible("#emailForm") && !(await ph.$(".mail-addr")), "Nach dem Neuladen: keine Adresse mehr, Formular zum Hinterlegen da");

  await browser.close();
  console.log(`\n${ok} ok, ${bad} fehlgeschlagen`);
  process.exit(bad ? 1 : 0);
})().catch(e => { console.error(e); process.exit(1); });
