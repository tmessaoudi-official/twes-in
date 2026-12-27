# SPDX-License-Identifier: AGPL-3.0-or-later
# twes escrow and twes escrow verify, sourced by scripts/onprem/twes, whose helpers (say, refuse, ask, value, recall,
# note, mail_alert, shop_day, now) and folders (values, state) they use.
#
# The backups are encrypted under this shop's keys, which only its values file holds: a computer lost with it leaves
# copies nobody opens. The escrow is that file sealed under a passphrase of the developer's own (gpg --symmetric), one
# file to keep away from the shop and from its backups, and « gpg --decrypt » gives it back anywhere. A copy written is
# not a copy that opens: « verify » opens the one kept, compares each key with the shop's and writes down that it did,
# with a digest of the keys, so a key changed since asks for a new one. Until then the tick asks again every week.

# Read by the EXIT trap, after the function's own variables are gone.
escrow_part='' escrow_opened=''

# What a lost computer's backups cannot be brought back without: the keys, and where the copies are.
escrow_keys() { # a values file: its lines naming a key or where the off-site copy is, one per name, the last as every reader takes it
  awk -F= '($1 ~ /^[A-Z0-9_]+(_KEY|_SECRET|_PASSPHRASE|_PASSWORD|_TOKEN)$/ || $1 ~ /^BACKUP_(S3|DRIVE)_[A-Z_]+$/ || $0 == "BACKUP_OFFSITE_KIND=drive") && substr($0, length($1) + 2) != "" { line[$1] = $0 }
    END { for (name in line) print line[name] }' "$1" | LC_ALL=C sort
}
escrow_digest() { escrow_keys "$values" | sha256sum | cut -d' ' -f1; }

escrow_write() { # folder
  local folder=$1 passphrase file
  [[ -d "$folder" && -w "$folder" ]] || refuse "$folder is not a folder this account can write: nothing written"
  [[ -n "$(value APP_MFA_KEY)" ]] || refuse "the values hold no APP_MFA_KEY ($values): nothing written"
  passphrase=$(new_passphrase "A passphrase to seal the keys with (12 characters at least; you will need it the day this computer is lost):" "nothing written") || exit 1
  file=$folder/twes-escrow-$(uname -n)-$(date -u -d "@$(now)" +%Y%m%d-%H%M%S).gpg
  [[ ! -e "$file" ]] || refuse "$file exists already: nothing written over it"
  umask 077
  trap 'rm -f "$escrow_part"' EXIT
  escrow_part=$file.part
  export_seal "$passphrase" "$values" "$escrow_part" || refuse "gpg could not seal the keys: nothing written"
  sync "$escrow_part" || refuse "the sealed keys could not be written whole (is the disk full?): nothing written"
  mv "$escrow_part" "$file" && sync "$folder" || refuse "the sealed keys could not be written whole to $folder: do not rely on what is there"
  say "the keys are sealed in $file"
  say "keep it away from this computer and from its backups, the passphrase apart from both; then, from that copy: twes escrow verify <file>"
}

escrow_verify() { # sealed file
  local file=$1 passphrase changed
  [[ -f "$file" ]] || refuse "no such file: $file"
  passphrase=$(ask "The passphrase the keys were sealed with:" secret)
  umask 077
  # Opened in memory where there is such a folder, and gone with the command: it holds every key in plain.
  trap 'rm -rf "$escrow_opened"' EXIT
  if [[ -d /dev/shm && -w /dev/shm ]]; then escrow_opened=$(mktemp -d /dev/shm/twes-escrow.XXXXXX); else escrow_opened=$(mktemp -d -t twes-escrow.XXXXXX); fi
  export_open "$passphrase" "$file" "$escrow_opened/values" 2>/dev/null || refuse "the passphrase does not open $file: a wrong passphrase, a damaged copy, or a file that is not the keys sealed"
  changed=$(LC_ALL=C comm -3 <(escrow_keys "$escrow_opened/values") <(escrow_keys "$values") | sed 's/^\t//; s/=.*//' | sort -u | tr '\n' ' ' | sed 's/ $//')
  [[ -z "$changed" ]] || refuse "$file does not hold this shop's keys any more: $changed. Make another: twes escrow <folder>"
  put escrow-verified "$(now) $(escrow_digest)" || refuse "$file is good, but it could not be written down (is the disk full?): verify it again"
  rm -f "$state/escrow-told"
  say "$file opens, and holds the $(escrow_keys "$values" | wc -l) keys and addresses this shop's backups need"
  ! own_disk "$(dirname "$file")" || say "that copy is on this computer's own disk: the one that counts is kept elsewhere"
}

# What the escrow is worth now: never proved, proved on a day, or proved for keys changed since. Its status is 0 only
# for a proof that holds.
escrow_said() {
  local at digest
  read -r at digest <<<"$(recall escrow-verified)"
  if [[ ! "$at" =~ ^[0-9]+$ ]]; then
    echo "no copy of the keys proved: without one a lost computer's backups open for nobody (twes escrow <folder>)"
    return 1
  fi
  if [[ "$digest" != "$(escrow_digest)" ]]; then
    echo "the keys changed since the copy proved on $(shop_day "$at"): make another (twes escrow <folder>)"
    return 1
  fi
  echo "proved on $(shop_day "$at")"
}

escrow_untold() {
  local why told
  ! escrow_said > /dev/null || return 0
  told=$(recall escrow-told)
  # A mark dated after now was written on a clock since set back: it says nothing.
  if [[ "$told" =~ ^[0-9]+$ ]] && ((told <= $(now) && $(now) - told < 7 * 86400)); then return 0; fi
  note escrow-told "$(now)"
  if [[ -n "$(recall escrow-verified)" ]]; then why="Les clés de ce magasin ont changé depuis la dernière copie vérifiée"; else why="Aucune copie des clés de ce magasin n'a été vérifiée"; fi
  mail_alert "[twes-in $(hostname)] Les clés des sauvegardes ne sont gardées nulle part ailleurs" \
    "$why. Les sauvegardes sont chiffrées avec des clés que seul cet ordinateur détient : s'il est perdu, volé ou en panne, elles ne s'ouvrent plus, la copie hors site comprise. Sur cet ordinateur : twes escrow <dossier d'une clé USB> les écrit scellées sous une phrase secrète. Gardez ce fichier loin du magasin et de ses sauvegardes, la phrase à part, puis relisez la copie gardée avec twes escrow verify <fichier>. Ce courrier revient chaque semaine tant qu'aucune copie n'est vérifiée."
}
