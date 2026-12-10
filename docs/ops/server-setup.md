# Setting up a server (audit G-65)

A fresh Ubuntu VPS becomes a TastyLife host with one command, the same way
every time, so a lost server can be replaced in minutes and no setting lives
only in someone's memory. The playbook is in `deploy/ansible/`, checked by
`ansible-lint` in CI, and safe to re-run: a second run changes nothing.

## What it sets up

| Role | What |
|---|---|
| `base` | Packages (incl. `age`, `rclone`, the PostgreSQL client), UTC time, a 2 GB swap file, kernel network hardening, **automatic security updates** daily with a restart at 04:00 UTC when needed (Docker excluded: it is updated deliberately), journal kept 30 days |
| `users` | One account per person with their SSH key and sudo; nobody else. People in `tastylife_removed_admins` are deleted. Optionally a `deploy` account whose key can only start a staging release |
| `ssh` | Keys only: no passwords, no root sign-in, 3 attempts, idle sessions closed, only the team's group may sign in |
| `firewall` | ufw: in, only SSH (rate-limited, or from listed addresses), 80, 443 and 443/udp; everything else refused |
| `fail2ban` | Addresses that fail SSH sign-in 5 times in 10 minutes are shut out for an hour, longer each time (up to a week) |
| `docker` | Docker Engine and compose from Docker's repository; container logs rotated (10 MB × 5); `no-new-privileges`; weekly removal of unused images |
| `tastylife` | `/opt/tastylife`, private folders for settings and keys, backup folders, `sops`, the **nightly backup cron** (02:30 UTC; staging 03:30), rotation of `/var/log/tastylife-*.log`, and the `tl` command for everyone |

Docker publishes container ports past ufw. Only Caddy publishes any (80,
443) and Grafana binds to 127.0.0.1 only; `deploy/tests/compose-test.sh`
fails CI if anything else ever publishes a port.

## Run it

On your laptop (Python 3):

```bash
pip install ansible-core
cd deploy/ansible
ansible-galaxy collection install -r requirements.yml
cp inventory.example.yml inventory.yml       # not committed: names the servers
# fill in: the server address, tastylife_admins with each person's public key
ansible-playbook -i inventory.yml site.yml --check --diff     # what it would change
ansible-playbook -i inventory.yml site.yml
```

The first run signs in as `root` (or the provider's first user). It refuses
to switch root sign-in off until at least one person is listed. Afterwards
set `ansible_user` to your own account.

One part only: `--tags firewall` (or `users`, `ssh`, `docker`, ...).

## After the playbook

1. Copy the code to `/opt/tastylife` (`deploy/README.md`, "Update the server"),
   or for staging clone it ([staging.md](staging.md)).
2. Create `deploy/.env` from `deploy/.env.example`, mode 600, or the SOPS
   file ([secrets.md](secrets.md)).
3. `deploy/release.sh <name>`.
4. Off-site backups: fill in `BACKUP_AGE_RECIPIENTS` and `BACKUP_S3_*`
   ([disaster-recovery.md](disaster-recovery.md)), then run
   `deploy/backup.sh` once by hand and the drill.
5. Monitoring: `COMPOSE_PROFILES=monitoring`, `METRICS_TOKEN`, an alert
   receiver, release again ([monitoring.md](monitoring.md)).
6. The external uptime check ([slo.md](slo.md)).
7. The admin VPN: `vpn` in `COMPOSE_PROFILES`, release, then a device for
   each administrator ([admin-vpn.md](admin-vpn.md)).

## Signing in afterwards

```bash
ssh <you>@<server>
tl ps                       # alias for sudo /opt/tastylife/deploy/tl
ssh -L 3001:127.0.0.1:3001 <you>@<server>    # then http://localhost:3001 for Grafana
```

rsync to the server as your own user with `--rsync-path="sudo rsync"`
(root sign-in is off).
