# Site IP access

Super Admin manages one site-wide policy under **Security** in the sidebar. The initial policy is off. Add the public addresses used by your office, VPN and API clients, click **Allow my IP**, select **Restrict access to listed IPs**, then **Save changes**. Changes apply to the next request, including existing sessions. Users still sign in with their normal permissions. People on a blocked network need an administrator on an allowed network to enroll them.

Each entry is one IPv4 or IPv6 address. The form accepts up to 128. A shared office NAT appears as one address. IPv4 and IPv6 egress addresses can differ. The server normalizes equivalent addresses, prevents the editor from locking out their current IP and rejects concurrent edits based on a stale revision.

## Connect the public ingress

1. Apply the PostgreSQL migration before activating the application release. The forward migration creates a disabled policy. Laravel reads the committed policy on each API request. Health and readiness retain their existing probe access.
2. Include the Nginx snippet at the HTTPS **server** level so HTML, static files and WebSocket upgrades inherit the policy. Match the PHP-FPM socket and release path to the existing API handler. Set `auth_request off;` in the Laravel `/api/v1/` location, which enforces the policy directly. Keep the HTTP ACME challenge on its current renewal path. [Nginx snippet](../infrastructure/nginx/custom-dialer-network-access.conf) · [Nginx auth_request](https://nginx.org/en/docs/http/ngx_http_auth_request_module.html)
3. A direct public Nginx listener supplies its client socket address as FastCGI `REMOTE_ADDR`. Behind a gateway, have the gateway overwrite `X-Real-IP` with the verified client address. At the origin, set `set_real_ip_from` to the gateway's exact address and use `real_ip_header X-Real-IP;`. Restrict direct origin access to that gateway. Laravel ignores forwarding headers. Confirm that **Your current IP** changes when visiting from two independent networks before enabling the policy. Allowing a shared proxy address would admit everyone behind it. [Nginx real IP configuration](https://nginx.org/en/docs/http/ngx_http_realip_module.html)
4. Run `nginx -t`, then reload the approved configuration. On an isolated site, verify the sign-in page, API and a new WebSocket handshake from an allowed network. Verify HTTP 404 Not Found from an excluded network (the site answers as if it were not there). Confirm that the internal subrequest URI cannot be requested externally. Configure any shared upstream cache to recheck access before serving application responses. Keep Reverb and browser phone WebSocket listeners behind the same gate. Existing sockets are checked on their next handshake.

## Access link

A network outside the allowlist gets 404 Not Found for every page. To let a new network in without a computer that is already allowed, a Super Admin makes an **access link** on the Security page (**Create link**, **Copy link**). Opened from the new network, the link shows a small sign-in form. Only a Super Admin's email and password are accepted. The form asks for a two-step code only from a Super Admin who has two-step sign-in on. That network is then added to the allowlist for good, with the note "Access link · <name> · <time>", and the page opens the sign-in page after five seconds. A wrong token returns the same plain 404 as a hidden page. Each network gets five tries every 15 minutes, and all networks together get 30. **New link** replaces the link and the old one stops working. **Turn off** removes it. The Nginx snippet serves `/access/` to every network.

## Recover after an IP change

From the release's `backend` directory, an authorized server operator can add the Super Admin's verified new address. Replace the example with that address. The command keeps enforcement active and records the action in the audit log. If the list is full, add `--replace=<obsolete-address>`.

```sh
sudo -u www-data php artisan security:allow-ip 203.0.113.10
```
