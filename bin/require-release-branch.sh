#!/usr/bin/env bash
# Fails unless a commit is on main or on a release/* branch, so only code
# that reached one of those branches can be released:
#
#   bin/require-release-branch.sh <commit> [<remote>]
#
# <commit> is the tagged commit (a tag name or SHA works too); <remote>
# defaults to origin. Release branches (release/1.0, say) carry fixes for a
# release already out. The commit and the remote's branches must be in the
# local clone, so the deploy workflow checks out the full history.
set -euo pipefail

fail() {
	echo "$1" >&2
	exit 1
}

[ "$#" -ge 1 ] && [ "$#" -le 2 ] || fail "Usage: $0 <commit> [<remote>]"
target="$1"
remote="${2:-origin}"

commit="$(git rev-parse --verify --quiet "$target^{commit}")" || fail "Cannot find the commit $target."
git rev-parse --verify --quiet "refs/remotes/$remote/main^{commit}" > /dev/null || fail "Cannot find $remote/main: fetch the full history (actions/checkout with fetch-depth: 0)."

while IFS= read -r ref; do
	if git merge-base --is-ancestor "$commit" "$ref"; then
		echo "Commit $commit is on ${ref#refs/remotes/}."
		exit 0
	fi
done < <(git for-each-ref --format='%(refname)' "refs/remotes/$remote/main" "refs/remotes/$remote/release/")

fail "Commit $commit is on neither $remote/main nor any $remote/release/* branch: tag a commit merged to one of them."
