#!/usr/bin/env bash
# Checks out a Git repository, with its submodules and Git LFS objects, for a deployment.
#
#   git-checkout.sh <destination> [<config file>]
#   git-checkout.sh --resolve [<config file>]   prints "Commit of <GC_RESOLVE>: <commit>"
#
# The config file (sourced) or the environment sets:
#   GC_URL            repository URL, without credentials
#   GC_BRANCH         branch to clone (empty: the default branch)
#   GC_COMMIT         commit the deployment is for (empty or HEAD: the tip of the branch); a
#                     name that is not a commit hash is a tag or a branch of the repository
#   GC_RESOLVE        (--resolve) the reference whose commit is printed, e.g. refs/heads/main
#   GC_FETCH_REF      refspec fetched after the clone (pull requests), e.g. pull/7/head:pr-7
#   GC_CHECKOUT_REF   what to check out after GC_FETCH_REF
#   GC_DEPTH          "1" for a shallow clone
#   GC_SPARSE         paths to check out, one per line (empty: every file)
#   GC_SUBMODULES     "1" to check out the submodules
#   GC_SUBMODULE_PATHS  only these submodules (paths from the root of the repository, one per
#                     line), with the submodules that hold them: the others stay out
#   GC_LFS            "1" to download the Git LFS objects
#   GC_MODE           public | token | key
#   GC_TOKEN_FILE     (token) file with the access token
#   GC_TOKEN_BASE     (token) where the token is accepted, e.g. https://github.com/
#   GC_KEY_FILE       (key) private SSH key
#   GC_KNOWN_HOSTS    SSH host keys trusted on this server (new hosts are added on first use)
#   GC_PINNED_HOSTS   published SSH host keys of Git providers (read only)
#   GC_HTTPS_TEMPLATE where an SSH URL is fetched without a key (default https://{host}/)
#   GC_SSH_PORTS      SSH port of a host when it is not in the URL: "host=port host=port"
#   GC_HOST_KEYS_HINT what to do when a trusted SSH host key changed
#   GC_ATTEMPTS       attempts when the network fails (default 3)
#   GC_RETRY_DELAY    seconds between attempts (default 5)
#
# The repository is cloned into a private staging directory next to the destination and only
# moved there when the branch, the commit, every submodule at the commit its parent records and
# the LFS objects are in place. A failed attempt never leaves files behind, so a retry starts
# clean. Versioned files (.gitmodules included) are never changed: other transports and
# credentials are applied with url.<base>.insteadOf in a configuration private to this run.
# SSH host keys are verified: pinned keys of the providers, then keys trusted on this server
# (accepted on first use, refused when they change).
set -u
set -o pipefail

usage='usage: git-checkout.sh <destination> [<config file>] | --resolve [<config file>]'
RESOLVE=''
DEST=''
if [ "${1:-}" = --resolve ]; then
    RESOLVE=1
    shift
else
    DEST=${1:?$usage}
    shift
fi
if [ -n "${1:-}" ]; then
    # shellcheck source=/dev/null
    . "$1"
fi
: "${GC_URL:?GC_URL is required}"
if [ -n "$RESOLVE" ]; then
    : "${GC_RESOLVE:?GC_RESOLVE is required with --resolve}"
    RESOLVE=$GC_RESOLVE
