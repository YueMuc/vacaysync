#!/usr/bin/env python3
"""API-Test für Einladen per E-Mail und „Das bin ich“.

Voraussetzung wie tests/api_email_test.py: lokaler Server mit eigenem Datenordner, z. B.
    VACAYSYNC_DATA=.localdata php -S 127.0.0.1:8787 -t public
Aufruf:
    python3 tests/api_invite_test.py [--base http://127.0.0.1:8787] [--data .localdata]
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
admin, tim, eve = person(), person(), person()
PID, GID, GID2 = "plan" + tag, "gast" + tag, "gastb" + tag
T_MAIL = f"tim-{tag}@example.org"

print("Admin legt Plan und Gast an")
reset_rate(); call("setEmail", {"email": f"admin-{tag}@example.org", "alias": "Anna Admin"}, admin)
call("savePlan", {"plan": {"id": PID, "name": f"Sommer {tag}", "year": 2027}}, admin)
call("saveVote", {"doc": {"alias": "Anna Admin", "plans": {PID: entry()}}}, admin)
s, _ = call("saveGuest", {"id": GID, "doc": {"planId": PID, "name": "Tim", **entry("HE", [{"id": "r1", "from": "2027-08-02", "to": "2027-08-06"}])}}, admin)
check(s == 200, "Gast Tim angelegt")
call("saveGuest", {"id": GID2, "doc": {"planId": PID, "name": "Uli", **entry()}}, admin)
reset_rate()

print("Nur der Admin lädt ein")
s, _ = call("inviteGuest", {"planId": PID, "guestId": GID, "email": T_MAIL}, eve); check(s == 403, "Fremder darf nicht einladen")
s, _ = call("inviteGuest", {"planId": PID, "guestId": "nichtda" + tag, "email": T_MAIL}, admin); check(s == 404, "Unbekannter Gast → 404")
s, _ = call("inviteGuest", {"planId": PID, "guestId": GID, "email": "kaputt"}, admin); check(s == 400, "Ungültige Adresse → 400")

print("Einladung")
before = mails()
s, r = call("inviteGuest", {"planId": PID, "guestId": GID, "email": T_MAIL.upper()}, admin)
check(s == 200 and r.get("invited") is True, "Einladung angenommen")
m = new_mail(before)
check(len(m) == 1 and T_MAIL in m[0] and "Anna Admin hat dich" in m[0] and f"Sommer {tag}" in m[0], "Mail an Tim mit Admin-Name und Plan")
inv = plinks(m[0]) if m else []
check(len(inv) == 1 and inv[0][0] == PID, "Mail enthält persönlichen Link für den Plan")
check(T_MAIL not in json.dumps(q("SELECT * FROM guest_emails")), "Adresse steht nicht im Klartext in der Datenbank")
s, r = call("sync", {"plans": [PID]}, eve)
check(r["guests"][GID].get("invited") is True and not r["guests"][GID2].get("invited"), "sync meldet nur, wer eingeladen ist")
check("hmac" not in json.dumps(r), "sync verrät keinen HMAC")
s, r = call("personLink", {"planId": PID, "target": "g:" + GID}, admin)
check(inv and r.get("token") == inv[0][1], "Link in der Mail ist derselbe wie „Link kopieren“")

print("Admin schickt den Link per Knopfdruck neu")
reset_rate(); before = mails()
s, _ = call("resendLink", {"planId": PID, "target": "g:" + GID}, eve); check(s == 403, "Fremder darf nicht neu schicken")
s, r = call("resendLink", {"planId": PID, "target": "g:" + GID2}, admin); check(s == 409, "Ohne Adresse: 409")
s, r = call("resendLink", {"planId": PID, "target": "g:" + GID}, admin); check(s == 200 and r == {"ok": True}, "Neu schicken angenommen")
m = new_mail(before)
check(len(m) == 1 and T_MAIL in m[0] and "noch einmal" in m[0] and inv and plinks(m[0]) == inv, "Tim bekommt denselben Link noch einmal")

print("„Das bin ich“")
reset_rate(); before = mails()
s1, r1 = call("claimGuest", {"planId": PID, "guestId": GID, "email": f"falsch-{tag}@example.org"}, eve)
s2, r2 = call("claimGuest", {"planId": PID, "guestId": GID2, "email": T_MAIL}, eve)
check(s1 == s2 == 200 and r1 == r2 == {"ok": True}, "Falsche Adresse / nicht eingeladener Gast: gleiche Antwort")
check(new_mail(before) == [], "… und keine Mail")
s, r = call("claimGuest", {"planId": PID, "guestId": GID, "email": " " + T_MAIL.title() + " "}, tim)
check(s == 200 and r == {"ok": True}, "Richtige Adresse: gleiche Antwort")
m = new_mail(before)
check(len(m) == 1 and T_MAIL in m[0] and "Das bin ich" in m[0], "Mail mit Link an genau diese Adresse")
cl = plinks(m[0]) if m else []
check(cl and inv and cl[0] == inv[0], "Es ist derselbe persönliche Link")
reset_rate()
codes = [call("claimGuest", {"planId": PID, "guestId": GID, "email": T_MAIL}, eve)[0] for _ in range(4)]
check(codes == [200, 200, 200, 429], f"Ratenlimit pro Adresse ({codes})")
reset_rate()

print("Tim löst den Link ein")
s, r = call("useLink", {"planId": PID, "token": cl[0][1]}, tim)
check(s == 200 and r.get("name") == "Tim", "Eintrag übernommen")
s, r = call("sync", {"plans": [PID]}, tim)
mine = r["votes"].get(tim["uid"], {}).get("plans", {}).get(PID, {})
check(GID not in r["guests"] and mine.get("state") == "HE" and len(mine.get("ranges", [])) == 1, "Tims Tage hängen jetzt an seinem Browser")
check(r.get("email") == T_MAIL, "Einladungs-Adresse ist jetzt Tims eigene")
check(q("SELECT COUNT(*) FROM guest_emails WHERE guest_id = ?", GID)[0][0] == 0, "Einladung aufgeräumt")
before = mails(); call("requestLogin", {"email": T_MAIL})
m = new_mail(before)
check(len(m) == 1 and "#login-" in m[0] and f"Sommer {tag}" in m[0], "Tim fordert später selbst einen Anmeldelink an")
s, r = call("sync", {"plans": [PID]}, admin)
check(r["votes"][tim["uid"]].get("mail") is True and T_MAIL not in json.dumps(r), "Admin sieht: Tim hat eine Adresse – aber nicht welche")
reset_rate(); before = mails()
s, _ = call("resendLink", {"planId": PID, "target": "u:" + tim["uid"]}, admin)
m = new_mail(before)
check(s == 200 and len(m) == 1 and T_MAIL in m[0] and "Anna Admin schickt dir" in m[0] and "#login-" in m[0], "Admin schickt Tim (jetzt selbst eingetragen) einen Anmeldelink")
q("UPDATE emails SET enc = NULL WHERE uid = ?", tim["uid"])
s, _ = call("resendLink", {"planId": PID, "target": "u:" + tim["uid"]}, admin); check(s == 409, "Ältere Adresse nur als Prüfsumme: 409")
s, r = call("sync", {}, tim); check(r.get("email") is True, "… Tim sieht dann nur „hinterlegt“")
reset_rate(); call("requestLogin", {"email": T_MAIL}); time.sleep(0.3)
s, r = call("sync", {}, tim); check(r.get("email") == T_MAIL, "Nach dem Neu-Anfordern ist die Adresse nachgetragen")

print("Admin ändert oder entfernt eine Adresse: der Link aus der früheren Mail gilt nicht mehr")
reset_rate(); before = mails()
call("inviteGuest", {"planId": PID, "guestId": GID2, "email": f"uli-tippfehler-{tag}@example.org"}, admin)
m = new_mail(before); wrong = plinks(m[0]) if m else []
before = mails()
s, _ = call("inviteGuest", {"planId": PID, "guestId": GID2, "email": f"uli-{tag}@example.org"}, admin)
m = new_mail(before); right = plinks(m[0]) if m else []
check(s == 200 and wrong and right and wrong[0][1] != right[0][1], "Neue Adresse bekommt einen neuen Link")
s, _ = call("useLink", {"planId": PID, "token": wrong[0][1] if wrong else ""}, eve); check(s == 404, "Link an die falsche Adresse gilt nicht mehr")
before = mails()
call("inviteGuest", {"planId": PID, "guestId": GID2, "email": f"Uli-{tag}@example.org"}, admin)
m = new_mail(before); again = plinks(m[0]) if m else []
check(again and right and again[0][1] == right[0][1], "Gleiche Adresse noch einmal: Link bleibt")
s, r = call("inviteGuest", {"planId": PID, "guestId": GID2, "email": ""}, admin)
check(s == 200 and r.get("invited") is False and q("SELECT COUNT(*) FROM guest_emails WHERE guest_id = ?", GID2)[0][0] == 0, "Leere Adresse entfernt die Einladung")
s, _ = call("useLink", {"planId": PID, "token": right[0][1] if right else ""}, eve); check(s == 404, "… und der Link aus der Mail gilt nicht mehr")
s, r = call("sync", {"plans": [PID]}, admin); check(GID2 in r["guests"], "Uli ist weiter als Gast in der Liste")

print("Aufräumen")
reset_rate()
call("inviteGuest", {"planId": PID, "guestId": GID2, "email": f"uli-{tag}@example.org"}, admin)
call("deleteGuest", {"id": GID2}, admin)
check(q("SELECT COUNT(*) FROM guest_emails WHERE guest_id = ?", GID2)[0][0] == 0, "Gast gelöscht → Einladung weg")
g3 = "gastc" + tag
call("saveGuest", {"id": g3, "doc": {"planId": PID, "name": "Vera", **entry()}}, admin)
call("inviteGuest", {"planId": PID, "guestId": g3, "email": f"vera-{tag}@example.org"}, admin)
call("deletePlan", {"id": PID}, admin)
check(q("SELECT COUNT(*) FROM guest_emails WHERE plan_id = ?", PID)[0][0] == 0, "Plan gelöscht → Einladungen weg")

print(f"\n{passed} ok, {failed} fehlgeschlagen")
sys.exit(1 if failed else 0)
