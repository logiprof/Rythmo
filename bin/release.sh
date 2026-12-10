#!/usr/bin/env bash
# Publie une nouvelle version de Rythmo.
#   bin/release.sh 0.2.0
# 1. met le numéro de version dans rythmo.php ;
# 2. vérifie qu'une section « ## 0.2.0 » existe dans CHANGELOG.md ;
# 3. crée le commit et le tag v0.2.0, puis pousse sur GitHub.
# GitHub Actions construit ensuite rythmo.zip et publie la release :
# les sites WordPress la proposent comme mise à jour (et l'installent seuls si c'est activé).
set -euo pipefail

V="${1:-}"
if ! [[ "$V" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]]; then
  echo "Usage : bin/release.sh X.Y.Z" >&2
  exit 1
fi
cd "$(dirname "$0")/.."

if ! grep -q "^## $V\$" CHANGELOG.md; then
  echo "Ajoutez d'abord une section « ## $V » dans CHANGELOG.md." >&2
  exit 1
fi

sed -i.bak -E "s/^( \* Version:[[:space:]]*).*/\1$V/" rythmo.php
sed -i.bak -E "s/define\( 'RYTHMO_VERSION', '[^']+' \);/define( 'RYTHMO_VERSION', '$V' );/" rythmo.php
rm -f rythmo.php.bak

git add -A
git commit -m "Version $V"
git tag "v$V"
git push origin HEAD
git push origin "v$V"
echo "Version $V poussée. La release sera publiée par GitHub Actions dans 1 à 2 minutes."
