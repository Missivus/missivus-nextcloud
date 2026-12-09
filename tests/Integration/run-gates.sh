#!/usr/bin/env bash
#
# The real-stack gates (redirects, then what a non-admin sees when a send fails), in Docker: the official Nextcloud image, no network, the app under
# test installed from this checkout (or from a git ref), two TLS mock hosts on the loopback.
#
#     tests/Integration/run-gates.sh 34            # the working tree on nextcloud:34
#     tests/Integration/run-gates.sh 33 v0.2.1     # a tagged version, to see the gate fail
#
# allow_local_remote_servers is switched on so Nextcloud lets the requests reach the loopback mock
# hosts. That is also the worst case for redirects: Nextcloud then adds no redirect host check of
# its own and Guzzle's defaults apply. Exit status 0 = no redirect followed, nothing leaked.

set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/../.."

nc="${1:?usage: $0 <33|34> [git-ref]}"
ref="${2:-}"
container="missivus-gate-$nc"
R=/var/www/html
G=/tmp/missivus-gate

stage="$(mktemp -d)"
trap 'rm -rf "$stage"; docker rm -fv "$container" >/dev/null 2>&1 || true' EXIT
mkdir "$stage/missivus"
if [ -n "$ref" ]; then
  git archive "$ref" appinfo lib templates js css img l10n | tar -xf - -C "$stage/missivus"
else
  cp -R appinfo lib templates js css img l10n "$stage/missivus/"
fi

docker rm -fv "$container" >/dev/null 2>&1 || true
docker run -d --name "$container" --network none \
  -v "$PWD/tests/Integration:/gate:ro" -v "$stage:/stage:ro" "nextcloud:$nc" >/dev/null
until docker exec "$container" test -f $R/occ -a -f $R/version.php 2>/dev/null && docker exec "$container" pgrep apache2 >/dev/null 2>&1; do sleep 2; done

occ() { docker exec -u www-data -w $R "$container" php -d memory_limit=512M occ "$@"; }
asw() { docker exec -u www-data -w $R "$container" "$@"; }

occ maintenance:install --admin-user admin --admin-pass local-Only-Gate-42 --admin-email admin@example.com | tail -1
echo "Nextcloud $(occ status --output=json | sed -n 's/.*"versionstring":"\([^"]*\)".*/\1/p'), app from ${ref:-working tree}"
docker exec "$container" sh -c "cp -R /stage/missivus $R/apps/ && chown -R www-data:www-data $R/apps/missivus"
occ app:enable missivus >/dev/null
occ config:system:set allow_local_remote_servers --type=boolean --value=true >/dev/null

asw mkdir -p $G
asw php /gate/gate.php cert $G
occ security:certificates:import $G/ca.pem >/dev/null
for host in "a 127.0.0.1" "b 127.0.0.2"; do
  set -- $host
  docker exec -d -u www-data "$container" sh -c "php /gate/mock-host.php $G $1 $2 2> $G/$1.stderr"
done
until asw test -f $G/a.base -a -f $G/b.base; do sleep 0.2; done

status=0
echo "== redirect gate"
asw php /gate/gate.php redirect $G || status=$?

echo; echo "== public-error gate"
occ app:enable sharebymail >/dev/null
docker exec -u www-data -w $R -e OC_PASS=local-Only-Alice-42 "$container" php occ user:add --password-from-env alice >/dev/null
occ user:setting alice settings email alice@example.org
occ user:setting alice core lang en
asw php /gate/gate.php public $G || status=$?

echo; echo "== banner: occ missivus:test after a failure"
asw php /gate/gate.php succeed $G
echo "before: $(occ config:app:get missivus last_error | cut -c1-80)"
occ missivus:test someone@example.org
after="$(occ config:app:get missivus last_error || true)"
if [ -z "$after" ]; then echo "banner cleared"; else echo "banner still set: ${after:0:80}"; status=1; fi
for role in a b; do
  if asw test -s $G/$role.stderr; then echo "mock host $role stderr:"; asw cat $G/$role.stderr; fi
done
exit $status
