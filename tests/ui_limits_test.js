/* Oberflächen-Test für die Limits: volle Liste (15 Personen) und höchstens 3 eigene Listen pro E-Mail-Adresse.
   Voraussetzung: VACAYSYNC_DATA=.localdata php -S 127.0.0.1:8787 -t public
   Aufruf: node tests/ui_limits_test.js */
const { chromium } = require("playwright");
const BASE = process.env.BASE || "http://127.0.0.1:8787/";
const DATA = process.env.DATA || ".localdata";
const tag = Math.random().toString(36).slice(2, 8);
let ok = 0, bad = 0;
const check = (c, label) => { if (c){ ok++; console.log("  ok  ", label); } else { bad++; console.log("  FAIL", label); } };
const hex = n => require("crypto").randomBytes(n).toString("hex");
const person = () => ({uid: hex(12), secret: hex(24)});
function resetRate(){ require("child_process").execFileSync("python3", ["-c", `import sqlite3;c=sqlite3.connect("${DATA}/vacaysync.sqlite");c.execute("DELETE FROM rate");c.commit()`]); }
const api = async (who, a, body) => {
  const r = await fetch(BASE + "api.php?a=" + a, {method: "POST", headers: {"Content-Type": "application/json", "X-Uid": who.uid, "X-Secret": who.secret}, body: JSON.stringify(body || {})});
  return r.status;
};
const entry = () => ({state: "BY", ranges: [], done: false, updatedAt: new Date().toISOString()});
const asUser = async (browser, who) => {
  const ctx = await browser.newContext({viewport: {width: 1280, height: 900}, locale: "de-DE"});
  await ctx.addInitScript(([u, s]) => { localStorage.setItem("vacaysync-id", JSON.stringify({uid: u, secret: s})); }, [who.uid, who.secret]);
  return ctx.newPage();
};

(async () => {
  const browser = await chromium.launch();
  resetRate();
  console.log("Volle Liste");
  const admin = person(), pid = "uivoll" + tag;
  await api(admin, "setEmail", {email: `ui-lim-${tag}@example.org`, alias: "Anna"});
  await api(admin, "savePlan", {plan: {id: pid, name: `Voll ${tag}`, year: 2027}});
  await api(admin, "saveVote", {doc: {alias: "Anna", plans: {[pid]: entry()}}});
  for (let i = 0; i < 14; i++) await api(admin, "saveGuest", {id: `g${i}${tag}`, doc: {planId: pid, name: `Gast ${i}`, ...entry()}});
  const v = await (await browser.newContext({viewport: {width: 1280, height: 900}, locale: "de-DE"})).newPage();
  await v.goto(BASE + "#p-" + pid); await v.waitForSelector(".join-cta");
  await v.waitForSelector(".join-pk");
  check(/voll/.test(await v.textContent(".join-pk")) && !(await v.$("#joinForm")), "Neue Person: Pop-up sagt „Liste ist voll“, kein Eintragen-Formular");
  check(/Liste ist voll/.test(await v.textContent(".join-cta")), "Karte „Mitmachen“ zeigt „Liste ist voll“");
  const a = await asUser(browser, admin);
  await a.goto(BASE + "#p-" + pid); await a.waitForSelector("#act-as");
  check(!(await a.$('[data-act="guest-add"]')) && /höchstens 15 Personen/.test(await a.textContent(".switcher")), "Admin: kein „+ Jemanden eintragen“, Hinweis auf 15 Personen");

  console.log("Freischalt-Code");
  const fs = require("fs"), path = require("path"), CODES = path.join(__dirname, "..", "public", "unlock-codes.php"), orig = fs.readFileSync(CODES, "utf8");
  const raw = Array.from(require("crypto").randomBytes(16), b => "23456789ABCDEFGHJKMNPQRSTUVWXYZ"[b % 31]).join("");
  try {
    fs.writeFileSync(CODES, orig.replace("return [\n", "return [\n  '" + require("crypto").createHash("sha256").update(raw).digest("hex") + "',\n"));
    resetRate();
    if (!(await a.isVisible("#code-input"))){ await a.selectOption("#act-as", {label: "Mich"}).catch(() => {}); await a.click('details[data-open="account"] summary'); }
    await a.fill("#code-input", "VS-AAAA-BBBB-CCCC-DDDD"); await a.click('[data-act="code-send"]');
    await a.waitForFunction(() => /ungültig/.test(document.querySelector("#toast").textContent), null, {timeout: 5000}).catch(() => {});
    check(/ungültig/.test(await a.textContent("#toast")), "Falscher Code: Hinweis „ungültig“");
    await a.fill("#code-input", "VS-" + raw.match(/.{4}/g).join("-")); await a.press("#code-input", "Enter");
    await a.waitForSelector("text=Konto freigeschaltet", {timeout: 5000}).catch(() => {});
    check(await a.isVisible("text=Konto freigeschaltet"), "Richtiger Code (Enter): Konto freigeschaltet");
    await a.reload(); await a.waitForSelector("#act-as"); await a.waitForTimeout(1200);
    check(!!(await a.$('[data-act="guest-add"]')), "Volle Liste des freigeschalteten Admins hat wieder Platz");
  } finally { fs.writeFileSync(CODES, orig); }

  console.log("Vierte Liste mit derselben Adresse");
  resetRate();
  const c = person();
  await api(c, "setEmail", {email: `ui-drei-${tag}@example.org`, alias: "Cara"});
  for (let i = 0; i < 3; i++) await api(c, "savePlan", {plan: {id: `c${i}${tag}`, name: `Cara ${i}`, year: 2027}});
  const cp = await asUser(browser, c);
  await cp.goto(BASE); await cp.waitForSelector("#newPlanForm");
  await cp.waitForTimeout(800);
  await cp.fill("#np-name", `Vierte ${tag}`); await cp.fill("#np-admin", "Cara");
  if (await cp.$("#np-email")) await cp.fill("#np-email", `ui-drei-${tag}@example.org`);
  await cp.click('#newPlanForm button[type="submit"]');
  await cp.waitForFunction(() => /höchstens 3/.test(document.querySelector("#toast").textContent), null, {timeout: 5000}).catch(() => {});
  check(/höchstens 3 Listen/.test(await cp.textContent("#toast")), "Hinweis: höchstens 3 Listen pro Adresse");
  await cp.waitForSelector("#newPlanForm");
  check(!(await cp.evaluate(() => location.hash)).startsWith("#p-") && !(await cp.textContent("#app")).includes(`Vierte ${tag}`), "Abgelehnte Liste verschwindet wieder, zurück auf der Startseite");

  await browser.close();
  console.log(`\n${ok} ok, ${bad} fehlgeschlagen`);
  process.exit(bad ? 1 : 0);
})().catch(e => { console.error(e); process.exit(1); });
