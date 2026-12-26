#!/usr/bin/env bash
# Publishes a release to the plugin's WordPress.org SVN repository, in two
# steps so everything but the commit can run (and be checked) without
# credentials:
#
#   bin/wporg-svn.sh prepare <zip> <svn-url> <version> <working-copy>
#     Unpacks the distributable zip made by `npm run zip`, checks
#     with bin/release-check.mjs that <version> matches the plugin's
#     version and readme Stable tag, checks out <svn-url> (anonymously) into
#     <working-copy>, mirrors the plugin into trunk/ and, when the repository
#     has a .wordpress-org/ folder, that folder into assets/ (a .gitkeep left
#     out). Without the folder assets/ stays as it is on WordPress.org, so
#     banners or icons uploaded there by hand survive. It then copies trunk/ to tags/<version>/ and lists what a commit would
#     send. Nothing leaves the machine. The version's tag must not exist yet.
#
#   bin/wporg-svn.sh commit <working-copy> <version>
#     Commits that working copy. The credentials come from the SVN_USERNAME
#     and SVN_PASSWORD environment variables; the password goes to svn on
#     stdin, never on a command line, and is not cached on disk.
set -euo pipefail

repo_root="$(cd "$(dirname "$0")/.." && pwd)"
slug="imprinta-ai-image-provenance"

fail() {
	echo "$1" >&2
	exit 1
}

# Absolute form of a path that may not exist yet.
absolute() {
	case "$1" in
		/*) printf '%s' "$1" ;;
		*) printf '%s/%s' "$PWD" "$1" ;;
	esac
}

prepare() {
	[ "$#" -eq 4 ] || fail "Usage: $0 prepare <zip> <svn-url> <version> <working-copy>"
	local zip svn_url="$2" version="$3" wc unpacked
	zip="$(absolute "$1")"
	wc="$(absolute "$4")"

	[ -f "$zip" ] || fail "No distributable at $zip: run npm run zip first."
	if [ -e "$wc" ] && [ -n "$(ls -A "$wc")" ]; then
		fail "The working copy $wc must not exist yet, or be empty."
	fi

	unpacked="$(mktemp -d)"
	# shellcheck disable=SC2064 # Expand now: the variable is local.
	trap "rm -rf '$unpacked'" EXIT
	unzip -q "$zip" -d "$unpacked/zip"
	# Only a .wordpress-org/ folder that exists is mirrored: git keeps no
	# empty folders, and a missing one must not wipe assets/.
	local mirror_assets=false
	if [ -d "$repo_root/.wordpress-org" ]; then
		mirror_assets=true
		mkdir "$unpacked/assets"
		rsync -a --exclude=.gitkeep "$repo_root/.wordpress-org/" "$unpacked/assets/"
	fi
	[ -f "$unpacked/zip/$slug/$slug.php" ] || fail "$zip does not hold the plugin in a $slug folder."

	# The check reads the files that get deployed, not the repository.
	node "$repo_root/bin/release-check.mjs" "--root=$unpacked/zip/$slug" "$version"

	svn checkout --quiet --non-interactive --depth immediates "$svn_url" "$wc"
	cd "$wc"
	for dir in trunk tags assets; do
		[ -d "$dir" ] || fail "$svn_url has no $dir/ directory."
	done
	svn update --quiet --non-interactive --set-depth infinity trunk assets
	svn update --quiet --non-interactive --set-depth immediates tags
	[ ! -e "tags/$version" ] || fail "Tag $version already exists in $svn_url: bump the version for a new release."

	# Mirror: new files are added, changed ones modified, missing ones deleted.
	# Without .wordpress-org/, every step below leaves assets/ alone.
	local mirrored=(trunk)
	rsync -a --delete --exclude=.svn "$unpacked/zip/$slug/" trunk/
	if [ "$mirror_assets" = true ]; then
		rsync -a --delete --exclude=.svn "$unpacked/assets/" assets/
		mirrored+=(assets)
	else
		echo "No .wordpress-org/ folder: assets/ is left as it is."
	fi
	svn add --quiet --force --no-ignore "${mirrored[@]}"
	svn status "${mirrored[@]}" | while IFS= read -r line; do
		if [ "${line:0:1}" = '!' ]; then
			svn delete --quiet "${line:8}@"
		fi
	done

	# svn add marks executable files svn:executable; a file that has since
	# lost its executable bit loses the property too.
	svn propget --recursive svn:executable "${mirrored[@]}" | while IFS= read -r line; do
		file="${line% - *}"
		if [ -f "$file" ] && [ ! -x "$file" ]; then
			svn propdel --quiet svn:executable "$file@"
		fi
	done

	# Served with the right type, WordPress.org shows images instead of
	# offering them as downloads.
	if [ "$mirror_assets" = true ]; then
		find assets -path '*/.svn' -prune -o -type f -print | while IFS= read -r file; do
			case "$(printf '%s' "$file" | tr '[:upper:]' '[:lower:]')" in
				*.png) type=image/png ;;
				*.jpg | *.jpeg) type=image/jpeg ;;
				*.gif) type=image/gif ;;
				*.svg) type=image/svg+xml ;;
				*) continue ;;
			esac
			# For an SVG, svn warns that the binary type it is given does not
			# fit a file that looks like text: expected, so its output is shown
			# only if propset fails.
			if ! output="$(svn propset --quiet --force svn:mime-type "$type" "$file@" 2>&1)"; then
				fail "$output"
			fi
		done
	fi

	svn copy --quiet trunk "tags/$version"

	echo "Prepared release $version of $svn_url in $wc."
	echo "A commit would send these changes:"
	svn status
	echo "tags/$version/ will hold:"
	(cd "tags/$version" && find . -path '*/.svn' -prune -o -type f -print | sed 's|^\./||' | LC_ALL=C sort)
	echo "assets/ will hold:"
	(cd assets && find . -path '*/.svn' -prune -o -type f -print | sed 's|^\./||' | LC_ALL=C sort)
}

commit() {
	[ "$#" -eq 2 ] || fail "Usage: $0 commit <working-copy> <version>"
	local wc="$1" version="$2"
	[ -n "${SVN_USERNAME:-}" ] || fail "SVN_USERNAME is not set: add it as a secret of the wordpress-org environment."
	[ -n "${SVN_PASSWORD:-}" ] || fail "SVN_PASSWORD is not set: add it as a secret of the wordpress-org environment."
	[ -d "$wc/tags/$version" ] || fail "$wc has no prepared tags/$version: run prepare first."

	cd "$wc"
	# printf is a shell builtin, so the password never appears in a process's
	# arguments; a pipe, unlike a here-string, writes no temporary file on
	# older bash (3.2 on macOS).
	printf '%s\n' "$SVN_PASSWORD" | svn commit --non-interactive --no-auth-cache \
		--username "$SVN_USERNAME" --password-from-stdin \
		--message "Release $version"
	echo "Committed release $version."
}

command="${1:-}"
[ "$#" -gt 0 ] && shift
case "$command" in
	prepare) prepare "$@" ;;
	commit) commit "$@" ;;
	*) fail "Usage: $0 prepare <zip> <svn-url> <version> <working-copy> | commit <working-copy> <version>" ;;
esac
