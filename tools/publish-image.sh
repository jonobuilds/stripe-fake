#!/usr/bin/env bash
# Makes the Docker image of the npm packages for Linux, and publishes it with their version and as latest. publish.yml runs this.
#
#   tools/publish-image.sh <folder with the packages> <image>
#
# With GH_TOKEN it signs in first. A version that is published already is left alone.
set -euo pipefail

packages=${1:?Give the folder with the npm packages.}
image=${2:?Give the name of the image.}
buildkit=moby/buildkit:v0.35.2@sha256:806a47f64ca083ba5729962932a9a5221cce2caf09948e20e671161835091f0c
builder=
context=$(mktemp -d)
trap '[ -z "$builder" ] || docker buildx rm --force "$builder"; rm -rf "$context"' EXIT

for processor in amd64 arm64; do
    file=$(find "$packages" -name "stripe-fake-linux-${processor/amd64/x64}-*.tgz")
    mkdir "$context/$processor"
    tar xzf "$file" --strip-components 1 -C "$context/$processor"
done
version=$(jq -r .version "$context/amd64/package.json")
if [ "$version" != "$(jq -r .version "$context/arm64/package.json")" ]; then
    echo 'The two programs have different versions.' >&2
    exit 1
fi

if [ -n "${GH_TOKEN:-}" ]; then
    docker login "${image%%/*}" --username "$GITHUB_ACTOR" --password-stdin <<< "$GH_TOKEN"
fi
if docker buildx imagetools inspect "$image:$version" > /dev/null 2>&1; then
    echo "$image:$version is published already."
    exit 0
fi

# Docker's own builder makes an image for one processor only. Nothing runs inside while it is built, so any computer can make both.
builder=$(docker buildx create --driver docker-container --driver-opt "image=$buildkit")
docker buildx build --builder "$builder" --platform linux/amd64,linux/arm64 --push \
    --tag "$image:$version" --tag "$image:latest" \
    --label "org.opencontainers.image.version=$version" \
    --annotation 'index:org.opencontainers.image.source=https://github.com/jonobuilds/stripe-fake' \
    --annotation 'index:org.opencontainers.image.description=A local server that behaves like Stripe, for tests in any language. Experimental.' \
    --annotation 'index:org.opencontainers.image.licenses=MIT' \
    --file "$(dirname "$0")/../docker/Dockerfile" "$context"
