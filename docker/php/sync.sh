#!/bin/sh
# The clone is mounted at /src: running on a bind mount from Windows makes Symfony's glob discovery skip
# classes. Copy it into the /app volume (vendor/ kept), then run the command there.
set -e
find /app -mindepth 1 -maxdepth 1 ! -name vendor -exec rm -rf {} +
cp -a /src/. /app/
rm -rf /app/.git
exec "$@"
