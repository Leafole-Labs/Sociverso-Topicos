#!/usr/bin/env sh
# Leafole Social - build entry point (Linux/Unix)
# Logic is implemented in Python. This script only forwards arguments.
#
# Planned usage:
#   ./build.sh topicos-k
#   ./build.sh topicos-a
#   ./build.sh all

set -eu

if command -v python3 >/dev/null 2>&1; then
    exec python3 build.py "$@"
fi

if command -v python >/dev/null 2>&1; then
    exec python build.py "$@"
fi

echo "Error: Python 3 was not found. Install Python 3 to run the build." >&2
exit 1
