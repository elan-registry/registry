#!/usr/bin/env bash
#
# scripts/sync-prod-snapshot.sh
#
# Copy the production docroot, car images included, into a local folder for
# analysis. The copy is read-only on the server: rsync pulls, and nothing on
# production changes.
#
# Usage:
#   ./scripts/sync-prod-snapshot.sh [OPTIONS]
#
# Options:
#   --dest DIR      Write the copy to DIR.
#                   (default: ~/Downloads/elanregistry-prod-snapshot)
#   --skip-images   Do not copy userimages/ (much faster)
#   --dry-run       Show what rsync would copy. Write nothing.
#   -h, --help      Show this help and exit
#
# Excluded:
#   .env and .env.*  Production secrets. Never copy them to the laptop.
#   backups/         Database dumps with personal data.
#   .git/            Repository history. Not needed for analysis.
#
# Re-runs are incremental. The script deletes local files that no longer
# exist on production, so DIR stays a mirror. The script refuses a DIR that
# is not new, empty, or an earlier snapshot. Delete DIR when the analysis
# is done.
#
set -euo pipefail

SSH_ALIAS="a2hosting"
REMOTE_DOCROOT="/home/unibrain/elanregistry.org"

DEST="$HOME/Downloads/elanregistry-prod-snapshot"
SKIP_IMAGES=false
DRY_RUN=false

usage() {
    # Header block only: stop at the first non-comment line.
    awk 'NR == 1 { next } !/^#/ { exit } { sub(/^# ?/, ""); print }' "$0"
    exit 0
}

while [[ $# -gt 0 ]]; do
    case "$1" in
        --dest)
            [[ $# -ge 2 ]] || { echo "ERROR: --dest needs a directory." >&2; exit 1; }
            DEST="$2"
            shift 2
            ;;
        --skip-images) SKIP_IMAGES=true; shift ;;
        --dry-run)     DRY_RUN=true; shift ;;
        -h|--help)     usage ;;
        *) echo "ERROR: Unknown option: $1" >&2; exit 1 ;;
    esac
done

# --delete runs against DEST, so accept only a new folder, an empty folder, or
# an earlier snapshot (marked by .snapshot-synced-at). Any other folder can
# hold work that production does not have.
if [[ -z "$DEST" || "$DEST" == "/" ]]; then
    echo "ERROR: Unsafe --dest: '$DEST'. Use a dedicated folder." >&2
    exit 1
fi
if [[ -e "$DEST" ]]; then
    if [[ ! -d "$DEST" ]]; then
        echo "ERROR: --dest '$DEST' is not a directory." >&2
        exit 1
    fi
    if [[ ! -f "$DEST/.snapshot-synced-at" ]] && [[ -n "$(ls -A "$DEST")" ]]; then
        echo "ERROR: '$DEST' is not empty and is not an earlier snapshot." >&2
        echo "       Use a new folder, or an empty one." >&2
        exit 1
    fi
fi

RSYNC_ARGS=(
    -az --delete --info=progress2
    -e "ssh -o ConnectTimeout=15"
    --exclude '/.env'
    --exclude '/.env.*'
    --exclude '/backups/'
    --exclude '/.git/'
    --exclude '/.snapshot-synced-at'
)
if $SKIP_IMAGES; then
    RSYNC_ARGS+=(--exclude '/userimages/')
fi
if $DRY_RUN; then
    RSYNC_ARGS+=(--dry-run --itemize-changes)
fi

# A dry run must not create or change anything.
if ! $DRY_RUN; then
    mkdir -p "$DEST"
    # Production data stays readable only by this user.
    chmod 700 "$DEST"
fi

echo "==> Syncing $SSH_ALIAS:$REMOTE_DOCROOT/ into $DEST ..."
rsync "${RSYNC_ARGS[@]}" "$SSH_ALIAS:$REMOTE_DOCROOT/" "$DEST/"

if ! $DRY_RUN; then
    date -u '+%Y-%m-%dT%H:%M:%SZ' > "$DEST/.snapshot-synced-at"
    echo "==> Done. $(du -sh "$DEST" | cut -f1) in $DEST"
fi
