#!/usr/bin/env bash
# Installs the trunk allowlist helper on the call server. Run as root, from this directory, after the matching dialer
# release is deployed. Safe to run again. It only changes: the generated files, one include line in pjsip_dialer.conf,
# the helper /usr/local/sbin/dialer-trunk-allow and a systemd path unit that runs it when the dialer rewrites the list.
set -euo pipefail
here=$(cd "$(dirname "$0")" && pwd)
env_file=/srv/custom-dialer/backend/.env
dir=/var/lib/dialer-asterisk
[[ $EUID -eq 0 ]] || { echo 'Run as root.' >&2; exit 1; }
setenv() { grep -q "^$1=" "$env_file" && sed -i "s|^$1=.*|$1=$2|" "$env_file" || echo "$1=$2" >> "$env_file"; }

[[ -e $dir/pjsip_trunks.conf ]] || install -m 0640 -o www-data -g asterisk /dev/null $dir/pjsip_trunks.conf
[[ -e $dir/trunk_allow.txt ]] || install -m 0640 -o www-data -g asterisk /dev/null $dir/trunk_allow.txt
[[ -e /etc/asterisk/pjsip_dialer.conf.before-trunks ]] || cp -p /etc/asterisk/pjsip_dialer.conf /etc/asterisk/pjsip_dialer.conf.before-trunks
grep -qxF "#include $dir/pjsip_trunks.conf" /etc/asterisk/pjsip_dialer.conf || printf '\n#include %s/pjsip_trunks.conf\n' "$dir" >> /etc/asterisk/pjsip_dialer.conf
setenv ASTERISK_TRUNKS_PJSIP_FILE $dir/pjsip_trunks.conf
setenv ASTERISK_TRUNKS_ALLOW_FILE $dir/trunk_allow.txt

install -m 0750 -o root -g root "$here/dialer-trunk-allow" /usr/local/sbin/dialer-trunk-allow
cat > /etc/systemd/system/dialer-trunk-allow.path <<'U'
[Unit]
Description=Watch the dialer trunk address list

[Path]
PathChanged=/var/lib/dialer-asterisk/trunk_allow.txt

[Install]
WantedBy=multi-user.target
U
cat > /etc/systemd/system/dialer-trunk-allow.service <<'U'
[Unit]
Description=Open the firewall and PJSIP for the dialer's IP allowlist trunks

[Service]
Type=oneshot
ExecStart=/usr/local/sbin/dialer-trunk-allow
U
# Safety net: the helper also runs every two minutes, so a missed change on the list is corrected by itself.
cat > /etc/systemd/system/dialer-trunk-allow.timer <<'U'
[Unit]
Description=Re-check the dialer trunk firewall rules

[Timer]
OnBootSec=60
OnUnitActiveSec=120
Unit=dialer-trunk-allow.service

[Install]
WantedBy=timers.target
U
systemctl daemon-reload
systemctl enable --now dialer-trunk-allow.path dialer-trunk-allow.timer >/dev/null
echo 'Installed. Now run: cd /srv/custom-dialer/backend && sudo -u www-data php artisan config:clear && sudo -u www-data php artisan dialer:sync-trunks'
