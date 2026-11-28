# VacaySync

Urlaub gemeinsam abstimmen: Plan anlegen, Link teilen, alle tragen ihre Wunschtermine ein. Konflikte werden rot, bis alles grün ist. Live unter **https://vacaysync.de**.

Beim Anlegen wählt ihr, wofür ihr plant:

- **Team** – Urlaub abwechselnd. Regeln: „mind. anwesend“ und „max. gleichzeitig weg“. Ein Tag ist ein Konflikt, wenn zu wenige da oder zu viele weg wären.
- **Freunde & Familie** – Urlaub zusammen. Regeln: „mind. zusammen weg“ (leer = alle, die etwas eingetragen haben) und „max. gleichzeitig weg“. Ein Tag ist ein Konflikt, wenn zu wenige gemeinsam frei haben. Wochenenden und Feiertage zählen als frei.

Jede Person wählt ihr Bundesland (Feiertage, optional Schulferien). Bei Konflikten schlägt die App eine konfliktfreie Lage gleicher Länge vor. Im Freunde-Modus kürzt sie den Zeitraum auf die gemeinsame Zeit, wenn keine gleich lange Lage passt.

## Zugang und Rechte (Server-Modus)

- Jeder Browser bekommt eine zufällige Kennung mit geheimem Schlüssel (localStorage). Wer einen Plan anlegt, ist dessen Admin: Nur er ändert Plan, Gäste und Einträge anderer. Alle anderen ändern nur ihren eigenen Eintrag (geprüft in `api.php`).
- **E-Mail:** Pflicht beim Anlegen eines Plans (`savePlan` prüft das). Freiwillig beim Selbst-Eintragen über den Plan-Link (ohne Adresse schickt der Admin den persönlichen Link) und für eingetragene Gäste. Neue Personen (Familie) trägt nur ein, wer eine Adresse hinterlegt hat; bisher eingetragene bleiben auch ohne Adresse bearbeitbar. Gespeichert werden ein HMAC (Suche) und die Adresse AES-256-GCM-verschlüsselt (`enc`, zum Verschicken ohne erneute Eingabe); beide Schlüssel leiten sich aus `vacaysync-data/mail.key` ab (gehört zur Sicherung). Die eigene Adresse steht unter „Konto & Daten“ und lässt sich dort jederzeit ändern oder entfernen; dabei werden offene Anmeldelinks ungültig. Der Admin ändert oder entfernt unter „Personen in der Liste“ die Adressen der Personen, die er eingeladen hat (nicht die Konto-Adresse selbst eingetragener Personen); der persönliche Link aus der früheren Mail gilt dann nicht mehr. Ältere Adressen (nur HMAC) bekommen `enc` beim nächsten „Link neu anfordern“. Nach dem Hinterlegen und über „Link per E-Mail neu anfordern“ kommt eine Mail mit Einmal-Anmeldelink (`#login-…`, 7 Tage gültig). Beim Einlösen bekommt das Gerät ein eigenes Geheimnis (Tabelle `devices`). Antwort auf Anfragen ist immer gleich; Limit 3 pro Adresse und 10 pro IP und Stunde.
- **Plan anlegen:** Name und E-Mail sind Pflicht (Wiederherstellung des Admin-Zugangs); `savePlan` legt ohne Adresse keinen neuen Plan an. Der Name steht für alle als „Erstellt von …“ (`creatorName` in `sync`).
- **Eintragen als Pop-up:** Wer den Plan-Link zum ersten Mal öffnet (nicht der Admin), bekommt das Eintragen als Pop-up, darin auch „Das bin ich“ und „Link neu anfordern“.
- **Mehrere Personen pro E-Mail:** Eingetragene mit Adresse tragen über „+ Weitere Person eintragen“ weitere Personen ein (Gäste mit `added_by`, Schema 6), z. B. ihre Familie, höchstens 20 pro Liste. Sie bearbeiten nur diese, der Admin alle. Wer sich per E-Mail neu anmeldet, hat sie wieder.
- **Limits:** Höchstens 15 Personen pro Liste (Admin, Selbst-Eingetragene und Eingetragene zusammen; `saveVote` und `saveGuest` lehnen neue mit 409 ab, Bestehende bleiben änderbar). Höchstens 3 selbst angelegte Listen pro E-Mail-Adresse, gezählt über alle Zugänge mit dieser Adresse (`savePlan`). **Freischalt-Code** (bei kontakt@vacaysync.de anzufordern, eingeben unter „Konto & Daten“, `redeemCode`): einmal gültig, gehört danach dem Konto (und allen Zugängen mit derselben Adresse); eigene Listen dann ohne 3er-Grenze und mit bis zu 100 Personen. Im Repo liegen höchstens die SHA-256-Prüfsummen (`public/unlock-codes.php`, in dieser Fassung leer), die Codes selbst nie. Tabelle `unlocks` (Schema 7).
- **Löschen (immer mit Rückfrage):** Personen tragen sich aus einer Liste aus oder löschen unter „Meine Wünsche“ ihr ganzes Konto (`deleteAccount`: Einträge, eingetragene Personen, eigene Pläne, Adresse, Geräte). Der Admin entfernt Personen unter „Personen in der Liste“. Einen Plan löscht er nur nach zwei Rückfragen (zweite: Planname eintippen).
- **Link neu schicken:** Der Admin schickt unter „Persönliche Links“ jeder Person mit Adresse ihren Link per Knopfdruck neu (`resendLink`): Gäste bekommen ihren `#link-…`, selbst eingetragene Personen einen Anmeldelink. Der Admin sieht nur, dass eine Adresse da ist (`mail: true`), nie die Adresse.
- Absender ist `noreply@vacaysync.de` (PHP `mail()` auf IONOS). Der lokale Testserver schreibt Mails stattdessen nach `<Datenordner>/mail/*.eml`.
- **Einladen und „Das bin ich“:** Der Admin kann beim Eintragen einer Person (Gast) oder später unter „Persönliche Links“ ihre Adresse angeben; sie bekommt sofort ihren persönlichen Link (`#link-…`). Gespeichert wird wie oben HMAC + verschlüsselte Adresse (Tabelle `guest_emails`), `sync` meldet nur `invited: true`. Wer den Plan-Link hat, kann bei einem eingeladenen Gast „Das bin ich“ wählen und eine Adresse eingeben; passt sie, geht der Link an genau diese Adresse (Antwort immer gleich, gleiches Ratenlimit). Beim Einlösen wird die Einladungs-Adresse die eigene.
- Rückfälle ohne E-Mail: Zugangslink `#key-…` zum Kopieren, persönliche Links vom Admin `#link-…`.

