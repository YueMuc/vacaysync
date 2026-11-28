/* Oberflächen-Test: Demo „Remote-Team Sommer“ – Karte hervorgehoben, Logo-Klick und Zurück führen zur Startseite,
   Vorwärts öffnet die Demo wieder.
   Voraussetzung: VACAYSYNC_DATA=.localdata php -S 127.0.0.1:8787 -t public
   Aufruf: node tests/ui_demo_test.js */
const { chromium } = require("playwright");
const BASE = process.env.BASE || "http://127.0.0.1:8787/";
let ok = 0, bad = 0;
const check = (c, m) => { console.log((c ? "  ok   " : "  FAIL ") + m); c ? ok++ : bad++; };
(async () => {
  const b = await chromium.launch(), p = await (await b.newContext({locale: "de-DE"})).newPage();
  await p.goto(BASE); await p.waitForSelector(".demo-card");
  check(await p.isVisible(".demo-card"), "Startseite: Demo-Karte hervorgehoben");
  console.log("Logo-Klick");
  await p.click(".demo-card"); await p.waitForSelector(".demobar");
  check(/Remote-Team Sommer/.test(await p.textContent("#app")), "Demo geöffnet");
  await p.click(".topbar .brand"); await p.waitForSelector("#newPlanForm");
  check(!(await p.isVisible(".demobar")), "Logo: Demo verlassen, Startseite da");
  console.log("Zurück- und Vorwärts-Taste");
  await p.click(".demo-card"); await p.waitForSelector(".demobar");
  await p.goBack(); await p.waitForSelector("#newPlanForm");
  check(!(await p.isVisible(".demobar")) && !/^#p-/.test(await p.evaluate(() => location.hash)), "Zurück: Demo verlassen, Startseite da");
  await p.goForward(); await p.waitForFunction(() => location.hash.startsWith("#p-"));
  check(await p.waitForSelector(".demobar", {timeout: 5000}).then(() => true, () => false), "Vorwärts öffnet die Demo wieder");
  await p.goBack(); await p.waitForSelector("#newPlanForm");
  await p.reload(); await p.waitForSelector("#newPlanForm");
  check(!(await p.isVisible(".demobar")), "Neu laden: bleibt auf der Startseite");
  console.log("Link im Demo-Tab öffnen");
  await p.click(".demo-card"); await p.waitForSelector(".demobar");
  await p.evaluate(() => { location.hash = "#p-abcd1234"; });
  await p.waitForSelector("text=Plan nicht gefunden");
  check(!(await p.isVisible(".demobar")) && await p.evaluate(() => location.hash) === "#p-abcd1234", "Plan-Link im Demo-Tab: Demo verlassen, der Link bleibt erhalten");
  await b.close(); console.log(`\n${ok} ok, ${bad} fehlgeschlagen`); process.exit(bad ? 1 : 0);
})();
