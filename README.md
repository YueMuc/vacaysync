# VacaySync

Plan vacations together: create a plan, share the link, and everyone enters their preferred dates. Conflicts turn red until everything is green. Live at **https://vacaysync.de** (German and English).

When creating a plan you choose what you are planning for:

- **Team** – take turns being away. Rules: "min. present" and "max. away at the same time". A day is a conflict if too few people are present or too many are away.
- **Friends & family** – go away together. Rules: "min. away together" (empty = everyone who entered something) and "max. away at the same time". A day is a conflict if too few people are free together. Weekends and public holidays count as free.

Each person picks their German state (public holidays, optionally school holidays). When there are conflicts, the app suggests a conflict-free slot of the same length. In friends mode it shortens the period to the shared time if no slot of the same length fits.

## Access and permissions (server mode)

- Every browser gets a random ID with a secret key (localStorage). Whoever creates a plan is its admin: only the admin changes the plan, guests and other people's entries. Everyone else only changes their own entry (enforced in `api.php`).
- **Email:** required when creating a plan (checked by `savePlan`). Optional when joining via the plan link (without an address, the admin sends the personal link) and for added guests. Only people with an address on file can add further people (family); people added earlier stay editable without one. Stored are an HMAC (for lookup) and the address encrypted with AES-256-GCM (`enc`, for sending without asking again); both keys are derived from `vacaysync-data/mail.key` (include it in backups). Users change or remove their own address under "Account & data"; doing so invalidates open sign-in links. Under "People in the list" the admin changes or removes the addresses of people they invited (not the account address of people who joined themselves); the personal link from the earlier email then stops working. Older addresses (HMAC only) get `enc` on the next "request link again". After adding an address, and via "request link by email", users receive an email with a one-time sign-in link (`#login-…`, valid for 7 days). Redeeming it gives the device its own secret (table `devices`). Responses are always identical; limit 3 per address and 10 per IP per hour.
- **Creating a plan:** name and email are required (to recover admin access); `savePlan` does not create a plan without an address. The name is shown to everyone as "Created by …" (`creatorName` in `sync`).
- **Join pop-up:** anyone opening the plan link for the first time (except the admin) gets a pop-up to enter their dates, including "That's me" and "request link again".
- **Several people per email:** people with an address can add more people via "+ Add another person" (guests with `added_by`, schema 6), e.g. their family, at most 20 per list. They edit only those; the admin edits everyone. Signing in again by email brings them back.
- **Limits:** at most 15 people per list (admin, self-joined and added people together; `saveVote` and `saveGuest` reject new ones with 409, existing ones stay editable). At most 3 self-created lists per email address, counted across all accesses with that address (`savePlan`). **Unlock code** (requested from kontakt@vacaysync.de, entered under "Account & data", `redeemCode`): valid once, then belongs to the account (and every access with the same address); own lists then have no limit of 3 and up to 100 people. Only SHA-256 checksums are used, never the codes themselves; they come from a deploy secret (see below), `public/unlock-codes.php` in the repo is empty. Table `unlocks` (schema 7).
- **Deleting (always with confirmation):** people leave a list, or delete their whole account under "My wishes" (`deleteAccount`: entries, added people, own plans, address, devices). The admin removes people under "People in the list". A plan is deleted only after two confirmations (the second one: type the plan name).
- **Resend link:** under "Personal links" the admin resends each person with an address their link at the push of a button (`resendLink`): guests get their `#link-…`, self-joined people a sign-in link. The admin only sees that an address exists (`mail: true`), never the address.
- The sender is `noreply@vacaysync.de` (PHP `mail()`). The local test server writes emails to `<data folder>/mail/*.eml` instead.
- **Invite and "That's me":** when adding a person (guest), or later under "Personal links", the admin can enter their address; they immediately receive their personal link (`#link-…`). Stored as above as HMAC + encrypted address (table `guest_emails`); `sync` only reports `invited: true`. Anyone with the plan link can choose "That's me" for an invited guest and enter an address; if it matches, the link goes to exactly that address (response always identical, same rate limit). On redemption the invitation address becomes the person's own.
- Fallbacks without email: access link `#key-…` to copy, personal links from the admin `#link-…`.

## Languages (German/English)

- The UI follows the browser language (de or en, otherwise English). The DE/EN switch at the top remembers the choice (localStorage `vacaysync-lang`) and reloads the page.
- UI strings in the code are German and serve as keys: `t("Text {name}", {name})`, plurals with `tn(n, one, many)`. The English versions live in the `EN` dictionary at the top of `index.html` (including holidays, school holidays, states). If an entry is missing, the text stays German; `tests/ui_lang_test.js` checks this via `MISSING`.
- Every request sends `X-Lang`. `api.php` translates error messages and emails with `tr()` from `public/lang-en.php` and remembers the language per access (`users.lang`, schema 8).
- Emails go out in the recipient's language if known, otherwise in the language of whoever triggers them (e.g. a guest invitation in the admin's language).
- Legal notice and privacy policy stay German.

## Structure

- `public/index.html` – the complete UI (one file, no build). Depending on the environment it stores data:
  - as a claude.ai artifact in its shared database,
  - on your own server via `api.php`,
  - otherwise only locally in the browser (preview).
- `public/api.php` – small API with SQLite. The database lives outside the web folder in `../vacaysync-data/`.
- `public/impressum.html`, `public/datenschutz.html` – legal pages (German).

## Running locally

```bash
VACAYSYNC_DATA=.localdata php -S 127.0.0.1:8787 -t public
```

Tests (against the running local server):

```bash
python3 tests/api_email_test.py      # API: email, sign-in links, permissions, rate limit
node tests/ui_email_test.js          # UI with Playwright
python3 tests/api_invite_test.py     # API: invite by email, "That's me"
node tests/ui_invite_test.js         # UI: invite, "That's me"
python3 tests/api_delete_test.py     # API: delete account, remove people
node tests/ui_delete_test.js         # UI: deleting with confirmations
node tests/ui_demo_test.js           # UI: demo, back/forward, logo
python3 tests/api_limits_test.py     # API: 15 people per list, 3 lists per address
node tests/ui_limits_test.js         # UI: full list, fourth list
node tests/ui_lang_test.js           # Languages: detection, switch, dates, emails
```

## Releases and deployment

Commits follow [Conventional Commits](https://www.conventionalcommits.org/) on `main`:

- `fix: …` → patch version, `feat: …` → minor version, `feat!: …` → major version.
- [release-please](https://github.com/googleapis/release-please) keeps a release PR with the changelog up to date.
- Merging the release PR creates a GitHub release, and the workflow uploads `public/` to the web space behind vacaysync.de.

Manual upload without a release: workflow "Release & Deploy" → *Run workflow*.

Required repository secrets (environment `production`): `IONOS_SSH_KEY`, `IONOS_KNOWN_HOSTS`, `IONOS_USER`, `IONOS_HOST`, and `UNLOCK_CODE_HASHES` (one SHA-256 checksum per line). The repository itself holds no credentials, and `public/unlock-codes.php` is empty; the deploy writes it from the secret.

Earlier versions are summarized in [CHANGELOG.md](CHANGELOG.md). Code comments and UI string keys from before the move to this repository are German.
