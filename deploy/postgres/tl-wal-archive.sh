#!/usr/bin/env bash
#
# PostgreSQL's archive_command (tracker G-68): hands each finished WAL file to
# WAL-G, which encrypts it and puts it in the bucket. A failure makes
# PostgreSQL keep the file and try again; nothing is lost while the bucket is
# unreachable, the disk just fills slowly (pitr.sh check alerts on it).
#
# With point-in-time recovery off, "archived" is answered at once and
# PostgreSQL recycles the file as it would with archiving off.
set -euo pipefail

if ! tl-walg --enabled; then
    exit 0
fi

exec tl-walg wal-push "$1"
