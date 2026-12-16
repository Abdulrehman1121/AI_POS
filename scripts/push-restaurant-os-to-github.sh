#!/usr/bin/env bash
set -euo pipefail

# Usage: bash push-restaurant-os-to-github.sh restaurant-os-0.9.3-dev.zip
ZIP_FILE="${1:-restaurant-os-0.9.3-dev.zip}"
REPOSITORY="https://github.com/Abdulrehman1121/AI_POS.git"

for cmd in git unzip mktemp cp; do
  command -v "$cmd" >/dev/null 2>&1 || { echo "Missing command: $cmd" >&2; exit 1; }
done
[[ -f "$ZIP_FILE" ]] || { echo "Archive not found: $ZIP_FILE" >&2; exit 1; }

WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT
unzip -q "$ZIP_FILE" -d "$WORK/source"
[[ -f "$WORK/source/restaurant-os/README.md" ]] || { echo 'Invalid archive layout' >&2; exit 1; }

git clone "$REPOSITORY" "$WORK/repo"
cd "$WORK/repo"
cp -a "$WORK/source/restaurant-os/." .

for file in .env apps/backend/.env apps/frontend/.env; do
  if [[ -f "$file" ]]; then echo "Remove local secret before publishing: $file" >&2; exit 1; fi
done

git add -A
if git diff --cached --quiet; then
  echo 'Nothing changed; repository already matches the source archive.'
  exit 0
fi
git diff --cached --stat
printf '\nReview the staged changes above. Proceed with publishing? [y/N] '
read -r confirm
[[ "$confirm" == y || "$confirm" == Y ]] || { echo 'Cancelled; no push performed.'; exit 1; }
git commit -m 'Import Restaurant OS 0.9.3 development source and deployment infrastructure'
git push origin HEAD:main
printf '\nPublished: https://github.com/Abdulrehman1121/AI_POS\n'
