#!/usr/bin/env bash
#
# The monitoring account, tastylife_monitor: PostgreSQL's built-in pg_monitor
# role plus read access to the four tables the business dashboards count
# (orders, deliveries, payments, drivers). It cannot read customers, users,
# addresses or anything else, and cannot write. Run by deploy/release.sh when
# the monitoring profile is on; safe to run again (it sets the password from
# MONITOR_DB_PASSWORD each time, which is how that password is rotated).
set -euo pipefail

# shellcheck source=deploy/lib.sh
source "$(dirname "$0")/../lib.sh"
tl_compose_init

password="$(tl_setting MONITOR_DB_PASSWORD)"
[ -n "$password" ] || tl_die "MONITOR_DB_PASSWORD is not set."
if ! [[ "$password" =~ ^[A-Za-z0-9._~-]+$ ]]; then
    tl_die "MONITOR_DB_PASSWORD may use letters, digits and . _ ~ - only (openssl rand -hex 24)."
fi

"${TL_COMPOSE[@]}" exec -T postgres psql -v ON_ERROR_STOP=1 -q -U tastylife -d tastylife <<SQL
do \$\$
begin
    if not exists (select from pg_roles where rolname = 'tastylife_monitor') then
        create role tastylife_monitor login;
    end if;
end
\$\$;
alter role tastylife_monitor with login password '$password' connection limit 3;
grant pg_monitor to tastylife_monitor;
grant connect on database tastylife to tastylife_monitor;
grant usage on schema public to tastylife_monitor;
grant select on orders, deliveries, payments, drivers to tastylife_monitor;
alter role tastylife_monitor set statement_timeout = '5s';
SQL
