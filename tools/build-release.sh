#!/usr/bin/env bash
#
# Builds dist/missivus-<version>.tar.gz from the last commit, in Docker, and prints its path.
# .github/workflows/release.yml runs it for every tag; it works the same on a laptop.
#
#     tools/build-release.sh 0.2.1
#
# It refuses if <version> is not the version inside the package. One commit always gives the same
# bytes, so the SHA-256 of a dry run is the SHA-256 of the release.

set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/.."

# The image is only a toolbox here: bash, zip and GNU tar. Pinned by digest.
image=composer:2@sha256:faffbcaa22e8687143d4d26d474105f78a9ab13cd2835e3292b52d2768d75e50
# git rev-parse <tag>:libs/Solvetus/Missivus in missivus-matomo. Update it with every resync.
transport_tag=v1.0.2  # same tree as v0.1.8
transport_tree=289e39ca84e293a30218d4ac4a0dc71a4bba101f

version="${1:?usage: $0 <version>}"
package="dist/missivus-$version.tar.gz"
stamp="$(TZ=UTC0 git log -1 --format=%cd --date=format-local:%Y%m%d%H%M.%S)"

[ "$(git rev-parse HEAD:lib/Vendor/Solvetus/Missivus)" = "$transport_tree" ] \
  || { echo "The vendored transport is not the one from missivus-matomo $transport_tag" >&2; exit 1; }

work="$(mktemp -d "${RUNNER_TEMP:-${TMPDIR:-/tmp}}/missivus-release.XXXXXX")"
trap 'rm -rf "$work"' EXIT
mkdir "$work/app"
git archive HEAD | tar -xf - -C "$work/app"

docker run --rm --network none --user "$(id -u):$(id -g)" -e STAMP="$stamp" \
  -v "$work/app:/app" -w /app "$image" bash tools/build-tarball.sh >&2

[ -f "$work/app/$package" ] || { echo "This commit is not version $version" >&2; exit 1; }
inside="$(tar -xzOf "$work/app/$package" missivus/appinfo/info.xml | sed -n 's:.*<version>\(.*\)</version>.*:\1:p')"
[ "$inside" = "$version" ] || { echo "The package says $inside, not $version" >&2; exit 1; }

mkdir -p dist
cp "$work/app/$package" "$package"
echo "$package"
