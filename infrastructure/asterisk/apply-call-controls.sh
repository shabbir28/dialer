#!/usr/bin/env bash
# Installs the warm transfer, queue, recording and hold support on the call server. Run as root on the call server
# from this directory, after the matching dialer release is deployed. Safe to run again: every changed file is
# backed up once with a .before-call-controls suffix, and nothing is replaced when it is already current.
set -euo pipefail
here=$(cd "$(dirname "$0")" && pwd)
env_file=/srv/custom-dialer/backend/.env
[[ $EUID -eq 0 ]] || { echo 'Run as root.' >&2; exit 1; }

backup() { [[ -e $1 && ! -e $1.before-call-controls ]] && cp -p "$1" "$1.before-call-controls" || true; }
setenv() { grep -q "^$1=" "$env_file" && sed -i "s|^$1=.*|$1=$2|" "$env_file" || echo "$1=$2" >> "$env_file"; }
ensure_line() { grep -qxF "$2" "$1" || printf '\n%s\n' "$2" >> "$1"; }

# Dialplan, conference profiles and the generated queue/route files
backup /etc/asterisk/extensions_dialer.conf
install -m 0640 -o root -g asterisk "$here/extensions_dialer.conf" /etc/asterisk/extensions_dialer.conf
install -m 0640 -o root -g asterisk "$here/confbridge_dialer.conf" /etc/asterisk/confbridge_dialer.conf

# Hold music that callers hear while they wait in the queues (Asterisk's default class, directory moh): the dialer's
# hold-music clips (backend/resources/hold-music, 16 kHz WAV), installed as wav16 so Asterisk plays them directly.
install -d -m 0755 -o asterisk -g asterisk /var/lib/asterisk/moh
for clip in "$here"/../../backend/resources/hold-music/*.wav; do
  install -m 0644 -o asterisk -g asterisk "$clip" "/var/lib/asterisk/moh/$(basename "${clip%.wav}").wav16"
done
# Debian's Asterisk reads the default class from its data directory (/usr/share/asterisk/moh, the package's GSM files):
# the default class plays the directory above instead.
backup /etc/asterisk/musiconhold.conf
sed -i 's|^directory=moh$|directory=/var/lib/asterisk/moh|' /etc/asterisk/musiconhold.conf
backup /etc/asterisk/confbridge.conf; ensure_line /etc/asterisk/confbridge.conf '#include confbridge_dialer.conf'
[[ -e /var/lib/dialer-asterisk/queues_dialer.conf ]] || install -m 0640 -o www-data -g asterisk /dev/null /var/lib/dialer-asterisk/queues_dialer.conf
backup /etc/asterisk/queues.conf; ensure_line /etc/asterisk/queues.conf '#include /var/lib/dialer-asterisk/queues_dialer.conf'
# Safe Harbor Audio: the dialer writes the files the call server plays to a dropped customer (dialer-autowait); the call server reads them.
install -d -m 2750 -o www-data -g asterisk /var/lib/dialer-asterisk/sounds

# The dialer may start listening to call events, move calls and pause recordings (loopback manager login only)
backup /etc/asterisk/manager_dialer.conf
sed -i 's/^read = .*/read = system,call,agent,user/; s/^write = .*/write = originate,call,system,agent/' /etc/asterisk/manager_dialer.conf

# Recordings: written by Asterisk, readable by the dialer through the asterisk group
install -d -m 0750 -o asterisk -g asterisk /var/spool/asterisk/monitor
usermod -aG asterisk www-data
setenv ASTERISK_RECORDINGS_DIR /var/spool/asterisk/monitor
setenv ASTERISK_QUEUES_FILE /var/lib/dialer-asterisk/queues_dialer.conf
setenv DIALER_VOICE_AGI 127.0.0.1:4574
# The dialplan below contains [dialer-auto-bot]: from now on the dialer may send a campaign's answered calls to its voice bot.
setenv DIALER_BOT_DIALPLAN true
# The dialplan below contains [dialer-xfer-out]: from now on agents may transfer a call to an outside number.
setenv DIALER_XFER_OUT_DIALPLAN true
voice_language=$(ls /usr/share/asterisk/sounds 2>/dev/null | grep -m1 -E '^en(_|$)' || true)
[[ -z $voice_language ]] || setenv DIALER_VOICE_LANGUAGE "$voice_language"

# Services
install -m 0644 "$here/custom-dialer-calls.service" /etc/systemd/system/custom-dialer-calls.service
install -m 0644 "$here/custom-dialer-voice.service" /etc/systemd/system/custom-dialer-voice.service
install -m 0644 "$here/custom-dialer-autodial.service" /etc/systemd/system/custom-dialer-autodial.service
cat > /etc/systemd/system/dialer-asterisk-queues.path <<'U'
[Unit]
Description=Watch the dialer queue members file

[Path]
PathChanged=/var/lib/dialer-asterisk/queues_dialer.conf

[Install]
WantedBy=multi-user.target
U
cat > /etc/systemd/system/dialer-asterisk-queues.service <<'U'
[Unit]
Description=Reload the Asterisk queues after the dialer changes the members

[Service]
Type=oneshot
ExecStart=/usr/sbin/asterisk -rx "module reload app_queue.so"
U
systemctl daemon-reload
systemctl enable --now dialer-asterisk-queues.path custom-dialer-calls custom-dialer-voice custom-dialer-autodial >/dev/null

# Load it all
asterisk -rx 'manager reload' >/dev/null
asterisk -rx 'module reload app_confbridge.so' >/dev/null
asterisk -rx 'module reload app_queue.so' >/dev/null
asterisk -rx 'dialplan reload' >/dev/null
asterisk -rx 'moh reload' >/dev/null
systemctl restart php8.4-fpm custom-dialer-calls custom-dialer-voice custom-dialer-autodial
# Regenerate the DID routes (now with recording) and the queue members from the extension list
SYNC=$(mktemp /tmp/dialer-sync.XXXXXX.php)
cat > "$SYNC" <<'P'
<?php
require '/srv/custom-dialer/backend/vendor/autoload.php';
$app = require '/srv/custom-dialer/backend/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
app(App\Modules\Agents\ExtensionRouting::class)->sync();
echo "routes and queue regenerated\n";
P
chmod 644 "$SYNC"
sudo -u www-data php8.4 "$SYNC"
rm -f "$SYNC"
echo 'Call controls installed.'
