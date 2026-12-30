# shellcheck shell=bash
#
# UserSpice and plugin downloads for scripts/setup.sh. Sourced, not executed.
# It uses the functions, WORK_DIR and the pins of that script.

# Holds the SHA-256 of the zip after all files are in place. Without it, an
# interrupted copy would look like an installation.
USERSPICE_MARKER=users/.setup-userspice

sha256_of() {
    if command -v sha256sum >/dev/null 2>&1; then
        sha256sum "$1" | cut -d' ' -f1
    else
        shasum -a 256 "$1" | cut -d' ' -f1
    fi
}

# Download a zip, verify it, then extract it into an empty work folder.
# Usage: fetch_zip <name> <url> <sha256> [<pattern to leave out>]
fetch_zip() {
    local name="$1" url="$2" expected="$3" exclude="${4:-}"
    local zip="${WORK_DIR}/$1.zip" dir="${WORK_DIR}/$1" actual entries links

    # No --retry: with it, curl 8.14.1 on macOS gives exit code 0 for an HTTP 404.
    curl -fsSL -o "${zip}" "${url}" \
        || die "Cannot download ${name} from ${url}. Check the internet connection, then run scripts/setup.sh again."
    actual="$(sha256_of "${zip}")"
    [[ "${actual}" == "${expected}" ]] || die \
        "The download of ${name} is not the pinned file. Expected SHA-256 ${expected}, got ${actual}." \
        "The script did not extract it."

    entries="$(unzip -Z1 "${zip}")" || die "The download of ${name} is not a zip file that unzip can read."
    if grep -qE '^/|\\|(^|/)\.\.(/|$)' <<< "${entries}"; then
        die "The zip of ${name} has a path outside its own folder. The script did not extract it."
    fi

    mkdir "${dir}"
    # -o: UserSpice has two flag images whose names differ only in case. macOS sees
    # one file, and unzip would ask what to do.
    if [[ -n "${exclude}" ]]; then
        unzip -qo "${zip}" -x "${exclude}" -d "${dir}" || die "Cannot extract ${name}."
    else
        unzip -qo "${zip}" -d "${dir}" || die "Cannot extract ${name}."
    fi
    links="$(find "${dir}" -type l)" || die "Cannot look for symbolic links in ${name}. The script did not install it."
    if [[ -n "${links}" ]]; then
        die "The zip of ${name} has a symbolic link. The script did not install it."
    fi
    rm -f "${zip}"
}

installed_userspice_version() {
    sed -n "s/^[[:space:]]*\$user_spice_ver[[:space:]]*=[[:space:]]*['\"]\([^'\"]*\)['\"].*/\1/p" "$1" | head -n 1
}

userspice_is_complete() {
    [[ -f users/includes/user_spice_ver.php && -f "${USERSPICE_MARKER}" \
        && "$(cat "${USERSPICE_MARKER}")" == "${USERSPICE_SHA256}" ]]
}

fetch_userspice() {
    local source="${WORK_DIR}/userspice" path status=0 added=0
    step "UserSpice ${USERSPICE_VERSION}"
    if userspice_is_complete; then
        note "UserSpice is installed."
        return 0
    fi

    # install/ is the web installer. On a reachable site it can rebuild the database.
    fetch_zip userspice "${USERSPICE_URL}" "${USERSPICE_SHA256}" 'install/*'
    [[ "$(installed_userspice_version "${source}/users/includes/user_spice_ver.php")" == "${USERSPICE_VERSION}" ]] \
        || die "The zip does not hold UserSpice ${USERSPICE_VERSION}. Correct scripts/lib/setup-pins.sh."

    # check-ignore prints the ignored paths that git does not track. That leaves
    # out the tracked files, and also the few stock files (such as SECURITY.md)
    # that would show as untracked in each `git status`.
    (cd "${source}" && find . -path ./install -prune -o -type f -print) | sed 's|^\./||' > "${WORK_DIR}/paths"
    git -c core.quotePath=false check-ignore --stdin < "${WORK_DIR}/paths" > "${WORK_DIR}/wanted" || status=$?
    [[ ${status} -le 1 ]] || die "git check-ignore failed."

    while IFS= read -r path; do
        if [[ -e "${path}" || -L "${path}" ]]; then
            continue
        fi
        [[ -d "${path%/*}" ]] || mkdir -p "${path%/*}"
        mv "${source}/${path}" "${path}"
        added=$((added + 1))
    done < "${WORK_DIR}/wanted"

    [[ -f users/includes/user_spice_ver.php ]] \
        || die "UserSpice is not complete after the copy. Check that .gitignore still ignores users/."
    printf '%s\n' "${USERSPICE_SHA256}" > "${WORK_DIR}/marker"
    mv "${WORK_DIR}/marker" "${USERSPICE_MARKER}"
    note "Added ${added} files. The script did not change a file that was already there."
}

plugin_is_complete() {
    local file dir="usersc/plugins/$1"
    for file in install.php activate.php plugin_info.php; do
        [[ -f "${dir}/${file}" ]] || return 1
    done
    [[ "$1" != sendinblue || -f "${dir}/override.php" || -f "${dir}/override.RENAME.php" ]]
}

# Usage: install_plugin <name> <folder with its files>
install_plugin() {
    [[ -d "$2" ]] || die "The download of $1 has no folder with that name."
    mkdir -p usersc/plugins
    # One rename, so a plugin folder is always complete.
    mv "$2" "usersc/plugins/$1"
    plugin_is_complete "$1" || die "The plugin usersc/plugins/$1 is not complete after the download."
    note "Added $1."
}

fetch_plugins() {
    step "UserSpice plugins: files"
    if plugin_is_complete sendinblue; then
        note "sendinblue is installed."
    else
        fetch_zip sendinblue "${SENDINBLUE_URL}" "${SENDINBLUE_SHA256}"
        install_plugin sendinblue "${WORK_DIR}/sendinblue/sendinblue"
    fi

    if plugin_is_complete getsettings; then
        note "getsettings is installed."
    else
        fetch_zip getsettings "${GETSETTINGS_URL}" "${GETSETTINGS_SHA256}"
        install_plugin getsettings "${WORK_DIR}/getsettings/getsettings"
    fi

    if plugin_is_complete autoassignun; then
        note "autoassignun is installed."
    else
        local dir="${WORK_DIR}/autoassignun"
        # Without the variable, git asks for a login if the repository is gone.
        GIT_TERMINAL_PROMPT=0 git clone --quiet --no-checkout "${AUTOASSIGNUN_REPO}" "${dir}" \
            || die "Cannot download autoassignun from ${AUTOASSIGNUN_REPO}."
        git -C "${dir}" -c advice.detachedHead=false checkout --quiet --detach "${AUTOASSIGNUN_COMMIT}" \
            || die "The autoassignun repository does not have the pinned commit ${AUTOASSIGNUN_COMMIT}."
        [[ "$(git -C "${dir}" rev-parse HEAD)" == "${AUTOASSIGNUN_COMMIT}" ]] \
            || die "The autoassignun download is not the pinned commit ${AUTOASSIGNUN_COMMIT}."
        # The web server can reach the plugin folder.
        rm -rf "${dir}/.git"
        install_plugin autoassignun "${dir}"
    fi
}
