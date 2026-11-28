/* Oberflächen-Test fürs Löschen (sich austragen, Konto löschen, Admin entfernt Personen und Liste) (Server-Modus, lokal).
   Voraussetzung: VACAYSYNC_DATA=.localdata php -S 127.0.0.1:8787 -t public
   Aufruf: node tests/ui_delete_test.js [Screenshot-Ordner] */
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
  const page = async () => (await browser.newContext({viewport: {width: 1280, height: 900}, locale: "de-DE"})).newPage();

  console.log("Admin legt an, Bea und Cara tragen sich ein");
  const adm = await page();
  await adm.goto(BASE); await adm.waitForSelector("#newPlanForm");
  await adm.fill("#np-name", `Löschen ${tag}`); await adm.fill("#np-admin", "Anna"); await adm.fill("#np-email", `ui-del-a-${tag}@example.org`);
  await adm.click('#newPlanForm button[type="submit"]'); await adm.waitForSelector(".join-cta");
  const planUrl = adm.url();
  const join = async (name) => {
    const p = await page(); await p.goto(planUrl); await p.waitForSelector("#joinForm");
    await p.fill("#join-name", name); await p.fill("#join-email", `ui-del-${name.toLowerCase()}-${tag}@example.org`);
    await p.click('#joinForm button[type="submit"]'); await p.waitForSelector("text=Meine Wünsche"); await p.waitForTimeout(600); return p;
  };
  resetRate(); const bea = await join("Bea"); resetRate(); const cara = await join("Cara");

  console.log("Admin entfernt Bea – erst nach Bestätigung");
  await adm.waitForSelector("li:has-text('Bea') [data-act=remove-person]", {timeout: 8000});
  await adm.click("li:has-text('Bea') [data-act=remove-person]");
  check(await adm.isVisible("text=Bea wirklich aus der Liste entfernen?"), "Rückfrage erscheint");
  await adm.click("li:has-text('Bea') [data-act=confirm-cancel]");
  check(await adm.isVisible("li:has-text('Bea') [data-act=remove-person]"), "Abbrechen: Bea bleibt");
  await adm.click("li:has-text('Bea') [data-act=remove-person]"); await adm.click("[data-act=remove-yes]");
  await adm.waitForTimeout(800);
  check(!(await adm.isVisible("li:has-text('Bea')")), "Nach „Ja, entfernen“ ist Bea weg");
  await shot(adm, "1-admin-removed");

  console.log("Cara trägt sich aus – erst nach Bestätigung");
  await cara.click('[data-act="leave"]');
  check(await cara.isVisible("text=Wirklich aus dieser Liste austragen?"), "Rückfrage erscheint");
  await shot(cara, "2-leave-confirm");
  await cara.click('[data-act="leave-yes"]');
  await cara.waitForSelector(".join-cta");
  check(true, "Ausgetragen, die Mitmachen-Karte ist wieder da");

  console.log("Cara löscht ihr Konto");
  await cara.click('[data-act="join-open"]'); await cara.fill("#join-name", "Cara");
  check(await cara.isVisible("#join-email"), "Wieder eintragen: Adresse wird neu abgefragt (war mit dem Austragen gelöscht)");
  resetRate(); await cara.fill("#join-email", `ui-del-cara-${tag}@example.org`); await cara.click('#joinForm button[type="submit"]');
  await cara.waitForSelector("text=Meine Wünsche"); await cara.waitForTimeout(600);
  await cara.click('details[data-open="access"] summary');
  await cara.click('details[data-open="account"] summary');
  await cara.click('[data-act="account-delete"]');
  check(await cara.isVisible("text=Wirklich alles löschen?"), "Rückfrage mit Erklärung");
  await shot(cara, "3-account-confirm");
  await cara.click('[data-act="account-delete-yes"]');
  check(await cara.waitForFunction(() => /alle deine Daten sind gelöscht/.test(document.querySelector("#toast")?.textContent || ""), null, {timeout: 8000}).then(() => true, () => false), "Bestätigung nach dem Neuladen");
  await cara.goto(planUrl); await cara.reload(); await cara.waitForSelector(".join-cta");
  check(!(await cara.isVisible("text=Meine Wünsche")), "Cara ist in keiner Liste mehr");

  console.log("Admin löscht die Liste – doppelt bestätigt");
  await adm.click('[data-act="edit-plan"]'); await adm.click('[data-act="delete-plan"]');
  check(await adm.isVisible(`text=Plan „Löschen ${tag}“ löschen?`), "1. Rückfrage");
  await adm.click('[data-act="delete-plan-next"]');
  await adm.fill("#del-name", "falsch"); await adm.click('[data-act="delete-plan-yes"]');
  check(/Name stimmt nicht/.test(await toastText(adm)) && adm.url().includes("#p-"), "2. Rückfrage: falscher Name löscht nichts");
  await shot(adm, "4-delete-step2");
  await adm.fill("#del-name", `Löschen ${tag}`); await adm.click('[data-act="delete-plan-yes"]');
  await adm.waitForTimeout(800);
  check(!adm.url().includes("#p-") && /Plan gelöscht/.test(await toastText(adm)), "Richtiger Name: Plan gelöscht");
  await bea.goto(planUrl); await bea.waitForTimeout(1500);
  check(!(await bea.isVisible("#joinForm")), "Plan-Link führt nicht mehr zur Liste");

  await browser.close();
  console.log(`\n${ok} ok, ${bad} fehlgeschlagen`);
  process.exit(bad ? 1 : 0);
})().catch(e => { console.error(e); process.exit(1); });
