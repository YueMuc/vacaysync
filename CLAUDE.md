# VacaySync – working rules

## Language
- Write everything new in **English**: code, comments, documentation, commit messages, PR titles and descriptions.
- Exception: UI strings stay German in the code because they are the translation keys (`t("…")`); add the English version to the `EN` dictionary / `public/lang-en.php`. Legal pages stay German.

## This repository is public
- Never commit secrets: no SSH keys, hosts, passwords, `.env`/`deploy.env`, plaintext unlock codes or their checksums.
- `public/unlock-codes.php` stays empty in the repo. The live checksums come from the `UNLOCK_CODE_HASHES` secret at deploy time. New codes = add their checksums to that secret.

## Releases only when asked
- Build and test changes **locally** first (`VACAYSYNC_DATA=.localdata php -S 127.0.0.1:8787 -t public`).
- Do **not** push to `main`, merge a release PR, run a deploy or republish the claude.ai artifact unless the user explicitly says "release" / "ausliefern".
- Local commits and feature branches are fine; pushing to main and releasing need approval.
- Reason: a push to `main` immediately creates a release PR, and merging it goes live on vacaysync.de.
