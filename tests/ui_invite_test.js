/* Oberflächen-Test für Einladen per E-Mail und „Das bin ich“ (Server-Modus, lokal).
   Voraussetzung: VACAYSYNC_DATA=.localdata php -S 127.0.0.1:8787 -t public
   Aufruf: node tests/ui_invite_test.js [Screenshot-Ordner] */
const { chromium, devices } = require("playwright");
const fs = require("fs"), path = require("path");
const BASE = process.env.BASE || "http://127.0.0.1:8787/";
const DATA = process.env.DATA || ".localdata";
const SHOTS = process.argv[2] || null;
const MAILDIR = path.join(DATA, "mail");
const tag = Math.random().toString(36).slice(2, 8);
const T_MAIL = `ui-tim-${tag}@example.org`, U_MAIL = `ui-uli-${tag}@example.org`;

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
const personLink = t => (t?.match(/http:\/\/\S+#link-[a-z0-9]{4,40}\.[a-f0-9]{48}/) || [])[0];
function resetRate(){ require("child_process").execFileSync("python3", ["-c", `import sqlite3;c=sqlite3.connect("${DATA}/vacaysync.sqlite");c.execute("DELETE FROM rate");c.commit()`]); }
const toastText = async page => { await page.waitForSelector("#toast:not([hidden])", {timeout: 5000}).catch(() => {}); return (await page.textContent("#toast")) || ""; };
const shot = async (page, name) => { if (SHOTS) await page.screenshot({path: path.join(SHOTS, name + ".png"), fullPage: true}); };
const noHScroll = page => page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1);

(async () => {
  const browser = await chromium.launch();
  resetRate();

  console.log("Admin legt Plan an und trägt Tim mit Adresse ein");
  const adm = await (await browser.newContext({viewport: {width: 1280, height: 900}, locale: "de-DE"})).newPage();
  await adm.goto(BASE); await adm.waitForSelector("#newPlanForm");
  await adm.fill("#np-name", `Einladung ${tag}`); await adm.fill("#np-admin", "Anna Admin");
  await adm.click('#newPlanForm button[type="submit"]');
  await adm.waitForTimeout(400);
  check(await adm.isVisible("#newPlanForm"), "Ohne E-Mail legt auch der Admin keinen Plan an");
  await adm.fill("#np-email", `ui-anna-${tag}@example.org`);
  await adm.click('#newPlanForm button[type="submit"]');
  await adm.waitForSelector(".join-cta");
  await adm.click('[data-act="join-open"]'); await adm.waitForSelector("#joinForm");
  await adm.fill("#join-name", "Anna Admin"); await adm.click('#joinForm button[type="submit"]');
  await adm.waitForSelector("text=Meine Wünsche");
  const planUrl = adm.url();
  await adm.click('[data-act="guest-add"]');
  check(await adm.isVisible("#guest-email"), "„Jemanden eintragen“ hat ein E-Mail-Feld");
  await adm.fill("#guest-name", "Tim"); await adm.fill("#guest-email", T_MAIL);
  await shot(adm, "1-guest-form");
  let before = mails();
  await adm.click('#guestForm button[type="submit"]');
  let m = await mailTo(T_MAIL, before);
  check(!!m && m.includes("Anna Admin hat dich") && !!personLink(m), "Tim bekommt die Einladung mit persönlichem Link");
  const t1 = await toastText(adm);
  check(/Einladung an Tim/.test(t1), `Toast beim Admin („${t1.trim().slice(0, 50)}…“)`);
  await adm.waitForSelector("text=per E-Mail eingeladen");
  check(true, "Persönliche Links: Tim als eingeladen markiert");

  console.log("Admin lädt Uli nachträglich ein");
  await adm.click('[data-act="guest-add"]');
  await adm.fill("#guest-name", "Uli"); await adm.click('#guestForm button[type="submit"]');
  await adm.waitForSelector("li:has-text('Uli') [data-act=invite-open]");
  await adm.click("li:has-text('Uli') [data-act=invite-open]");
  await adm.fill("#invite-email", U_MAIL);
  await shot(adm, "2-invite-row");
  resetRate(); before = mails();
  await adm.press("#invite-email", "Enter");
  m = await mailTo(U_MAIL, before);
  check(!!personLink(m), "Uli bekommt die Einladung (Enter im Feld)");
  await adm.waitForSelector("li:has-text('Uli') >> text=per E-Mail eingeladen");
  check(!(await adm.isVisible("#invite-email")), "Eingabezeile wieder zu");
  check(await adm.isVisible("li:has-text('Uli') [data-act=invite-open]:has-text('Adresse ändern')"), "Admin kann Ulis Adresse ändern");
  await adm.click("li:has-text('Uli') [data-act=invite-remove]");
  await adm.waitForSelector("li:has-text('Uli') [data-act=invite-open]:has-text('Per Mail einladen')");
  check(!(await adm.isVisible("li:has-text('Uli') >> text=per E-Mail eingeladen")) && !(await adm.isVisible("li:has-text('Uli') [data-act=invite-remove]")), "Admin entfernt Ulis Adresse");
  await adm.reload(); await adm.waitForSelector("li:has-text('Uli') [data-act=invite-open]");
  check(!(await adm.isVisible("li:has-text('Uli') >> text=per E-Mail eingeladen")), "Nach dem Neuladen: Uli ohne Adresse");
  await adm.click("li:has-text('Uli') [data-act=invite-open]"); await adm.fill("#invite-email", U_MAIL);
  resetRate(); before = mails(); await adm.press("#invite-email", "Enter");
  check(!!personLink(await mailTo(U_MAIL, before)), "Uli wieder eingeladen");
  await adm.waitForSelector("li:has-text('Uli') >> text=per E-Mail eingeladen");

  console.log("Admin schickt Tims Link per Knopfdruck neu");
  resetRate(); before = mails();
  await adm.click("li:has-text('Tim') [data-act=resend-link]");
  m = await mailTo(T_MAIL, before);
  check(!!m && m.includes("noch einmal") && !!personLink(m), "Tim bekommt seinen Link noch einmal");
  check(/Link an Tim ist per Mail unterwegs/.test(await toastText(adm)), "Toast beim Admin");

  console.log("Tim kommt über den Plan-Link und wählt „Das bin ich“");
  const tim = await (await browser.newContext({viewport: {width: 1280, height: 900}, locale: "de-DE"})).newPage();
  await tim.goto(planUrl); await tim.waitForSelector("#joinForm");
  check(await tim.getAttribute("#join-email", "required") === null, "Selbst eintragen: E-Mail ist optional");
  check(await tim.isVisible("#claim-guest") && await tim.isVisible("#claim-email"), "Eintragen-Karte zeigt „Das bin ich“");
  const opts = await tim.$$eval("#claim-guest option", o => o.map(x => x.textContent));
  check(opts.join() === "Tim,Uli", `Auswahl zeigt die eingeladenen Personen (${opts.join(", ")})`);
  resetRate(); before = mails();
  await tim.fill("#claim-email", `falsch-${tag}@example.org`); await tim.click('[data-act="claim-send"]');
  await tim.waitForSelector(".claim [role=status]");
  const msg = await tim.textContent(".claim [role=status]");
  check(msg.includes("Wenn die Adresse zu diesem Eintrag passt") && !(await mailTo(`falsch-${tag}@example.org`, before, 1000)), "Falsche Adresse: neutrale Meldung, keine Mail");
  await tim.fill("#claim-email", T_MAIL); await tim.click('[data-act="claim-send"]');
  m = await mailTo(T_MAIL, before);
  check(!!m && m.includes("Das bin ich") && !!personLink(m), "Richtige Adresse: Mail mit persönlichem Link");
  await shot(tim, "3-claim-sent");
  await tim.goto(personLink(m)); await tim.waitForLoadState("load");
  const t2 = await toastText(tim);
  check(/Hallo Tim/.test(t2), `Tim ist angemeldet („${t2.trim().slice(0, 50)}…“)`);
  await tim.waitForSelector("text=Meine Wünsche");
  check(!(await tim.isVisible("#joinForm")), "Keine Eintragen-Karte mehr");
  await tim.click('details[data-open="account"] summary');
  check(await tim.isVisible("text=Deine E-Mail:"), "Einladungs-Adresse ist jetzt Tims eigene");

  console.log("Tim trägt seine Familie ein");
  await tim.click('[data-act="guest-add"]');
  check(!(await tim.isVisible("#guest-email")), "Mitglied: kein Einladen per E-Mail");
  await tim.fill("#guest-name", "Tims Kind"); await tim.click('#guestForm button[type="submit"]');
  await tim.waitForSelector("text=Wünsche von Tims Kind");
  const acts = await tim.$$eval("#act-as option", o => o.map(x => x.textContent));
  check(acts.join() === "Mich,Tims Kind", `Tim wählt, wessen Kalender er bearbeitet (${acts.join(", ")})`);
  await tim.waitForTimeout(800);
  const tim2 = await (await browser.newContext({viewport: {width: 1280, height: 900}, locale: "de-DE"})).newPage();
  resetRate(); before = mails();
  await tim2.goto(BASE); await tim2.click(".req-card summary"); await tim2.fill("#req-email", T_MAIL); await tim2.click('[data-act="req-send"]');
  m = await mailTo(T_MAIL, before);
  await tim2.goto(m.match(/http:\/\/\S+#login-[a-f0-9]{64}/)[0]); await tim2.waitForLoadState("load");
  await tim2.waitForSelector("#act-as");
  check((await tim2.$$eval("#act-as option", o => o.map(x => x.textContent))).includes("Tims Kind"), "Neues Gerät per E-Mail: Tims Kind ist wieder dabei");

  console.log("Tim entfernt seine Adresse: seine Familie bleibt bearbeitbar");
  await tim.selectOption("#act-as", {label: "Mich"}); await tim.waitForSelector('details[data-open="account"]');
  if (!(await tim.isVisible('[data-act="email-remove"]'))) await tim.click('details[data-open="account"] summary');
  await tim.click('[data-act="email-remove"]'); await tim.waitForSelector("#emailForm");
  await tim.waitForTimeout(800);
  check(await tim.isVisible("#act-as") && (await tim.$$eval("#act-as option", o => o.map(x => x.textContent))).includes("Tims Kind"), "Ohne Adresse: Tim wählt Tims Kind weiter aus");
  check(!(await tim.isVisible('[data-act="guest-add"]')), "… neue Personen eintragen geht aber nur mit Adresse");
  await tim.selectOption("#act-as", {label: "Tims Kind"});
  check(await tim.waitForSelector("text=Wünsche von Tims Kind", {timeout: 3000}).then(() => true, () => false), "… und bearbeitet die Tage von Tims Kind");

  console.log("Handy-Breite");
  const ph = await (await browser.newContext({...devices["iPhone 13"], locale: "de-DE"})).newPage();
  await ph.goto(planUrl); await ph.waitForSelector("#claim-email");
  check(await noHScroll(ph), "„Das bin ich“ ohne waagerechtes Scrollen");
  /* Tastatur/Autofill-Leiste ändern auf dem Handy die Höhe: Das Feld darf dabei nicht neu gezeichnet werden (sonst blinkt es) */
  await ph.focus("#join-name"); await ph.evaluate(() => { window.__n = document.querySelector("#join-name"); });
  const vp = ph.viewportSize();
  for (const h of [vp.height - 300, vp.height - 250, vp.height - 300, vp.height]) { await ph.setViewportSize({width: vp.width, height: h}); await ph.waitForTimeout(250); }
  check(await ph.evaluate(() => document.querySelector("#join-name") === window.__n && document.activeElement === window.__n), "Höhe ändert sich beim Tippen: Feld bleibt dasselbe und aktiv (kein Blinken)");
  await shot(ph, "4-phone-claim");

  await browser.close();
  console.log(`\n${ok} ok, ${bad} fehlgeschlagen`);
  process.exit(bad ? 1 : 0);
})().catch(e => { console.error(e); process.exit(1); });
