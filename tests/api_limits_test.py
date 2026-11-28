#!/usr/bin/env python3
"""API-Test für die Limits: höchstens 15 Personen pro Liste, höchstens 3 selbst angelegte Listen pro E-Mail-Adresse.

Voraussetzung: lokaler Server mit eigenem Datenordner, z. B.
    VACAYSYNC_DATA=.localdata php -S 127.0.0.1:8787 -t public
Aufruf:
    python3 tests/api_limits_test.py [--base http://127.0.0.1:8787] [--data .localdata]
"""
import argparse, json, os, secrets, sqlite3, sys, urllib.request, urllib.error

ap = argparse.ArgumentParser()
ap.add_argument("--base", default="http://127.0.0.1:8787")
ap.add_argument("--data", default=".localdata")
args = ap.parse_args()
API = args.base.rstrip("/") + "/api.php?a="
DB = os.path.join(args.data, "vacaysync.sqlite")
opener = urllib.request.build_opener(urllib.request.ProxyHandler({}))

passed = failed = 0
def check(cond, label):
    global passed, failed
    if cond: passed += 1; print("  ok  ", label)
    else: failed += 1; print("  FAIL", label)

def call(action, body=None, who=None):
    h = {"Content-Type": "application/json"}
    if who: h.update({"X-Uid": who["uid"], "X-Secret": who["secret"]})
    req = urllib.request.Request(API + action, data=json.dumps(body or {}).encode(), headers=h, method="POST")
    try:
        with opener.open(req) as r: return r.status, json.loads(r.read() or b"{}")
    except urllib.error.HTTPError as e: return e.code, json.loads(e.read() or b"{}")

def person(): return {"uid": secrets.token_hex(12), "secret": secrets.token_hex(24)}
def reset_rate():
    with sqlite3.connect(DB) as c: c.execute("DELETE FROM rate")
def entry(state="BY"): return {"state": state, "ranges": [], "done": False, "updatedAt": "2026-01-01T00:00:00Z"}

tag = secrets.token_hex(3)
admin = person(); PID = "voll" + tag

print("Höchstens 15 Personen pro Liste")
reset_rate(); call("setEmail", {"email": f"lim-admin-{tag}@example.org", "alias": "Anna"}, admin)
s, _ = call("savePlan", {"plan": {"id": PID, "name": f"Voll {tag}", "year": 2027}}, admin); check(s == 200, "Plan angelegt")
call("saveVote", {"doc": {"alias": "Anna", "plans": {PID: entry()}}}, admin)
codes = [call("saveGuest", {"id": f"g{i}{tag}", "doc": {"planId": PID, "name": f"Gast {i}", **entry()}}, admin)[0] for i in range(13)]
check(codes == [200] * 13, "Admin + 13 Eingetragene = 14 Personen")
x, y = person(), person()
s, _ = call("saveVote", {"doc": {"alias": "X", "plans": {PID: entry()}}}, x); check(s == 200, "15. Person trägt sich selbst ein (ohne E-Mail)")
s, r = call("saveVote", {"doc": {"alias": "Y", "plans": {PID: entry()}}}, y); check(s == 409 and "voll" in r.get("error", ""), "16. Person: Liste ist voll")
s, _ = call("saveGuest", {"id": "zuviel" + tag, "doc": {"planId": PID, "name": "Zu viel", **entry()}}, admin); check(s == 409, "Auch der Admin trägt niemanden mehr ein")
s, _ = call("saveVote", {"doc": {"alias": "X", "plans": {PID: {**entry("HE"), "done": True}}}}, x); check(s == 200, "Wer schon drin ist, ändert seinen Eintrag weiter")
s, _ = call("saveGuest", {"id": f"g0{tag}", "doc": {"planId": PID, "name": "Gast 0", **entry("HE")}}, admin); check(s == 200, "… und der Admin ändert bestehende Personen")
call("deleteGuest", {"id": f"g0{tag}"}, admin)
s, _ = call("saveVote", {"doc": {"alias": "Y", "plans": {PID: entry()}}}, y); check(s == 200, "Nach dem Entfernen einer Person ist wieder Platz")

