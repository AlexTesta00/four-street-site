#!/usr/bin/env bash
# Dentro il container: copia la repo (montata su /src) nella cartella di lavoro /work, tiene aggiornate le
# dipendenze e lancia il comando. /work è un volume Linux: niente file system di Windows di mezzo, e niente di
# quello che le prove scrivono (vendor, node_modules, build, var, coverage) finisce nella cartella della repo.
#
#   KIT_SYNC=0         non ricopia la repo: il comando vede /work com'era alla fine del giro prima
#   KIT_NODE=1         installa anche i pacchetti npm (npm ci)
#   KIT_COVERAGE=1     accende pcov
#   KIT_WRITE_BACK=1   alla fine riporta nella repo i file che il comando ha cambiato (docker/kit format)
set -euo pipefail

# Cosa non passa fra /src e /work: l'elenco del kit e, se c'è, quello privato di chi lavora (.git/info/exclude).
excludes=(--exclude-from=/usr/local/share/fourstreet/excludes)
if [ -f /src/.git/info/exclude ]; then
  excludes+=(--exclude-from=/src/.git/info/exclude)
fi

if [ "${KIT_SYNC:-1}" = 1 ]; then
  rsync -a --delete --no-owner --no-group --chmod=Du=rwx,Dgo=rx,Fu=rw,Fgo=r "${excludes[@]}" /src/ /work/
fi
cd /work

# Le dipendenze si reinstallano solo quando cambiano i file che le elencano (o la versione di PHP).
stamp() { sha256sum "$@" | sha256sum | cut -c1-16; }

want="$(stamp composer.json composer.lock)-php${PHP_VERSION}"
if [ ! -f vendor/.kit-stamp ] || [ "$(cat vendor/.kit-stamp)" != "$want" ]; then
  composer install --no-interaction --no-progress --prefer-dist >&2
  echo "$want" > vendor/.kit-stamp
fi

if [ "${KIT_NODE:-0}" = 1 ]; then
  want="$(stamp package.json package-lock.json)"
  if [ ! -f node_modules/.kit-stamp ] || [ "$(cat node_modules/.kit-stamp)" != "$want" ]; then
    npm ci --no-audit --no-fund >&2
    echo "$want" > node_modules/.kit-stamp
  fi
fi

if [ "${KIT_COVERAGE:-0}" = 1 ]; then
  export PHP_INI_SCAN_DIR="/usr/local/etc/php/conf.d:/usr/local/etc/php/coverage"
fi

if [ "${KIT_WRITE_BACK:-0}" != 1 ]; then
  exec "$@"
fi

# Tornano nella repo solo i file che stanno in tutti e due gli elenchi:
# - quelli che il comando ha scritto (più nuovi del segnale): un file della repo cambiato nel frattempo da chi
#   lavora non viene coperto dalla copia di prima;
# - quelli che la repo ha già, con un contenuto diverso, e che gli elenchi di esclusione lasciano passare: mai una
#   cache, una dipendenza o un report nato nel container. Lo dice una prova a vuoto di rsync (-n): le esclusioni
#   valgono solo quando è rsync a percorrere le cartelle, non su un elenco di file dato da fuori.
# --inplace riscrive il file dov'è, senza crearne uno nuovo accanto.
export LC_ALL=C
marker="$(mktemp)"
written="$(mktemp)"
allowed="$(mktemp)"
status=0
"$@" || status=$?
find . -type f -newer "$marker" -printf '%P\n' | sort > "$written"
rsync -rn --checksum --existing --out-format='%n' "${excludes[@]}" /work/ /src/ | sort > "$allowed"
comm -12 "$written" "$allowed" | rsync --files-from=- --checksum --inplace /work/ /src/
exit "$status"
