#!/usr/bin/env python3
"""API-Test für den persönlichen Zugang per E-Mail.

Voraussetzung: lokaler Server mit eigenem Datenordner, z. B.
    VACAYSYNC_DATA=.localdata php -S 127.0.0.1:8787 -t public
Aufruf:
    python3 tests/api_email_test.py [--base http://127.0.0.1:8787] [--data .localdata]

Die Mails landen als Dateien in <data>/mail/. Das Skript setzt zwischendurch die Ratenlimit-Tabelle zurück,
weil alle Anfragen von derselben IP kommen.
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
def new_mail(before, wait=2.0):
    end = time.time() + wait
    while time.time() < end:
        now = [m for m in mails() if m not in before]
        if now: time.sleep(0.05); return [open(m, encoding="utf-8").read() for m in now]
        time.sleep(0.05)
    return []
def links(text): return re.findall(r"#login-([a-f0-9]{64})", text)
def reset_rate():
    with sqlite3.connect(DB) as c: c.execute("DELETE FROM rate")
def entry(state="BY"): return {"state": state, "ranges": [], "done": False, "updatedAt": "2026-01-01T00:00:00Z"}

tag = secrets.token_hex(3)
admin, bea, eve = person(), person(), person()
PID = "plan" + tag
A_MAIL, B_MAIL = f"admin-{tag}@example.org", f"bea-{tag}@example.org"
reset_rate() if os.path.exists(DB) else None

print("Plan anlegen, Admin trägt sich mit Adresse ein")
s, _ = call("savePlan", {"plan": {"id": PID, "name": f"Sommer {tag}", "year": 2027}}, admin); check(s == 422, "Ohne Adresse lässt sich kein Plan anlegen")
before = mails()
s, r = call("setEmail", {"email": A_MAIL, "planId": PID, "alias": "Anna Admin", "planName": f"Sommer {tag}"}, admin)
check(s == 200 and r.get("email") == A_MAIL, "Admin-Adresse hinterlegt (vor dem Anlegen)")
s, _ = call("savePlan", {"plan": {"id": PID, "name": f"Sommer {tag}", "year": 2027}}, admin); check(s == 200, "Plan angelegt")
s, _ = call("saveVote", {"doc": {"alias": "Anna Admin", "plans": {PID: entry()}}}, admin); check(s == 200, "Admin eingetragen")
s, r = call("sync", {"plans": [PID]}, person()); check(r["plans"][PID].get("creatorName") == "Anna Admin", "Andere sehen den Namen des Admins")
m = new_mail(before); check(len(m) == 1 and A_MAIL in m[0] and f"Sommer {tag}" in m[0] and links(m[0]), "Willkommens-Mail mit Anmeldelink und Planname")
check(len(m) == 1 and "von dir angelegt" in m[0], "Mail nennt den Plan als selbst angelegt")

print("Bea trägt sich selbst ein (mit Adresse), Mail kommt")
s, _ = call("saveVote", {"doc": {"alias": "Bea", "plans": {PID: entry("HE")}}}, bea); check(s == 200, "Ohne Adresse geht der Eintrag in einem fremden Plan (E-Mail ist optional)")
s, r = call("personLink", {"planId": PID, "target": "u:" + bea["uid"]}, admin); check(s == 200 and re.fullmatch(r"[a-f0-9]{48}", r.get("token", "")), "Admin bekommt den persönlichen Link auch ohne Adresse")
before = mails()
s, r = call("setEmail", {"email": B_MAIL.upper(), "planId": PID, "alias": "Bea"}, bea); check(s == 200 and r.get("email") == B_MAIL, "Bea-Adresse hinterlegt (Großschreibung egal)")
s, _ = call("saveVote", {"doc": {"alias": "Bea", "plans": {PID: entry("HE")}}}, bea); check(s == 200, "Mit Adresse: Bea eingetragen")
m = new_mail(before); check(len(m) == 1 and B_MAIL in m[0] and links(m[0]), "Mail an Bea mit Link")
bea_token = links(m[0])[0] if m and links(m[0]) else ""
with sqlite3.connect(DB) as c:
    raw = c.execute("SELECT COUNT(*) FROM emails WHERE hmac LIKE ? OR enc LIKE ?", (f"%{tag}%", f"%{tag}%")).fetchone()[0]
    check(raw == 0, "Adresse steht nicht im Klartext in der Datenbank")
    tok = c.execute("SELECT COUNT(*) FROM login_tokens WHERE hash = ?", (bea_token,)).fetchone()[0]
    check(tok == 0, "Token steht nicht im Klartext in der Datenbank")
s, r = call("sync", {"plans": [PID]}, bea); check(s == 200 and r.get("email") == B_MAIL, "sync liefert Bea ihre eigene Adresse")
s, r = call("sync", {"plans": [PID]}, eve); check(r.get("email") is False and "mail" not in r["votes"].get(bea["uid"], {}), "Andere sehen weder Adresse noch Mail-Merker")

print("Link in neuem Browser einlösen")
s, r = call("redeemLogin", {"token": bea_token})
check(s == 200 and r.get("uid") == bea["uid"] and r.get("secret") and r.get("plans") == [PID], "Einlösen liefert Beas uid, neues Geheimnis und ihren Plan")
bea2 = {"uid": r.get("uid", ""), "secret": r.get("secret", "")}
check(bea2["secret"] != bea["secret"], "Neues Gerät hat eigenes Geheimnis")
s, r = call("sync", {"plans": []}, bea2)
check(s == 200 and PID in r.get("plans", {}) and r["votes"].get(bea["uid"], {}).get("plans", {}).get(PID, {}).get("state") == "HE", "Neues Gerät sieht denselben Eintrag")
s, _ = call("saveVote", {"doc": {"alias": "Bea", "plans": {PID: entry("NW")}}}, bea2); check(s == 200, "Neues Gerät kann den Eintrag ändern")
s, r = call("sync", {"plans": [PID]}, bea); check(s == 200 and r["votes"][bea["uid"]]["plans"][PID]["state"] == "NW", "Altes Gerät bleibt angemeldet und sieht die Änderung")
s, r = call("redeemLogin", {"token": bea_token}); check(s == 404, "Link funktioniert nur einmal")
s, _ = call("sync", {}, {"uid": bea["uid"], "secret": secrets.token_hex(24)}); check(s == 403, "Falsches Geheimnis wird abgelehnt")

print("Nur der Admin ändert andere")
s, _ = call("saveEntry", {"planId": PID, "uid": admin["uid"], "entry": entry("SN")}, bea2); check(s == 403, "Nicht-Admin: fremden Eintrag ändern → 403")
s, _ = call("deleteEntry", {"planId": PID, "uid": admin["uid"]}, bea2); check(s == 403, "Nicht-Admin: fremden Eintrag löschen → 403")
s, _ = call("saveGuest", {"id": "kind" + tag, "doc": {"planId": PID, "name": "Beas Kind", **entry()}}, bea2); check(s == 200, "Mitglied mit Adresse trägt weitere Person ein (Familie)")
s, r = call("sync", {"plans": [PID]}, bea); check(r["guests"].get("kind" + tag, {}).get("addedBy") == bea["uid"], "… gehört Bea, auch auf dem anderen Gerät")
s, _ = call("saveGuest", {"id": "kind" + tag, "doc": {"planId": PID, "name": "Beas Kind", **entry("HE")}}, bea); check(s == 200, "Bea ändert sie auf dem ersten Gerät")
s, _ = call("saveGuest", {"id": "kind" + tag, "doc": {"planId": PID, "name": "Gekapert", **entry()}}, eve); check(s == 403, "Andere dürfen sie nicht ändern")
s, _ = call("deleteGuest", {"id": "kind" + tag}, eve); check(s == 403, "… und nicht entfernen")
s, _ = call("saveGuest", {"id": "kind" + tag, "doc": {"planId": PID, "name": "Beas Kind", **entry("BY")}}, admin); check(s == 200, "Admin darf sie ändern")
s, r = call("sync", {"plans": [PID]}, bea); check(r["guests"]["kind" + tag].get("addedBy") == bea["uid"], "… sie bleibt Beas Person")
s, _ = call("saveGuest", {"id": "gast" + tag, "doc": {"planId": PID, "name": "Gast"}}, person()); check(s in (403, 422), "Ohne Adresse niemanden eintragen")
s, _ = call("personLink", {"planId": PID, "target": "u:" + admin["uid"]}, bea2); check(s == 403, "Nicht-Admin: persönlichen Link holen → 403")
s, _ = call("savePlan", {"plan": {"id": PID, "name": "Gekapert", "year": 2027}}, bea2); check(s == 403, "Nicht-Admin: Plan ändern → 403")
s, _ = call("deletePlan", {"id": PID}, bea2); check(s == 403, "Nicht-Admin: Plan löschen → 403")
s, r = call("sync", {"plans": [PID]}, admin); check(r["votes"][admin["uid"]]["plans"][PID]["state"] == "BY", "Admin-Eintrag unverändert")

print("Neu anfordern: unbekannte Adresse")
reset_rate(); before = mails()
s1, r1 = call("requestLogin", {"email": f"niemand-{tag}@example.org"})
s2, r2 = call("requestLogin", {"email": B_MAIL})
check(s1 == s2 == 200 and r1 == r2 == {"ok": True}, "Gleiche Antwort für unbekannte und bekannte Adresse")
m = new_mail(before)
check(len(m) == 1 and B_MAIL in m[0], "Nur an die bekannte Adresse geht eine Mail")
s, _ = call("requestLogin", {"email": "keine-adresse"}); check(s == 400, "Ungültige Adresse → 400")

print("Ratenlimit")
reset_rate()
codes = [call("requestLogin", {"email": f"rl-{tag}@example.org"})[0] for _ in range(4)]
check(codes == [200, 200, 200, 429], f"Pro Adresse 3 pro Stunde ({codes})")
reset_rate()
codes = [call("requestLogin", {"email": f"ip{i}-{tag}@example.org"})[0] for i in range(11)]
check(codes[:10] == [200] * 10 and codes[10] == 429, f"Pro IP 10 pro Stunde ({codes.count(200)}× 200, dann {codes[10]})")
s, _ = call("setEmail", {"email": f"x-{tag}@example.org"}, bea); check(s == 429, "Ratenlimit gilt auch beim Hinterlegen")

print("Admin holt seinen Zugang zurück")
reset_rate(); before = mails()
call("requestLogin", {"email": A_MAIL.title()})
m = new_mail(before); check(len(m) == 1 and links(m[0]), "Mail an den Admin")
s, r = call("redeemLogin", {"token": links(m[0])[0] if m and links(m[0]) else ""}, person())
admin2 = {"uid": r.get("uid", ""), "secret": r.get("secret", "")}
check(s == 200 and admin2["uid"] == admin["uid"], "Neuer Browser ist wieder der Admin")
check(r.get("prevHasPlans") is False, "Frischer Browser ohne Pläne: keine Rückfrage nötig")
s, _ = call("savePlan", {"plan": {"id": PID, "name": f"Sommer {tag}", "year": 2027, "maxAbsent": 2}}, admin2); check(s == 200, "Admin darf den Plan wieder ändern")
s, _ = call("saveEntry", {"planId": PID, "uid": bea["uid"], "entry": entry("BE")}, admin2); check(s == 200, "Admin darf Beas Eintrag ändern")

print("Admin ohne eigenen Eintrag, mehrere Zugänge zu einer Adresse")
reset_rate()
cara, cara_phone = person(), person()
PID2 = "zwei" + tag
s, _ = call("setEmail", {"email": f"cara-{tag}@example.org", "planId": PID2}, cara); check(s == 200, "Ersteller ohne Eintrag hinterlegt Adresse")
call("savePlan", {"plan": {"id": PID2, "name": f"Hütte {tag}", "year": 2027}}, cara)
call("setEmail", {"email": f"cara-{tag}@example.org"}, cara_phone)
call("saveVote", {"doc": {"alias": "Cara", "plans": {PID: entry()}}}, cara_phone)
before = mails(); call("requestLogin", {"email": f"cara-{tag}@example.org"})
m = new_mail(before)
check(len(m) == 1 and len(links(m[0])) == 2 and f"Hütte {tag}" in m[0] and f"Sommer {tag}" in m[0], "Eine Mail nennt beide Zugänge mit ihren Plänen")
s, r = call("redeemLogin", {"token": links(m[0])[0]}, bea)
check(s == 200 and r.get("prevHasPlans") is True, "Browser, der schon jemand anderes mit Plänen ist: Rückfrage-Hinweis")

print("Abgelaufene Links")
reset_rate(); before = mails(); call("requestLogin", {"email": B_MAIL}); m = new_mail(before)
with sqlite3.connect(DB) as c: c.execute("UPDATE login_tokens SET expires_at = 0 WHERE uid = ?", (bea["uid"],))
s, _ = call("redeemLogin", {"token": links(m[0])[0] if m else ""}); check(s == 404, "Abgelaufener Link → 404")
with sqlite3.connect(DB) as c:
    left = c.execute("SELECT expires_at - strftime('%s','now') FROM login_tokens ORDER BY expires_at DESC LIMIT 1").fetchone()[0]
check(6 * 86400 < left <= 7 * 86400, "Neue Links gelten 7 Tage")

print("Adresse ändern und löschen")
reset_rate()
before = mails(); call("requestLogin", {"email": B_MAIL}); m = new_mail(before)
old_link = links(m[0])[0] if m and links(m[0]) else ""
check(bool(old_link), "Anmeldelink an die bisherige Adresse unterwegs")
B2 = f"bea-neu-{tag}@example.org"
s, r = call("setEmail", {"email": B2}, bea); check(s == 200 and r.get("email") == B2, "Bea ändert ihre Adresse (ersetzt die alte)")
s, r = call("sync", {}, bea); check(r.get("email") == B2, "sync zeigt die neue Adresse")
before = mails(); call("requestLogin", {"email": B_MAIL}); check(not new_mail(before, 1.0), "Alte Adresse bekommt keine Mail mehr")
s, _ = call("redeemLogin", {"token": old_link}, person()); check(s == 404, "Anmeldelink an die alte Adresse gilt nach dem Ändern nicht mehr")
before = mails(); call("requestLogin", {"email": B2}); m = new_mail(before)
open_link = links(m[0])[0] if m and links(m[0]) else ""
s, r = call("setEmail", {"email": ""}, bea); check(s == 200 and r.get("email") is False, "Eingetragen in fremdem Plan: Adresse lässt sich trotzdem löschen")
s, _ = call("redeemLogin", {"token": open_link}, person()); check(bool(open_link) and s == 404, "Nach dem Entfernen gilt auch ein offener Anmeldelink nicht mehr")
s, r = call("sync", {}, bea); check(r.get("email") is False, "sync: keine Adresse mehr")
s, r = call("setEmail", {"email": B2}, bea); check(s == 200, "… und wieder hinterlegen")
s, _ = call("saveVote", {"doc": {"alias": "Bea", "plans": {}}}, bea); check(s == 200, "Bea verlässt ihren einzigen Plan")
with sqlite3.connect(DB) as c: n = c.execute("SELECT COUNT(*) FROM emails WHERE uid = ?", (bea["uid"],)).fetchone()[0]
check(n == 1, "Ihre eingetragene Person ist noch da → Adresse bleibt")
s, _ = call("deleteGuest", {"id": "kind" + tag}, bea); check(s == 200, "Bea entfernt ihre Person")
call("saveVote", {"doc": {"alias": "Bea", "plans": {}}}, bea)
with sqlite3.connect(DB) as c: n = c.execute("SELECT COUNT(*) FROM emails WHERE uid = ?", (bea["uid"],)).fetchone()[0]
check(n == 0, "In keinem Plan mehr → Adresse mitgelöscht")
call("setEmail", {"email": f"eve-{tag}@example.org"}, eve)
call("saveVote", {"doc": {"alias": "Eve", "plans": {PID: entry()}}}, eve)
s, _ = call("deleteEntry", {"planId": PID, "uid": eve["uid"]}, admin); check(s == 200, "Admin entfernt Eve")
with sqlite3.connect(DB) as c: n = c.execute("SELECT COUNT(*) FROM emails WHERE uid = ?", (eve["uid"],)).fetchone()[0]
check(n == 0, "Vom Admin entfernt und in keinem Plan mehr → Adresse mitgelöscht")
call("deletePlan", {"id": PID2}, cara)
with sqlite3.connect(DB) as c:
    n1 = c.execute("SELECT COUNT(*) FROM emails WHERE uid = ?", (cara["uid"],)).fetchone()[0]
    n2 = c.execute("SELECT COUNT(*) FROM emails WHERE uid = ?", (cara_phone["uid"],)).fetchone()[0]
check(n1 == 0 and n2 == 1, "Plan gelöscht → Adresse des Erstellers weg, die des anderen Zugangs (noch in einem Plan) bleibt")

print(f"\n{passed} ok, {failed} fehlgeschlagen")
sys.exit(1 if failed else 0)
