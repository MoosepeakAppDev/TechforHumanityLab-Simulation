#!/usr/bin/env bash
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "$0")/.." && pwd)"
TARGET_DIR="${1:-$ROOT_DIR}"

mkdir -p "$TARGET_DIR"
cp -R "$ROOT_DIR"/. "$TARGET_DIR"/ 2>/dev/null || true

echo "Project copied to $TARGET_DIR"
echo "Next steps:"
echo "1. Create the MySQL database and user using the SQL in README.md"
echo "2. Point your Virtualmin site document root at this directory"
echo "3. Ensure PHP and Apache are enabled"
