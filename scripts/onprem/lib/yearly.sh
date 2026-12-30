# SPDX-License-Identifier: AGPL-3.0-or-later
# twes yearly, sourced by scripts/onprem/twes, whose helpers (say, refuse, note, recall, mail_alert, shop_day, now,
# compose, on_hold, held_why, own_disk) and folder (state) it uses.
#
# The law asks a shop for ten years where its backups keep fourteen days. The off-site copy gets a year's archive by
# itself (twes-backup yearly); this writes the same one onto a drive a person takes away, the second place. It is read
# back whole at once, as the drive may not be plugged in again for a year, and the tick asks for one every month until
# the calendar year has its own.

yearly_write() { # folder
  local folder=$1 at year
  [[ -d "$folder" && -w "$folder" ]] || refuse "$folder is not a folder this account can write: nothing written"
  ! on_hold || refuse "$(held_why "nothing written until twes hold off")"
  folder=$(cd "$folder" && pwd)
  # The moment it begins is the one kept: a copy over after midnight on the last day of the year still holds the year begun.
  at=$(now)
  year=$(shop_day "$at") year=${year%%-*}
  say "the archive of $year goes to $folder/twes-yearly, then is read back whole: minutes for each gigabyte, on a USB stick"
  compose run --rm --no-deps -T -v "$folder:/yearly" -e YEARLY_REPOSITORY=/yearly/twes-yearly -e "YEARLY_YEAR=$year" backup twes-backup yearly-copy \
    || refuse "the archive of $year was not written and read back whole in $folder (why is above): do not rely on what is there"
  # Its own bytes may still wait in this computer's memory, and the next thing done to that drive is to unplug it.
  # The whole drive: asked of the folder alone, sync answers for its list of names, not for the files under it.
  sync -f "$folder" || refuse "the archive of $year could not be written whole to $folder: do not rely on what is there"
  note yearly-copied "$at $folder"
  rm -f "$state/yearly-told"
  say "the archive of $year is in $folder/twes-yearly, read back whole"
  say "keep that drive away from the shop for ten years; it opens with the keys twes escrow seals, and with nothing else"
  ! own_disk "$folder" || say "that copy is on this computer's own disk: the one that counts is kept elsewhere"
}

# The day this calendar year's was last written on a drive, or nothing and a failure.
yearly_copied() {
  local at day today
  read -r at _ <<<"$(recall yearly-copied)"
  [[ "$at" =~ ^[0-9]+$ ]] || return 1
  day=$(shop_day "$at") today=$(shop_day "$(now)")
  [[ "${day%%-*}" == "${today%%-*}" ]] || return 1
  echo "$day"
}

# Both places, for twes status.
yearly_said() { # what the backup service wrote down
  local year outside day folder
  year=$(shop_day "$(now)") year=${year%%-*}
  if [[ "$(value BACKUP_OFFSITE)" != on ]]; then outside="none, as no copy leaves this computer"
  # The service writes the moment and « ok », nothing after it; one made where the copies went before says so in its place.
  elif grep -qE "^yearly $year-[^ ]* ok( |$)" <<<"$1"; then outside="$year's made, a share of it read back every day"
  else outside="$year's not made yet, or not read back (the yearly line below)"; fi
  if day=$(yearly_copied); then
    folder=$(recall yearly-copied) folder=${folder#* }
    day="$year's written on $day, in $folder"
  else day="none for $year: twes yearly <a folder of a USB drive>"; fi
  echo "off site $outside; on a drive, $day"
}

yearly_untold() {
  local told
  ! yearly_copied > /dev/null || return 0
  told=$(recall yearly-told)
  # Never asked yet, or a mark a clock since set back wrote: a month from here, as a new shop has no year to keep.
  if [[ ! "$told" =~ ^[0-9]+$ ]] || ((told > $(now))); then note yearly-told "$(now)"; return 0; fi
  (($(now) - told >= 30 * 86400)) || return 0
  note yearly-told "$(now)"
  mail_alert "[twes-in $(hostname)] L'archive de l'année n'est sur aucun disque gardé ailleurs" \
    "La loi demande de garder les factures dix ans ; les sauvegardes de cet ordinateur ne remontent qu'à quatorze jours. Branchez une clé ou un disque USB, puis lancez sur cet ordinateur : twes yearly <dossier de ce disque>. L'archive de l'année y est écrite, chiffrée, puis relue en entier. Gardez ce disque hors du magasin ; il s'ouvre avec les clés que twes escrow scelle. Ce courrier revient chaque mois tant que l'archive de l'année n'est pas faite."
}