## Sprachen (Deutsch/Englisch)

- Die Oberfläche nimmt die Browsersprache (de oder en, sonst Englisch). Der Umschalter DE/EN oben merkt die Wahl (localStorage `vacaysync-lang`) und lädt die Seite neu.
- Texte im Code sind deutsch und dienen als Schlüssel: `t("Text {name}", {name})`, Mehrzahl mit `tn(n, eins, mehrere)`. Die englischen Fassungen stehen im Wörterbuch `EN` am Anfang von `index.html` (auch Feiertage, Ferien, Bundesländer). Fehlt ein Eintrag, bleibt der Text deutsch; `tests/ui_lang_test.js` prüft das über `MISSING`.
- Jede Anfrage schickt `X-Lang`. `api.php` übersetzt Fehlermeldungen und Mails mit `tr()` aus `public/lang-en.php` und merkt sich die Sprache je Zugang (`users.lang`, Schema 8).
- Mails gehen in der Sprache des Empfängers, wenn bekannt, sonst in der Sprache dessen, der sie auslöst (z. B. Einladung eines Gastes in der Sprache des Admins).
- Impressum und Datenschutz bleiben deutsch.

## Aufbau

- `public/index.html` – die komplette Oberfläche (eine Datei, kein Build). Speichert je nach Umgebung:
  - als claude.ai-Artifact in dessen geteilter Datenbank,
  - auf dem eigenen Server über `api.php`,
  - sonst nur lokal im Browser (Vorschau).
- `public/api.php` – kleine API mit SQLite. Die Datenbank liegt außerhalb des Web-Ordners in `../vacaysync-data/`.
- `public/impressum.html`, `public/datenschutz.html` – Rechtstexte.

## Lokal starten

```bash
VACAYSYNC_DATA=.localdata php -S 127.0.0.1:8787 -t public
```

Tests (gegen den laufenden lokalen Server):

```bash
python3 tests/api_email_test.py      # API: E-Mail, Anmeldelinks, Rechte, Ratenlimit
node tests/ui_email_test.js          # Oberfläche mit Playwright
python3 tests/api_invite_test.py     # API: Einladen per E-Mail, „Das bin ich“
node tests/ui_invite_test.js         # Oberfläche: Einladen, „Das bin ich“
python3 tests/api_delete_test.py     # API: Konto löschen, Personen entfernen
node tests/ui_delete_test.js         # Oberfläche: Löschen mit Rückfragen
node tests/ui_demo_test.js           # Oberfläche: Demo, Zurück/Vor, Logo
python3 tests/api_limits_test.py     # API: 15 Personen pro Liste, 3 Listen pro Adresse
node tests/ui_limits_test.js         # Oberfläche: volle Liste, vierte Liste
node tests/ui_lang_test.js           # Sprachen: Erkennung, Umschalter, Datum, Mails
```

## Hinweise zu dieser Fassung

Dies ist ein öffentlicher Spiegel des Codes von https://vacaysync.de, ohne Versionsverlauf. Nicht enthalten sind Deploy-Skripte, Zugangsdaten und die Prüfsummen der Freischalt-Codes (`public/unlock-codes.php` ist leer). Die wichtigsten Funktionen stehen in [CHANGELOG.md](CHANGELOG.md).
