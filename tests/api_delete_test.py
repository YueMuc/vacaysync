#!/usr/bin/env python3
"""API-Test fürs Löschen: Konto selbst löschen, Admin entfernt Personen.

Voraussetzung wie tests/api_email_test.py: lokaler Server mit eigenem Datenordner, z. B.
    VACAYSYNC_DATA=.localdata php -S 127.0.0.1:8787 -t public
Aufruf:
    python3 tests/api_delete_test.py [--base http://127.0.0.1:8787] [--data .localdata]
"""
import argparse, glob, json, os, re, secrets, sqlite3, sys, time, urllib.request, urllib.error

ap = argparse.ArgumentParser()
ap.add_argument("--base", default="http://127.0.0.1:8787")
ap.add_argument("--data", default=".localdata")
args = ap.parse_args()
API = args.base.rstrip("/") + "/api.php?a="
MAILDIR = os.path.join(args.data, "mail")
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
def mails(): return sorted(glob.glob(os.path.join(MAILDIR, "*.eml")))
def new_mail(before, wait=1.5):
    end = time.time() + wait
    while time.time() < end:
        now = [m for m in mails() if m not in before]
        if now: time.sleep(0.05); return [open(m, encoding="utf-8").read() for m in now]
        time.sleep(0.05)
    return []
def plinks(text): return re.findall(r"#link-([a-z0-9]{4,40})\.([a-f0-9]{48})", text)
def reset_rate():
    with sqlite3.connect(DB) as c: c.execute("DELETE FROM rate")
def q(sql, *a):
    with sqlite3.connect(DB) as c: return c.execute(sql, a).fetchall()
def entry(state="BY", ranges=None): return {"state": state, "ranges": ranges or [], "done": False, "updatedAt": "2026-01-01T00:00:00Z"}

tag = secrets.token_hex(3)
admin, bea, cara = person(), person(), person()
PID, PID2 = "plan" + tag, "zwei" + tag
reset_rate()
call("setEmail", {"email": f"admin-{tag}@example.org", "alias": "Anna"}, admin)
call("savePlan", {"plan": {"id": PID, "name": f"Sommer {tag}", "year": 2027}}, admin)
call("setEmail", {"email": f"bea-{tag}@example.org", "alias": "Bea"}, bea)
call("saveVote", {"doc": {"alias": "Bea", "plans": {PID: entry()}}}, bea)
call("saveGuest", {"id": "kind" + tag, "doc": {"planId": PID, "name": "Beas Kind", **entry()}}, bea)
call("setEmail", {"email": f"cara-{tag}@example.org", "alias": "Cara"}, cara)
call("saveVote", {"doc": {"alias": "Cara", "plans": {PID: entry()}}}, cara)
call("savePlan", {"plan": {"id": PID2, "name": f"Bea-Plan {tag}", "year": 2027}}, bea)
call("saveVote", {"doc": {"alias": "Cara", "plans": {PID: entry(), PID2: entry()}}}, cara)

print("Admin entfernt eine Person")
s, _ = call("deleteEntry", {"planId": PID, "uid": cara["uid"]}, bea); check(s == 403, "Nicht-Admin darf niemanden entfernen")
s, _ = call("deleteEntry", {"planId": PID, "uid": cara["uid"]}, admin); check(s == 200, "Admin entfernt Cara")
s, r = call("sync", {"plans": [PID]}, admin); check(cara["uid"] not in r["votes"] or PID not in r["votes"][cara["uid"]]["plans"], "Cara ist nicht mehr in der Liste")
s, _ = call("deleteGuest", {"id": "kind" + tag}, admin); check(s == 200, "Admin entfernt auch eine von Bea eingetragene Person")
call("saveGuest", {"id": "kind2" + tag, "doc": {"planId": PID, "name": "Beas Kind", **entry()}}, bea)

print("Bea löscht ihr Konto")
s, _ = call("deleteAccount", {}, bea); check(s == 200, "Konto gelöscht")
s, r = call("sync", {"plans": [PID, PID2]}, admin)
check(bea["uid"] not in r["votes"] and "kind2" + tag not in r["guests"], "Ihr Eintrag und ihre Familie sind weg")
check(PID2 in r["missing"], "Ihr eigener Plan ist mitgelöscht")
n = q("SELECT (SELECT COUNT(*) FROM emails WHERE uid = ?) + (SELECT COUNT(*) FROM users WHERE uid = ?) + (SELECT COUNT(*) FROM devices WHERE uid = ?) + (SELECT COUNT(*) FROM votes WHERE uid = ?)", bea["uid"], bea["uid"], bea["uid"], bea["uid"])[0][0]
check(n == 0, "Adresse, Konto, Geräte und Einträge sind aus der Datenbank")
check(q("SELECT COUNT(*) FROM emails WHERE uid = ?", cara["uid"])[0][0] == 0, "Cara war nur noch in Beas Plan → ihre Adresse ist mitgelöscht")
reset_rate(); before = mails(); call("requestLogin", {"email": f"bea-{tag}@example.org"})
check(new_mail(before, 1.0) == [], "Bea bekommt keinen Anmeldelink mehr")

print("Admin löscht sein Konto samt Plan")
s, _ = call("deleteAccount", {}, admin); check(s == 200, "Admin-Konto gelöscht")
check(q("SELECT COUNT(*) FROM plans WHERE id = ?", PID)[0][0] == 0, "Sein Plan ist weg")

print(f"\n{passed} ok, {failed} fehlgeschlagen")
sys.exit(1 if failed else 0)
