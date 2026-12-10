# The admin console: VPN and allowed addresses

The admin console can suspend restaurants, read drivers' identity papers and
cancel deliveries, so it only opens from networks we trust. This page says
how that works and how to run it day to day.

**Only the admin console is limited.** The restaurant portal, the customer
and driver apps and the API they use work from anywhere, as before.

## How it works, in short

Someone opens the admin console. They are let in if their network address
is one of these:

1. **The admin VPN.** Each administrator's laptop or phone can have the
   WireGuard app with its own key. While it is connected, the console is
   reached through the VPN, and every address the VPN gives out is always
   allowed (`ADMIN_VPN_RANGE`, `10.8.0.0/24` unless changed).
2. **A fixed address in the server's settings**, such as the office:
   `ADMIN_ALLOWED_IPS` in `deploy/.env`.
3. **An address added in the console**, on the **Network access** page: a
   note saying who or where, and if wanted an end date. Changes there apply
   at once; nothing needs restarting.

Anyone else sees a page saying **"This address isn't allowed"**, with their
address and a **Request access** button (see below).

Behind the scenes: Caddy lets 1 and 2 straight in, even when the API is down.
For any other address it asks the API first (it keeps the list in Redis, so
the answer is quick); the API checks the address again on every admin
request. Caddy always uses the address the connection really came from, so a
browser or script cannot pretend to be somewhere else by sending an
`X-Forwarded-For` header.

## Someone at a different address: "Request access"

For an administrator travelling, or working from home without the VPN:

1. On the "not allowed" page they enter their administrator email and press
   **Request access**. The page answers the same whatever email is typed, so
   it cannot be used to find out who the administrators are.
2. If the email belongs to an active administrator, they get an email with a
   link. It works once, for 15 minutes, and only from the same network.
3. Opening it and pressing **Confirm and send** tells the administrators who
   decide: by email, and with a notice at the top of every console page.
   (They are told only once the link is opened, so a stranger who knows
   someone's email cannot make a fake request appear.)
4. One of them opens **Network access** and chooses **Allow for 24 hours**,
   **Allow for 7 days**, **Allow permanently**, or **Deny**. Approving adds
   that single address to the list with its end date. Nobody can decide on
   their own request. The person is told by email either way.

A request nobody decides on within 24 hours expires. Every step - asking,
confirming, approving, denying, adding, removing, an entry ending - is in the
audit log (console: **Audit**, actions starting `admin_network.`).

"The administrators who decide" are those with the permission
`admin.network.manage`. The administrator role has it.

## The Network access page

- **Requests waiting for a decision**, with the buttons above.
- **Allowed addresses**: the VPN's range and the fixed addresses (shown, but
  changed only in the server's settings), then every address added here with
  who added it and when it ends. **Remove** asks to confirm first.
- Two removals are refused, to avoid locking people out by accident: the last
  entry for the VPN's range, and the entry that is letting *you* in right now.
- A single address (`203.0.113.7`) or a range (`203.0.113.0/24`) can be
  added; ranges wider than a /16 (IPv6: /32) belong in the server's settings.
- Entries past their end date stop working at that moment; every five
  minutes the server also marks them as ended in the list.

## Setting up the VPN on the server (once)

You need: the server set up as in [server-setup.md](server-setup.md) (Ubuntu
22.04 or 24.04 already has WireGuard in its kernel), and `ADMIN_HOST` pointing
at it.

1. In `deploy/.env` (or the SOPS file), add `vpn` to the optional parts:

   ```
   COMPOSE_PROFILES=vpn            # or monitoring,vpn
   ```

   `ADMIN_VPN_RANGE` (default `10.8.0.0/24`) and `WG_PORT` (default `51820`)
   can stay as they are. Pick another range only if `10.8.0.x` is already
   used on your office network. `WG_ENDPOINT` is only needed if devices
   should connect to another name or address than `ADMIN_HOST`.

2. Make sure the server's provider firewall (if it has one, outside the
   server) lets **UDP port 51820** in. The server's own firewall is handled
   by the VPN: it opens that port while it runs and closes it when stopped.
   With Ansible, set `tastylife_vpn_port: 51820` to open it there too.

3. Release as usual: `deploy/release.sh <name>`. The first time, it creates
   the VPN's private key (`WG_SERVER_PRIVATE_KEY`) in `deploy/.env`. With
   SOPS, it stops and asks you to add one instead:
   `openssl rand -base64 32`, then `sops deploy/.env.sops`.

4. Check it runs: `deploy/tl ps vpn` shows it healthy; `deploy/tl logs vpn`
   says "listening on UDP 51820".

