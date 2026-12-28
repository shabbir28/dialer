# AMDY.IO answering-machine detection (AMD): what it is and how to use it here

Status: **reference only. Nothing has been installed or run.** Checked read-only on the live server on 2026-12-28.

## What the installer does

`installamd-v2.sh` (from `https://download.amdy.io/installamd-v2.sh`, needs an `amd_live_*` API key from app.amdy.io) is written for a **ViciBox/VICIdial** server. As root it:

1. Installs Python 3, pip and the Python packages `amd.py` needs.
2. Downloads `amdy.tar.gz` and checks its sha256 before unpacking into `/var/lib/asterisk/agi-bin/`.
3. Writes the API key to `/etc/amdy/amdy.conf` and `/etc/amdy/api-key` (mode 600).
4. **Edits `/etc/asterisk/extensions.conf` with `sed`** and reloads Asterisk. It adds extension 8370 (normal campaigns) and 8371 (Press-1 campaigns). Both call VICIdial's `VD_amd.agi` and `agi-VDAD_ALL_outbound.agi`, plus `agi://127.0.0.1:4577/call_log`.
5. Registers this server's public IP with your AMDY account.

`--script-only` skips steps 4's dialplan edit and the reload and only installs `amd.py`.

## Why it cannot simply be run on this project's server

| Installer expects | Live server (Asterisk 20.6, Ubuntu) |
|---|---|
| `/usr/src/astguiclient`, `/etc/vicidial` (to detect the ViciBox version) | not present; falls back to "assume ViciBox 9+" |
| `/var/lib/asterisk/agi-bin/` with VICIdial AGI scripts (`VD_amd.agi`, `agi-VDAD_ALL_outbound.agi`) | directory does not exist |
| An `exten => 8369,n,Hangup()` line in `extensions.conf` to anchor the edit | not present, so the `sed` would add nothing |
| VICIdial call-log AGI listening on port 4577 | nothing there |

So on this server the installer would either do nothing useful or leave a half-working install. It also edits `extensions.conf` directly, while this application writes the dialplan itself through `ExtensionRouting::sync()`, which can overwrite hand edits. Both the dialplan and the provider/Asterisk configuration belong to the operators, and this project's rules forbid changing the native dialplan during development. So the installer was **not** run, and no dialplan was touched.

## Step by step: if you run VICIdial/ViciBox (the case the script is for)

1. Get an API key at `https://app.amdy.io/dashboard`.
2. Take a snapshot or copy of `/etc/asterisk/extensions.conf` first (`cp /etc/asterisk/extensions.conf /root/extensions.conf.before-amdy`).
3. Run at a quiet time, as root, with **TLS verification on** (never `curl -k`):
   `curl -fsSL https://download.amdy.io/installamd-v2.sh | bash -s <API_KEY>`
   To read it before running, download it to a file, read it, then `bash installamd-v2.sh <API_KEY>`.
   Useful flags: `-v 8` (force ViciBox version), `--360` (360 package), `--script-only` (no dialplan changes).
4. Check: `grep -n "exten => 837[01]" /etc/asterisk/extensions.conf` shows both extensions, `ls -l /var/lib/asterisk/agi-bin/amd.py` is executable, and the installer printed "Account activated".
5. In VICIdial set the campaign's **Routing Extension** to `8370`. For Press-1 survey campaigns use `8371`, enable the survey Press-1 option and its audio, and leave the AMD Agent Route Options at `HUMAN,HUMAN`.
6. Test with a few synthetic or consented numbers (your own phones), once as a person and once as voicemail, and watch `asterisk -rvvv` for `AMDCAUSE` values. `CONNECTION_ERROR`, `PROCESSING_ERROR`, `FATAL_ERROR`, `NETERR` or `INTERR` fall back to Asterisk's built-in `AMD()`.
7. Roll out to real campaigns only after the test calls behave and the operators and compliance owner have approved.

## Step by step: using AMD with this application's own Asterisk

This application does not run VICIdial, so the VICIdial extensions (8370/8371) do not apply. The safe route is:

1. **Operators** decide whether to use AMDY with `--script-only`, which installs only `amd.py` and its key and leaves the dialplan alone.
2. The dialplan change (calling `EAGI(/var/lib/asterisk/agi-bin/amd.py)` and acting on `${AMDCAUSE}`) is a separate ticket for this project. It has to go through `ExtensionRouting` and the AMD setting on the campaign, never a hand edit of `extensions.conf`, and it needs the consent and suppression rules in M06 to stay fail-closed.
3. Until that ticket exists, the application only records the outcome that agents or the platform report (dispositions such as Answering machine).

## Things to know before running the vendor script anywhere

- It runs as root and pipes from the network. Pin the download to HTTPS, keep TLS verification on, and read it first.
- For ViciBox 7 it downloads wheels with `wget --no-check-certificate`, and for ViciBox 8 it uses `pip --trusted-host`. Both weaken integrity checks; prefer a newer ViciBox or install those packages yourself.
- The API key is stored in plain files under `/etc/amdy` (mode 600). Do not commit it, paste it in tickets, or put it in this repository.
- Caller audio is streamed to `api.amdy.io` for detection, so it counts as a third-party processor of call audio. Compliance should approve it first.
- The pasted copy had broken characters (for example `â€”` where a dash should be). Use the file straight from download.amdy.io, not the pasted text.
