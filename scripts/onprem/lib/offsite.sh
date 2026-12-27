# SPDX-License-Identifier: AGPL-3.0-or-later
# Where a shop's off-site copy goes, sourced by scripts/onprem/twes, whose helpers (say, refuse, ask, value, set_value,
# urlencode, start) and values they use: a bucket (BACKUP_OFFSITE_KIND=s3, the default: compose.backup-offsite.yaml) or
# the shop's Google Drive (drive: compose.backup-drive.yaml, restic writing there through rclone). Either holds the same
# encrypted copy of the backups' folder; one at a time, so what the shop pays for and what a recovery reads are one place.
#
# The Drive is opened by the shop's own person, on a phone or another computer, as a television is: Google gives a code,
# they type it at google.com/device and allow it. Asked for « drive.file » alone, it reaches the files it wrote there and
# nothing else of the Drive. What is kept is a refresh token, which lasts until it is taken back at myaccount.google.com
# or is not used for six months; for a Google client left in « Testing » it lasts seven days, so ours is published.

offsite_kind() { # of the values file read: s3 when none is said, as every shop's was before Drive
  local kind; kind=$(value BACKUP_OFFSITE_KIND); echo "${kind:-s3}"
}
offsite_names() { # kind: what it cannot do without, a name a line
  case "$1" in
    s3) printf '%s\n' BACKUP_S3_ENDPOINT BACKUP_S3_BUCKET BACKUP_S3_REGION BACKUP_S3_KEY BACKUP_S3_SECRET ;;
    drive) printf '%s\n' BACKUP_DRIVE_CLIENT_ID BACKUP_DRIVE_CLIENT_SECRET BACKUP_DRIVE_TOKEN BACKUP_DRIVE_FOLDER ;;
  esac
}
offsite_place() { if [[ "$(offsite_kind)" == drive ]]; then echo "the shop's Google Drive, folder $(value BACKUP_DRIVE_FOLDER)"; else echo "the bucket $(value BACKUP_S3_BUCKET)"; fi; }

offsite() { # on, off, drive or bucket
  local name kind names
  case "${1:-}" in
    on | bucket)
      kind=$(offsite_kind); [[ "$1" != bucket ]] || kind=s3
      names=$(offsite_names "$kind")
      [[ -n "$names" ]] || refuse "BACKUP_OFFSITE_KIND=$kind in $values: s3, a bucket, or drive, the shop's Google Drive"
      while IFS= read -r name; do
        [[ -z "$(value "$name")" ]] || continue
        [[ "$kind" == s3 ]] || refuse "$name is empty in $values: twes offsite drive asks for what the shop's Google Drive needs"
        refuse "$name is empty in $values: the bucket's values come first (or twes offsite drive, for the shop's Google Drive)"
      done <<<"$names"
      set_value BACKUP_OFFSITE_KIND "$kind" ;;
    drive) offsite_drive ;;
    off)
      set_value BACKUP_OFFSITE off
      say "off-site copy off"
      start
      return ;;
    *) usage ;;
  esac
  set_value BACKUP_OFFSITE on
  say "off-site copy on, to $(offsite_place)"
  start
}

# Google's answers are one flat object: a field's text or number, nothing when it has none.
drive_field() { tr -d '\n' <<<"$2" | sed -nE 's/.*"'"$1"'"[[:space:]]*:[[:space:]]*"?([^",}]*)"?.*/\1/p' | sed 's#\\/#/#g'; }
# Asked with its fields on the input, never on the command line, which every account of the computer reads.
drive_ask() { curl -sS --max-time 30 --data @- "https://oauth2.googleapis.com/$1" 2>/dev/null; }

