#!/usr/bin/env bash
# Copies the distributable plugin into build/imprinta-ai-image-provenance: only files
# tracked by git (in their working-tree state), minus everything listed in
# .distignore. Untracked files never end up in the build.
#
# With --zip it also packs that folder into build/imprinta-ai-image-provenance.zip,
# ready to upload on a site's Plugins > Add New screen.
set -euo pipefail

cd "$(dirname "$0")/.."

zip=false
for arg in "$@"; do
	case "$arg" in
		--zip) zip=true ;;
		*) echo "Unknown option: $arg" >&2; exit 2 ;;
	esac
done

slug="imprinta-ai-image-provenance"
target="build/$slug"
staging="$(mktemp -d)"
trap 'rm -rf "$staging"' EXIT

# 1. Tracked files that still exist (a tracked file deleted locally is skipped).
git ls-files -z --cached | while IFS= read -r -d '' file; do
	if [ -e "$file" ]; then printf '%s\0' "$file"; fi
done | rsync -a --from0 --files-from=- ./ "$staging/"

# 2. Drop everything .distignore lists.
rm -rf "$target"
mkdir -p "$target"
rsync -a --exclude-from=.distignore "$staging/" "$target/"

echo "Built $target"

# 3. Optionally zip it, with the plugin folder at the top of the archive.
if [ "$zip" = true ]; then
	rm -f "build/$slug.zip"
	(cd build && zip -rqX "$slug.zip" "$slug")
	echo "Packed build/$slug.zip"
fi