print("Höchstens 3 eigene Listen pro E-Mail-Adresse")
reset_rate()
a, a2 = person(), person()
MAIL = f"lim-drei-{tag}@example.org"
call("setEmail", {"email": MAIL}, a)
codes = [call("savePlan", {"plan": {"id": f"p{i}{tag}", "name": f"Liste {i}", "year": 2027}}, a)[0] for i in range(3)]
check(codes == [200] * 3, "Drei Listen angelegt")
s, r = call("savePlan", {"plan": {"id": "p3" + tag, "name": "Liste 4", "year": 2027}}, a); check(s == 409 and "höchstens 3" in r.get("error", ""), "Vierte Liste: abgelehnt")
s, _ = call("savePlan", {"plan": {"id": "p0" + tag, "name": "Liste 0 neu", "year": 2027}}, a); check(s == 200, "Bestehende Liste ändern geht weiter")
call("setEmail", {"email": MAIL.upper()}, a2)
s, _ = call("savePlan", {"plan": {"id": "q0" + tag, "name": "Anderes Gerät", "year": 2027}}, a2); check(s == 409, "Zweiter Zugang mit derselben Adresse: auch abgelehnt")
s, _ = call("saveVote", {"doc": {"alias": "A", "plans": {"p0" + tag: entry()}}}, a2); check(s == 200, "Mitmachen in Listen zählt nicht zu den 3 Listen")
call("deletePlan", {"id": "p1" + tag}, a)
s, _ = call("savePlan", {"plan": {"id": "p3" + tag, "name": "Liste 4", "year": 2027}}, a); check(s == 200, "Nach dem Löschen einer Liste geht wieder eine neue")

print("Freischalt-Code")
# Testcode: Prüfsumme nur für die Dauer des Tests in unlock-codes.php, danach wieder raus
import hashlib
CODES = os.path.join(os.path.dirname(os.path.abspath(__file__)), "..", "public", "unlock-codes.php")
orig = open(CODES, encoding="utf-8").read()
raw = "".join(secrets.choice("23456789ABCDEFGHJKMNPQRSTUVWXYZ") for _ in range(16))
try:
    with open(CODES, "w", encoding="utf-8") as f: f.write(orig.replace("return [\n", "return [\n  '" + hashlib.sha256(raw.encode()).hexdigest() + "',\n", 1))
    with sqlite3.connect(DB) as c: c.execute("DELETE FROM rate")
    s, r = call("redeemCode", {"code": "VS-AAAA-BBBB-CCCC-DDDD"}, a); check(s == 404, "Falscher Code: 404")
    s, r = call("sync", {}, a); check(r.get("unlocked") is False, "sync: nicht freigeschaltet")
    code = "vs-" + "-".join(raw[i:i+4] for i in range(0, 16, 4)).lower()
    s, r = call("redeemCode", {"code": " " + code + " "}, a); check(s == 200 and r.get("unlocked") is True, "Richtiger Code (Kleinschreibung, Leerzeichen egal): freigeschaltet")
    s, r = call("redeemCode", {"code": code}, a); check(s == 200, "Derselbe Code noch einmal für dasselbe Konto: ok")
    s, r = call("redeemCode", {"code": code}, person()); check(s == 409, "Für ein anderes Konto: schon eingelöst")
    s, r = call("sync", {}, a2); check(r.get("unlocked") is True, "Zweiter Zugang mit derselben Adresse ist mit freigeschaltet")
    s, _ = call("savePlan", {"plan": {"id": "p4" + tag, "name": "Liste 5", "year": 2027}}, a); check(s == 200, "Freigeschaltet: mehr als 3 Listen")
    s, r = call("sync", {"plans": ["p4" + tag, PID]}, a)
    check(r["plans"]["p4" + tag].get("maxPeople") == 100 and r["plans"][PID].get("maxPeople") == 15, "sync meldet 100 Plätze für eigene Listen, 15 für andere")
    with sqlite3.connect(DB) as c:
        for i in range(20): c.execute("INSERT INTO guests (id, plan_id, data, updated_at, added_by) VALUES (?, ?, '{}', '', ?)", (f"m{i}{tag}", "p4" + tag, a["uid"]))
    s, _ = call("saveVote", {"doc": {"alias": "X", "plans": {"p4" + tag: entry()}}}, x); check(s == 200, "Freigeschaltete Liste: 21. Person kommt rein")
    codes = [call("redeemCode", {"code": "VS-AAAA-BBBB-CCCC-DDD" + str(i)}, a)[0] for i in range(10)]
    check(codes[-1] == 429, f"Ratenlimit für Code-Versuche ({codes.count(404)}× 404, dann {codes[-1]})")
finally:
    with open(CODES, "w", encoding="utf-8") as f: f.write(orig)

print(f"\n{passed} ok, {failed} fehlgeschlagen")
sys.exit(1 if failed else 0)