fi
GC_BRANCH=${GC_BRANCH:-}
GC_COMMIT=${GC_COMMIT:-}
GC_FETCH_REF=${GC_FETCH_REF:-}
GC_SUBMODULE_PATHS=${GC_SUBMODULE_PATHS:-}
GC_CHECKOUT_REF=${GC_CHECKOUT_REF:-}
GC_DEPTH=${GC_DEPTH:-}
GC_SPARSE=${GC_SPARSE:-}
GC_SSH_PORTS=${GC_SSH_PORTS:-}
GC_SUBMODULES=${GC_SUBMODULES:-0}
GC_LFS=${GC_LFS:-0}
GC_MODE=${GC_MODE:-public}
GC_TOKEN_FILE=${GC_TOKEN_FILE:-}
GC_TOKEN_BASE=${GC_TOKEN_BASE:-}
GC_KEY_FILE=${GC_KEY_FILE:-}
GC_KNOWN_HOSTS=${GC_KNOWN_HOSTS:-$HOME/.ssh/known_hosts}
GC_PINNED_HOSTS=${GC_PINNED_HOSTS:-/dev/null}
GC_HTTPS_TEMPLATE=${GC_HTTPS_TEMPLATE:-https://\{host\}/}
GC_ATTEMPTS=${GC_ATTEMPTS:-3}
GC_RETRY_DELAY=${GC_RETRY_DELAY:-5}
[ "$GC_COMMIT" = HEAD ] && GC_COMMIT=''

TOKEN=''
if [ "$GC_MODE" = token ]; then
    [ -r "$GC_TOKEN_FILE" ] || { echo "The access token of the source is missing ($GC_TOKEN_FILE)." >&2; exit 2; }
    TOKEN=$(tr -d '\r\n' <"$GC_TOKEN_FILE")
fi

# Credentials never reach the log: user:password@ of URLs and the token itself are removed.
sanitize() {
    local text
    text=$(sed -E 's#([a-zA-Z][a-zA-Z0-9+.-]*://)[^/@[:space:]]+@#\1#g')
    if [ -n "$TOKEN" ]; then
        text=${text//"$TOKEN"/***}
    fi
    printf '%s\n' "$text"
}
say() { printf '%s\n' "$*" | sanitize; }
shout() { printf '%s\n' "$*" | sanitize >&2; }

if [ -n "$DEST" ]; then
    parent=$(dirname -- "$DEST")
    mkdir -p -- "$parent" || { shout "Could not create $parent."; exit 2; }
else
    parent=${TMPDIR:-/tmp}
fi
# Same filesystem as the destination: the final move is a rename.
WORK=$(mktemp -d "$parent/.checkout.XXXXXXXX") || { shout "Could not create a staging directory in $parent."; exit 2; }
chmod 700 "$WORK"
cleanup() { rm -rf -- "$WORK"; }
trap cleanup EXIT
trap 'shout "Checkout interrupted${DEST:+: nothing was left in $DEST}."; exit 130' INT TERM

# A Git configuration private to this run: the rules below never reach the repository.
git_version=$(git --version | awk '{print $3}')
if printf '%s\n' "$git_version" | awk -F. '{ exit !($1 > 2 || ($1 == 2 && $2 >= 32)) }'; then
    export GIT_CONFIG_GLOBAL="$WORK/gitconfig"
    config_file=$GIT_CONFIG_GLOBAL
else
    original_home=$HOME
    export HOME="$WORK/home"
    mkdir -p "$HOME"
    config_file="$HOME/.gitconfig"
fi
: >"$config_file"
chmod 600 "$config_file"
[ -f "${original_home:-$HOME}/.gitconfig" ] && [ "${original_home:-$HOME}/.gitconfig" != "$config_file" ] &&
    git config --file "$config_file" include.path "${original_home:-$HOME}/.gitconfig"
git config --file "$config_file" advice.detachedHead false
git config --file "$config_file" credential.helper ''
export GIT_TERMINAL_PROMPT=0 GCM_INTERACTIVE=never
# LFS objects are downloaded (and checked) explicitly, after every repository is in place.
export GIT_LFS_SKIP_SMUDGE=1
if git lfs version >/dev/null 2>&1; then
    # What "git lfs install" does, only for this run.
    git config --file "$config_file" filter.lfs.process 'git-lfs filter-process'
    git config --file "$config_file" filter.lfs.clean 'git-lfs clean -- %f'
    git config --file "$config_file" filter.lfs.smudge 'git-lfs smudge -- %f'
    git config --file "$config_file" filter.lfs.required true
elif [ "$GC_LFS" = 1 ]; then
    shout "Git LFS is on, but git-lfs is not installed where the repository is checked out."
    exit 2
fi

if ! mkdir -p -- "$(dirname -- "$GC_KNOWN_HOSTS")" || ! touch -- "$GC_KNOWN_HOSTS"; then
    shout "Could not open the trusted SSH host keys ($GC_KNOWN_HOSTS)."
    exit 2
fi
# Only the SSH settings of this run: the port of a host whose URL has none.
: >"$WORK/ssh_config"
for entry in $GC_SSH_PORTS; do
    host=${entry%=*}
    port=${entry##*=}
    if ! [[ $host =~ ^[A-Za-z0-9._-]+$ && $port =~ ^[0-9]+$ ]]; then
        shout "Invalid SSH port setting: $entry"
        exit 2
    fi
    printf 'Host %s\n    Port %s\n' "$host" "$port" >>"$WORK/ssh_config"
done
# Bitbucket Cloud serves Git over SSH on ssh.bitbucket.org, with the keys of bitbucket.org, which
# stops answering SSH (10 December 2026): an URL of bitbucket.org keeps working, still checked
# against the pinned key of bitbucket.org.
printf 'Host bitbucket.org\n    HostName ssh.bitbucket.org\n    HostKeyAlias bitbucket.org\n' >>"$WORK/ssh_config"
ssh_args=(ssh -F "$WORK/ssh_config" -o BatchMode=yes -o ConnectTimeout=30 -o ServerAliveInterval=15 -o ServerAliveCountMax=4
    -o LogLevel=ERROR -o StrictHostKeyChecking=accept-new -o UpdateHostKeys=no -o HashKnownHosts=no
    -o "UserKnownHostsFile=$GC_KNOWN_HOSTS" -o "GlobalKnownHostsFile=$GC_PINNED_HOSTS" -o IdentitiesOnly=yes)
if [ "$GC_MODE" = key ]; then
    [ -r "$GC_KEY_FILE" ] || { shout "The SSH key of the source is missing ($GC_KEY_FILE)."; exit 2; }
    ssh_args+=(-i "$GC_KEY_FILE")
else
    ssh_args+=(-o IdentityFile=none)
fi
GIT_SSH_COMMAND=$(printf '%q ' "${ssh_args[@]}")
export GIT_SSH_COMMAND GIT_SSH_VARIANT=ssh

# --- URLs ---------------------------------------------------------------------------------

# "host prefix" of an SSH URL (ssh://[user@]host[:port]/... or [user@]host:path), nothing else.
ssh_prefix() {
    local url=$1 rest authority
    case "$url" in
    ssh://* | git+ssh://* | ssh+git://*)
        rest=${url#*://}
        authority=${rest%%/*}
        local hostport=${authority##*@}
        printf '%s %s\n' "${hostport%%:*}" "${url%%://*}://$authority/"
        ;;
    *://* | /* | ./* | ../* | .) ;;
    *:*)
        local before=${url%%:*}
        case "$before" in */*) return ;; esac
        printf '%s %s\n' "${before##*@}" "$before:"
        ;;
    esac
}

https_host() {
    case "$1" in
    https://* | http://*)
        local rest=${1#*://}
        rest=${rest%%/*}
        rest=${rest##*@}
        printf '%s\n' "${rest%%:*}"
        ;;
    esac
}

token_host=''
if [ "$GC_MODE" = token ]; then
    token_host=$(https_host "$GC_TOKEN_BASE")
    token_url="${GC_TOKEN_BASE%%://*}://x-access-token:$TOKEN@${GC_TOKEN_BASE#*://}"
    token_url=${token_url%/}/
    # The repository, its HTTPS submodules and relative URLs on the same host use the token.
    git config --file "$config_file" --add "url.$token_url.insteadOf" "${GC_TOKEN_BASE%/}/"
fi

declare -A ruled=()
# Without a key, an SSH URL can only be fetched over HTTPS; with the token, through it.
rule_for() {
    local url=$1 host prefix
    [ "$GC_MODE" = key ] && return 0
    read -r host prefix < <(ssh_prefix "$url") || true
    [ -n "${prefix:-}" ] || return 0
    [ -z "${ruled[$prefix]:-}" ] || return 0
    ruled[$prefix]=1
    if [ -n "$token_host" ] && [ "$host" = "$token_host" ]; then
        git config --file "$config_file" --add "url.$token_url.insteadOf" "$prefix"
    else
        git config --file "$config_file" --add "url.${GC_HTTPS_TEMPLATE//\{host\}/$host}.insteadOf" "$prefix"
    fi
}

# What a URL is fetched as, for the messages.
effective_url() {
    git ls-remote --get-url "$1" 2>/dev/null || printf '%s\n' "$1"
}

# --- Errors -------------------------------------------------------------------------------

KIND=''
REASON=''
classify() {
    local text=$1
    KIND='unknown'
    case "$text" in
    *"REMOTE HOST IDENTIFICATION HAS CHANGED"* | *"Host key for"*"has changed"*)
        KIND='host-key-changed'
        REASON='its SSH host key does not match the trusted one: the host changed its key, or someone is intercepting the connection. Check the fingerprint with the provider and update the trusted keys of this server.'
        ;;
    *"Host key verification failed"* | *"No ED25519 host key is known"* | *"No RSA host key is known"* | *"No ECDSA host key is known"*)
        KIND='host-key-unknown'
        REASON='its SSH host key could not be verified.'
        ;;
    *"Permission denied (publickey"* | *"Permission denied, please try again"*)
        KIND='ssh-auth'
        REASON='the SSH key of this source was refused.'
        ;;
    *"Authentication failed"* | *"returned error: 401"* | *"Invalid username or password"*)
        KIND='auth-required'
        if [ -n "$TOKEN" ]; then
            REASON='its access token was refused (expired, revoked, or not valid there).'
        else
            REASON='it asks for credentials: the repository is private (or does not exist) and this source has none for it.'
        fi
        ;;
    *"could not read Username"* | *"terminal prompts disabled"*)
        KIND='auth-required'
        REASON='it asks for credentials: the repository is private (or does not exist) and this source has none for it.'
        ;;
    *"returned error: 403"* | *"Permission to "*" denied"*)
        KIND='forbidden'
        REASON='the credentials of this source may not read it.'
        ;;
    *"Repository not found"* | *"repository"*"not found"* | *"does not appear to be a git repository"* | *"returned error: 404"* | *"Project"*"not found"* | *"does not exist"*)
        KIND='not-found'
        REASON='it was not found, or the credentials of this source can not see it (a private repository looks like a missing one).'
        ;;
    *"Could not resolve host"* | *"Name or service not known"* | *"Temporary failure in name resolution"*)
        KIND='dns'
        REASON='its host name could not be resolved.'
        ;;
    *"timed out"* | *"Timed out"* | *"Timeout"*)
        KIND='timeout'
        REASON='the connection timed out.'
        ;;
    *"Connection refused"* | *"Network is unreachable"* | *"No route to host"* | *"Connection reset"* | *"early EOF"* | *"unexpected disconnect"* | *"RPC failed"* | *"Could not connect"* | *"Failed to connect"* | *"SSL_ERROR"* | *"gnutls_handshake"* | *"returned error: 5"* | *"remote end hung up"*)
        KIND='network'
        REASON='the connection failed or was interrupted.'
        ;;
    *"Remote branch"*"not found"* | *"couldn't find remote ref"* | *"did not match any file(s) known to git"* | *"unknown revision"* | *"invalid reference"*)
        KIND='ref-not-found'
        REASON='the branch or reference does not exist there.'
        ;;
    *"not our ref"* | *"did not contain"* | *"reference is not a tree"* | *"unadvertised object"* | *"no such commit"* | *"not a valid object name"* | *"bad object"*)
        KIND='commit-not-found'
        REASON='the commit it is pinned to is not available there (it may have been force-pushed away).'
        ;;
    *"transport '"*"' not allowed"* | *"Unsupported protocol"* | *"unable to find remote helper"* | *"is not a valid"*)
        KIND='invalid-url'
        REASON='its URL is not a supported Git URL.'
        ;;
    *)
        REASON='Git failed.'
        ;;
    esac
}

transient() { case "$1" in dns | timeout | network) return 0 ;; esac; return 1; }

advice() {
    case "$1" in
    host-key-changed) printf '%s' "${GC_HOST_KEYS_HINT:-The trusted keys are in $GC_KNOWN_HOSTS (and the pinned keys of GitHub, GitLab and Bitbucket).}" ;;
    host-key-unknown) printf 'Add the host key to %s, or use an HTTPS URL.' "$GC_KNOWN_HOSTS" ;;
    ssh-auth) printf 'Give the key of the source read access to that repository (a deploy key only opens its own repository), or use a source that has it.' ;;
    auth-required | not-found | forbidden) printf 'If it is private, deploy with a source that can read it (a GitHub App installed on it, or a key with access); otherwise fix the URL.' ;;
    commit-not-found) printf 'Push the commit again, or update the repository that records it.' ;;
    ref-not-found) printf 'Check the branch of the application.' ;;
    esac
}

FIRST_ERROR=''
FAILED_STEP=''
RUN_OUTPUT=''
RESOLVED=''
# run <step description> <url> -- command...
run() {
    local step=$1 url=$2 output status
    shift 3
    output=$("$@" 2>&1 </dev/null)
    status=$?
    if [ $status -ne 0 ]; then
        classify "$output"
        FAILED_STEP="$step${url:+ ($url)}: $REASON"
        {
            printf '%s\n' "$FAILED_STEP"
            printf '%s\n' "$output" | tail -n 8 | sed 's/^/    /'
        } | sanitize >&2
        return $status
    fi
    RUN_OUTPUT=$output
    return 0
}

# --- Checkout -----------------------------------------------------------------------------

submodule_names() {
    git -C "$1" config --file .gitmodules --name-only --get-regexp '^submodule\..*\.path$' 2>/dev/null |
        sed -e 's/^submodule\.//' -e 's/\.path$//'
}

# A submodule (path from the root) GC_SUBMODULE_PATHS asks for, or that holds one it asks for.
submodule_wanted() {
    local wanted
    [ -n "$GC_SUBMODULE_PATHS" ] || return 0
    while IFS= read -r wanted; do
        wanted=${wanted#/}
        wanted=${wanted%/}
        [ -n "$wanted" ] || continue
        if [ "$1" = "$wanted" ] || [[ $wanted == "$1/"* ]]; then
            return 0
        fi
    done <<<"$GC_SUBMODULE_PATHS"
    return 1
}

checkout_submodules() {
    local root=$1 dir name path url update relative
    local -a queue=("$root") next
    while [ ${#queue[@]} -gt 0 ]; do
        next=()
        for dir in "${queue[@]}"; do
            [ -f "$dir/.gitmodules" ] || continue
            relative=${dir#"$root"}
            relative=${relative#/}
            # The rules for this level, before anything is fetched from it.
            while IFS= read -r name; do
                [ -n "$name" ] || continue
                rule_for "$(git -C "$dir" config --file .gitmodules --get "submodule.$name.url")"
            done < <(submodule_names "$dir")
            git -C "$dir" submodule sync --quiet >/dev/null 2>&1 || true
            while IFS= read -r name; do
                [ -n "$name" ] || continue
                path=$(git -C "$dir" config --file .gitmodules --get "submodule.$name.path")
                url=$(git -C "$dir" config --file .gitmodules --get "submodule.$name.url")
                submodule_wanted "${relative:+$relative/}$path" || continue
                update=$(git -C "$dir" config --file .gitmodules --get "submodule.$name.update" || true)
                if [ "$update" = none ]; then
                    say "Submodule ${relative:+$relative/}$path: skipped (update = none)."
                    continue
                fi
                local fetched label
                fetched=$(cd "$dir" && effective_url "$url")
                label="Submodule ${relative:+$relative/}$path ($url"
                if [ -n "$TOKEN" ] && [[ $fetched == *"$TOKEN"* ]]; then
                    label="$label, with the access token of the source"
                elif [ -n "$fetched" ] && [ "$(printf '%s' "$fetched" | sanitize)" != "$(printf '%s' "$url" | sanitize)" ]; then
                    label="$label, fetched as $fetched"
                fi
                label="$label)"
                if ! run "$label" '' -- git -C "$dir" submodule update --init ${GC_DEPTH:+--depth=$GC_DEPTH} -- "$path"; then
                    if [ -n "$GC_DEPTH" ] && [ "$KIND" = commit-not-found ]; then
                        say "Submodule ${relative:+$relative/}$path: the recorded commit is not at the tip; fetching its history."
                        run "$label" '' -- git -C "$dir" submodule update --init -- "$path" || return 1
                    else
                        return 1
                    fi
                fi
                say "Submodule ${relative:+$relative/}$path: $(git -C "$dir/$path" rev-parse HEAD)"
                next+=("$dir/$path")
            done < <(submodule_names "$dir")
        done
        queue=("${next[@]}")
    done
    return 0
}

# Every submodule that is not skipped is at the commit its parent records.
verify_submodules() {
    local line
    while IFS= read -r line; do
        case "$line" in
        '+'*)
            FAILED_STEP="Submodule ${line#?}: checked out at another commit than the one its repository records."
            KIND='commit-mismatch'
            shout "$FAILED_STEP"
            return 1
            ;;
        'U'*)
            FAILED_STEP="Submodule ${line#?}: has merge conflicts."
            KIND='unknown'
            shout "$FAILED_STEP"
            return 1
            ;;
        esac
    done < <(git -C "$1" submodule status --recursive 2>/dev/null)
    return 0
}

# The repository and its submodules, with their labels: "<path>\t<label>".
lfs_repositories() {
    printf '%s\t%s\n' "$1" 'the repository'
    [ "$GC_SUBMODULES" = 1 ] || return 0
    # shellcheck disable=SC2016 # expanded by git, in each submodule
    git -C "$1" submodule foreach --quiet --recursive 'printf "%s\t%s\n" "$toplevel/$sm_path" "submodule $displaypath"' 2>/dev/null
}

checkout_lfs() {
    local repo label missing
    while IFS=$'\t' read -r repo label; do
        [ -n "$repo" ] || continue
        git -C "$repo" lfs ls-files >/dev/null 2>&1 || continue
        [ -n "$(git -C "$repo" lfs ls-files 2>/dev/null)" ] || continue
        if [ "$GC_LFS" != 1 ]; then
            say "Git LFS is off, but $label has $(git -C "$repo" lfs ls-files | wc -l | tr -d ' ') LFS files: they are left as pointers. Turn on Git LFS to download them."
            continue
        fi
        run "Git LFS objects of $label" '' -- env GIT_LFS_SKIP_SMUDGE=0 git -C "$repo" lfs pull || return 1
        missing=$(git -C "$repo" lfs ls-files 2>/dev/null | awk '$2 == "-" { $1 = ""; $2 = ""; sub(/^  /, ""); print }' | head -n 5)
        if [ -n "$missing" ]; then
            KIND='lfs'
            FAILED_STEP="Git LFS objects of $label are missing: $(printf '%s' "$missing" | tr '\n' ',' | sed 's/,$//')"
            shout "$FAILED_STEP"
            return 1
        fi
    done < <(lfs_repositories "$1")
    return 0
}

checkout() {
    local repo=$1 target actual
    rule_for "$GC_URL"
    run "Repository $GC_URL${GC_BRANCH:+, branch $GC_BRANCH}" '' -- git clone --no-checkout ${GC_DEPTH:+--depth=$GC_DEPTH} \
        ${GC_SPARSE:+--filter=blob:none} ${GC_BRANCH:+--branch "$GC_BRANCH"} -- "$GC_URL" "$repo" || return 1
    if [ -n "$GC_SPARSE" ]; then
        # Only these paths (patterns escaped: they are file names); older Git understands this too.
        git -C "$repo" config core.sparseCheckout true
        mkdir -p "$repo/.git/info"
        printf '%s\n' "$GC_SPARSE" | while IFS= read -r path; do
            [ -n "$path" ] && printf '/%s\n' "$(printf '%s' "${path#/}" | sed 's/[][*?\\!#]/\\&/g')"
        done >"$repo/.git/info/sparse-checkout"
    fi
    target=HEAD
    if [ -n "$GC_FETCH_REF" ]; then
        run "Reference $GC_FETCH_REF" '' -- git -C "$repo" fetch ${GC_DEPTH:+--depth=$GC_DEPTH} origin "$GC_FETCH_REF" || return 1
        target=${GC_CHECKOUT_REF:-FETCH_HEAD}
    fi
    if [ -n "$GC_COMMIT" ] && ! [[ $GC_COMMIT =~ ^[0-9a-f]{4,64}$ ]]; then
        # A tag or a branch, as the repository has it now.
        run "Reference $GC_COMMIT" '' -- git -C "$repo" fetch --no-tags ${GC_DEPTH:+--depth=$GC_DEPTH} origin "$GC_COMMIT" || return 1
        target=FETCH_HEAD
    elif [ -n "$GC_COMMIT" ]; then
        if ! git -C "$repo" cat-file -e "$GC_COMMIT^{commit}" 2>/dev/null; then
            if [[ $GC_COMMIT =~ ^[0-9a-f]{40}$ ]]; then
                run "Commit $GC_COMMIT" '' -- git -C "$repo" fetch ${GC_DEPTH:+--depth=$GC_DEPTH} origin "$GC_COMMIT" || return 1
            else
                # A short commit can only be found in the history.
                run "Commit $GC_COMMIT" '' -- git -C "$repo" fetch ${GC_DEPTH:+--unshallow} origin || return 1
            fi
        fi
        target=$GC_COMMIT
    fi
    run "Checkout of $target" '' -- git -C "$repo" checkout --quiet --force "$target" || return 1
    actual=$(git -C "$repo" rev-parse HEAD)
    if [ "$target" = "$GC_COMMIT" ] && [[ $actual != "$GC_COMMIT"* ]]; then
        KIND='commit-mismatch'
        FAILED_STEP="The repository is at $actual, not at commit $GC_COMMIT."
        shout "$FAILED_STEP"
        return 1
    fi
    say "Commit $actual"
    if [ "$GC_SUBMODULES" = 1 ] && [ -f "$repo/.gitmodules" ]; then
        checkout_submodules "$repo" || return 1
        verify_submodules "$repo" || return 1
    fi
    checkout_lfs "$repo" || return 1
    return 0
}

promote() {
    if [ -e "$DEST" ] || [ -L "$DEST" ]; then
        if [ -d "$DEST" ] && [ ! -L "$DEST" ] && [ -z "$(ls -A -- "$DEST")" ]; then
            rmdir -- "$DEST"
        else
            shout "$DEST already has files that this checkout did not create: nothing was replaced."
            return 1
        fi
    fi
    mv -- "$1" "$DEST"
}

# The commit of a reference (ls-remote), with the same transport, credentials and host keys.
resolve() {
    local found
    rule_for "$GC_URL"
    run "Repository $GC_URL" '' -- git ls-remote -- "$GC_URL" "$RESOLVE" || return 1
    # The exact reference first (ls-remote also matches the end of longer names).
    found=$(printf '%s\n' "$RUN_OUTPUT" | awk -F'\t' -v ref="$RESOLVE" '$2 == ref { print $1; exit }')
    [ -n "$found" ] || found=$(printf '%s\n' "$RUN_OUTPUT" | awk -F'\t' 'NF >= 2 && $1 ~ /^[0-9a-f]+$/ { print $1; exit }')
    if ! [[ $found =~ ^[0-9a-f]{40}([0-9a-f]{24})?$ ]]; then
        KIND='ref-not-found'
        FAILED_STEP="Repository $GC_URL: $RESOLVE does not exist there."
        shout "$FAILED_STEP"
        return 1
    fi
    RESOLVED=$found
}

attempt=1
errors=()
while :; do
    staging="$WORK/repo.$attempt"
    if [ -n "$RESOLVE" ]; then
        resolve && break
    elif checkout "$staging"; then
        break
    fi
    errors+=("attempt $attempt: $FAILED_STEP")
    [ -n "$FIRST_ERROR" ] || FIRST_ERROR=$FAILED_STEP
    if transient "$KIND" && [ "$attempt" -lt "$GC_ATTEMPTS" ]; then
        rm -rf -- "$staging"
        say "Attempt $attempt of $GC_ATTEMPTS failed ($KIND); trying again in ${GC_RETRY_DELAY}s from a fresh directory."
        sleep "$GC_RETRY_DELAY"
        attempt=$((attempt + 1))
        continue
    fi
    {
        printf 'Could not check out the repository: %s\n' "$FIRST_ERROR"
        hint=$(advice "$KIND")
        [ -n "$hint" ] && printf '%s\n' "$hint"
        if [ ${#errors[@]} -gt 1 ]; then
            printf '%s\n' "${errors[@]}"
        fi
    } | sanitize >&2
    exit 1
done

if [ -n "$RESOLVE" ]; then
    say "Commit of $RESOLVE: $RESOLVED"
    exit 0
fi
promote "$staging" || exit 1
say "Checked out into $DEST."
