#!/usr/bin/env bash
# Read-only audit. Changes nothing. Run on the server as a user allowed to run sudo nginx -T.
set -u
echo "== nginx version";  nginx -v 2>&1
echo "== syntax";          sudo nginx -t 2>&1
echo "== duplicate server_name (value, count)"
sudo nginx -T 2>/dev/null | grep -E '^\s*server_name ' | sed -E 's/^\s*server_name\s+//; s/;.*//' | tr ' ' '\n' | grep -v '^$' | sort | uniq -d
echo "== where each duplicate is defined"
sudo nginx -T 2>/dev/null | grep -E '^# configuration file|^\s*server_name ' | grep -B1 server_name
echo "== rate limiting"
sudo nginx -T 2>/dev/null | grep -E 'limit_req_zone|limit_conn_zone|limit_req |limit_conn ' || echo "none configured"
echo "== fail2ban jails";  sudo fail2ban-client status 2>&1