5. Set `ADMIN_ALLOWED_IPS` to the office address(es). No office? Set it to
   the VPN's range (`ADMIN_ALLOWED_IPS=10.8.0.0/24`): then only the VPN and
   the addresses added in the console get in. Do not leave it at
   `0.0.0.0/0 ::/0`: that lets everyone in and makes the rest of this page
   do nothing (the console's Network access page says so).

What the VPN lets a connected device reach: the admin console (and the other
TastyLife sites on the same server, which are public anyway) - nothing else.
No SSH, no database, no other person on the VPN; its own firewall rules make
sure of that.

## Adding an administrator's laptop or phone

On the server, as root, from `/opt/tastylife`:

```bash
deploy/vpn/add-user.sh marie-laptop
```

Use one name per device (`marie-laptop`, `marie-phone`): lower-case letters,
digits, `.`, `-`, `_`. It prints:

- the device's **settings** as text, and
- a **QR code**.

Then, on the device, install the free **WireGuard** app (wireguard.com, or
the App Store / Play Store):

- **Phone:** in the app, **+** > **Scan from QR code**, scan the code on
  the server's screen.
- **Laptop:** save the settings text as `tastylife-admin.conf` and, in the
  app, **Import tunnel(s) from file**. To send the file to the person, use
  `--output`: `deploy/vpn/add-user.sh marie-laptop --output /root/marie.conf`
  writes it readable by root only; send it through the password manager, not
  plain email, and delete it afterwards.

Turn the tunnel on and open the admin console as usual. Only the console goes
through the VPN; the rest of the device's internet use is unchanged.

The settings contain the device's private key. The server does not keep it
and cannot show it again: if it is lost, remove the device and add it again.

## Removing someone who leaves

```bash
deploy/vpn/remove-user.sh marie-laptop     # each of their devices
deploy/vpn/remove-user.sh --list           # who has access, last connected
```

The device is cut off at once, even mid-session. Then also, in the console:

- **Accounts**: remove their administrator role or suspend the account;
- **Network access**: remove any address added for them.

And follow "After a person leaves" in [secrets.md](secrets.md).

## Where things are kept

| What | Where | In git? |
|---|---|---|
| The VPN's private key | `WG_SERVER_PRIVATE_KEY` in `deploy/.env` (or `deploy/.env.sops`, encrypted) | No |
| Who has access (each device's public key and address) | `deploy/vpn/peers/<name>.conf`, readable by root only | No (`.gitignore`) |
| A device's private key | Only on the device | - |
| Addresses added in the console, requests | The database, with the audit log | - |

`deploy/vpn/peers/` holds public keys only, so it is not secret, but it is
the list of who may connect. The nightly backup keeps a copy beside the
database dump (`tastylife-vpn-peers-<date>.tar.gz`, on the server only; the
VPN's own key travels with the settings). Change it with the scripts, which
apply the change straight away, rather than by hand.

To restore it on a rebuilt server: unpack it into `deploy/vpn/`
(`tar -xzf ... -C deploy/vpn`), restore the settings (they hold
`WG_SERVER_PRIVATE_KEY`), and start the VPN; every device then connects as
before. Without the settings' key, every device has to be added again.

## Problems

- **"This address isn't allowed" while on the VPN.** The device's DNS must be
  the VPN's (the settings' `DNS =` line): check the tunnel is on, then
  `deploy/tl logs vpn`. On the device, the admin console's name should
  resolve to `10.8.0.1`.
- **The VPN does not start: "DOCKER-USER firewall chain was not found".**
  Docker is running with its firewall rules switched off, or with its newer
  nftables mode; the VPN needs Docker's usual iptables rules.
- **Locked out of the console entirely.** From the server: put your address
  in `ADMIN_ALLOWED_IPS` in `deploy/.env` and run
  `deploy/tl up -d --no-deps caddy app` (or connect to the VPN).
- **Removing an entry is refused.** Read the message: it is the last entry
  for the VPN, or the one letting you in now. Add the replacement first.

## Kubernetes

On Kubernetes ([kubernetes.md](kubernetes.md)) only the fixed ranges apply,
through the ingress (`ingress.adminAllowedSourceRanges`). The VPN container,
the Network access list and "Request access" are part of the single-server
set-up (Caddy and Docker Compose): running WireGuard in a cluster needs a
UDP load balancer and node-level network rights that depend on the cluster,
so it is out of scope for the chart. Put the cluster's admin ingress behind
the office or a VPN of your cloud provider instead.

## Tests

- `apps/api/tests/Feature/Api/Admin/AdminNetworkAccessTest.php`: the check
  (allowed, refused, VPN, fixed, ended, cache), made-up forwarded addresses,
  the admin API's own check, the list, permissions, "Request access" from
  start to end, audit entries.
- `apps/admin/test/network.test.tsx`: the Network access page and its notice.
- `deploy/tests/vpn-test.sh`: adding and removing devices.
- `deploy/tests/caddy-test.sh`, `deploy/tests/compose-test.sh`: the edge and
  the compose files (in CI, which has Docker).