offsite_drive() {
  local id secret scope=https://www.googleapis.com/auth/drive.file answer device user where every until token='' error folder
  id=$(value BACKUP_DRIVE_CLIENT_ID) secret=$(value BACKUP_DRIVE_CLIENT_SECRET)
  if [[ -z "$id" || -z "$secret" ]]; then
    id=$(ask "The Google client's id, which the developer gives (docs/RUNBOOK.md « Give a shop's backups its Google Drive »):")
    [[ "$id" =~ ^[A-Za-z0-9_-]+\.apps\.googleusercontent\.com$ ]] || refuse "a Google client's id ends in .apps.googleusercontent.com: nothing changed"
    secret=$(ask "Its secret:" secret)
    [[ "$secret" =~ ^[A-Za-z0-9_.-]+$ ]] || refuse "a Google client's secret is letters, digits, - and _: nothing changed"
  fi
  answer=$(printf 'client_id=%s&scope=%s' "$(urlencode "$id")" "$(urlencode "$scope")" | drive_ask device/code) \
    || refuse "Google does not answer (no internet?): nothing changed; twes offsite drive again later"
  device=$(drive_field device_code "$answer") user=$(drive_field user_code "$answer")
  where=$(drive_field verification_url "$answer") every=$(drive_field interval "$answer") until=$(drive_field expires_in "$answer")
  [[ -n "$device" && -n "$user" && -n "$where" ]] || refuse "$(drive_refused "$(drive_field error "$answer")"): nothing changed"
  [[ "$every" =~ ^[1-9][0-9]{0,2}$ ]] || every=5
  [[ "$until" =~ ^[1-9][0-9]{0,4}$ ]] || until=1800
  until=$((SECONDS + until))
  {
    echo "On a phone or a computer signed in to the shop's own Google account, open $where"
    echo "and type $user, then allow it. It reaches the files it writes to that Drive and nothing else there."
    echo "Waiting for it here (Ctrl-C gives up, nothing changed)..."
  } >&2
  while [[ -z "$token" ]]; do
    ((SECONDS < until)) || refuse "nobody allowed it in time: nothing changed; twes offsite drive again gives another code"
    sleep "$every"
    # A connection lost for a moment is not an answer: asked again until the code is over.
    answer=$(printf 'client_id=%s&client_secret=%s&device_code=%s&grant_type=%s' "$(urlencode "$id")" "$(urlencode "$secret")" \
      "$(urlencode "$device")" "$(urlencode urn:ietf:params:oauth:grant-type:device_code)" | drive_ask token) || continue
    token=$(drive_field refresh_token "$answer") error=$(drive_field error "$answer")
    [[ -z "$token" ]] || break
    case "$error" in
      authorization_pending) ;;
      slow_down) every=$((every + 5)) ;;
      '') [[ -z "$(drive_field access_token "$answer")" ]] || refuse "Google gave no lasting access: nothing changed; twes offsite drive again" ;;
      *) refuse "$(drive_refused "$error"): nothing changed" ;;
    esac
  done
  # The characters twes-backup takes it in: anything else would be written here and refused there every hour.
  [[ "$token" =~ ^[A-Za-z0-9/_.~+=-]+$ ]] || refuse "Google's access reads as none: nothing changed; twes offsite drive again"
  [[ " $(drive_field scope "$answer") " == *" $scope "* ]] || refuse "the shop's Google account allowed something else than writing its own files there: nothing changed; twes offsite drive again, and allow it"
  folder=$(value BACKUP_DRIVE_FOLDER)
  # A name of this shop's own, kept once given: two shops on one Google account would otherwise write over each other.
  [[ -n "$folder" ]] || folder=twes-in-$(uname -n | LC_ALL=C tr -c 'A-Za-z0-9\n' -)-$(date -u -d "@$(now)" +%Y%m%d)
  set_value BACKUP_DRIVE_CLIENT_ID "$id"
  set_value BACKUP_DRIVE_CLIENT_SECRET "$secret"
  set_value BACKUP_DRIVE_TOKEN "$token"
  set_value BACKUP_DRIVE_FOLDER "$folder"
  # Last: a cut before it leaves the copy going where it went.
  set_value BACKUP_OFFSITE_KIND drive
}
drive_refused() { # Google's error
  case "$1" in
    access_denied) echo "the shop's Google account did not allow it" ;;
    invalid_client | unauthorized_client) echo "Google does not know this client, or it is not of the kind « TVs and Limited Input devices »: empty BACKUP_DRIVE_CLIENT_ID in $values to be asked for another" ;;
    expired_token | invalid_grant) echo "the code is over: twes offsite drive again gives another" ;;
    admin_policy_enforced | org_internal) echo "the organization that Google account belongs to does not allow it ($1): its administrator does, or use an account of the shop's own" ;;
    *) echo "Google refused (${1:-an answer that cannot be read})" ;;
  esac
}

# Folders a program keeps the same as an account on the internet, by the names those programs give them, and the files
# they leave at the top of one. The names are theirs, in the languages a shop here meets; a folder renamed or in another
# language is known by its files alone.
synced_names=('google drive' googledrive 'my drive' 'mon drive' 'shared drives' 'drive partagés' onedrive dropbox 'icloud drive' iclouddrive nextcloud owncloud)
synced_files=(.tmp.driveupload .tmp.drivedownload .dropbox .dropbox.cache .nextcloudsync.log)
synced_folder() { # a folder: prints the synced one it is in, and fails when there is none
  local at name part mark
  at=$(realpath "$1" 2>/dev/null) || at=$1
  while [[ "$at" == /?* ]]; do
    part=${at##*/} part=${part,,}
    for name in "${synced_names[@]}"; do [[ "$part" != "$name" && "$part" != "$name "* ]] || { echo "$at"; return 0; }; done
    for mark in "${synced_files[@]}"; do [[ ! -e "$at/$mark" ]] || { echo "$at"; return 0; }; done
    at=${at%/*}
  done
  return 1
}
# Why such a folder keeps no backup: what is lost or encrypted here is lost or encrypted there minutes later.
synced_said() { echo "$1 is inside $2, which a program keeps the same as an account on the internet: a backup erased or encrypted on this computer would be there too, and files it holds while it sends them stop a backup; name a folder outside it (a copy on the shop's Google Drive is twes offsite drive)"; }
# A backups' folder not named yet that is one of those: refused. One named before twes looked goes on, at risk in status.
backups_synced() {
  local folder synced
  folder=$(value BACKUP_DIRECTORY)
  [[ -n "$folder" && -z "$(value BACKUP_FOLDER_ID)" ]] && synced=$(synced_folder "$folder") || return 1
  synced_said "the backups' folder $folder" "$synced"
}
