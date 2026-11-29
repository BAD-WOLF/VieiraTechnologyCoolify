#!/usr/bin/env bash
# Puts the files of a deployment (a tar on stdin) in the directory the containers of the
# application mount, and removes the files of the previous deployment that this one no longer
# has. Files the application wrote there itself (never part of a deployment) are kept.
#
#   tar -C <checkout> -cf - . | sync-repository.sh <directory>
#
# Deployments run it in a throwaway container that mounts only that directory: a symbolic link
# the application left there can only point inside that container, never to the server.
set -u
set -o pipefail

DIR=${1:?usage: sync-repository.sh <directory>}
MANIFEST=.hostrema-files

work=$(mktemp -d) || exit 1
trap 'rm -rf -- "$work"' EXIT
mkdir -p -- "$work/new" "$DIR" || exit 1
if ! tar -x -C "$work/new" -f -; then
    echo 'Could not read the files of the deployment.' >&2
    exit 1
fi
rm -f -- "$work/new/$MANIFEST"
# The files of this deployment, one per line (a name with a line break is copied, not listed).
(cd "$work/new" && find . \( -type f -o -type l \) -print) | sed 's#^\./##' | LC_ALL=C sort >"$work/list"

removed=0
previous="$DIR/$MANIFEST"
if [ -f "$previous" ] && [ ! -L "$previous" ]; then
    while IFS= read -r path; do
        case "$path" in '' | /* | .. | ../* | */.. | */../*) continue ;; esac
        target="$DIR/$path"
        { [ -e "$target" ] || [ -L "$target" ]; } || continue
        # A directory now (made by the application): not a file of a deployment any more.
        if [ -d "$target" ] && [ ! -L "$target" ]; then
            continue
        fi
        rm -f -- "$target" && removed=$((removed + 1))
        parent=$(dirname -- "$path")
        while [ "$parent" != . ] && rmdir -- "$DIR/$parent" 2>/dev/null; do
            parent=$(dirname -- "$parent")
        done
    done < <(awk 'NR == FNR { keep[$0] = 1; next } !($0 in keep)' "$work/list" "$previous")
    first=''
else
    first=1
fi

if ! cp -a -- "$work/new/." "$DIR/"; then
    echo "Could not copy the files of the deployment into $DIR." >&2
    exit 1
fi
rm -f -- "$previous"
cp -- "$work/list" "$previous"

count=$(wc -l <"$work/list" | tr -d ' ')
if [ -n "$first" ]; then
    echo "Repository files on the server: $count. First deployment that lists them: files that earlier deployments left and the repository no longer has cannot be told apart from files of the application, so they stay."
else
    echo "Repository files on the server: $count ($removed removed: no longer in the repository)."
fi
