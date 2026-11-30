#!/usr/bin/env bash
# Checks that a Solution installs from the published channels into a clean
# environment exactly as the documented derived-image recipe says.
#
#   check-solution-install.sh <registry> <version> <package> <package version> <solution id>
#
#   check-solution-install.sh fapost-check latest fapost/solution-hello-world 0.1.0 hello
#
# The recipe is read from docs/site/self-hosting/docker-compose.mdx rather than
# copied here, so the Dockerfile an operator is told to write is the one that is
# tested. The package comes from Packagist (the overlay names no repository) and
# the front end of the Core images was built with the published @fapost/ui; no
# `composer dev:link`, no `npm run dev:link`, no packages/. The derived images
# are started from Core's own docker/compose.yaml, the Solution is installed and
# activated as an operator would, and then the check asks for what a user would
# reach: the Solution's prebuilt console UI asset from `web`, and its console
# page route.
#
# Needs COMPOSER_AUTH (Composer credentials, as the recipe's `composer_auth`
# secret) and the Core images <registry>/core:<version> and <registry>/web:<version>
# in the engine's own image store. CHECK_HTTP_PORT (default 8000) is the port the
# stack is published on, on the loopback.
set -euo pipefail

if [ "$#" -ne 5 ] || [ -z "${COMPOSER_AUTH:-}" ]; then
    echo "usage: COMPOSER_AUTH=<json> check-solution-install.sh <registry> <version> <package> <package version> <solution id>" >&2
    exit 2
fi

registry="$1"
version="$2"
package="$3"
package_version="$4"
solution="$5"

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
port="${CHECK_HTTP_PORT:-8000}"
workdir="$(mktemp -d)"
started=0

compose() {
    docker compose -p fapost-solution-check -f "$root/docker/compose.yaml" --env-file "$workdir/.env" "$@"
}

cleanup() {
    local status=$?

    if [ "$started" = 1 ]; then
        if [ "$status" -ne 0 ]; then
            compose logs --tail=200 app web >&2 || true
        fi
        compose down -v --remove-orphans >&2 || true
    fi
    rm -rf "$workdir"
}
trap cleanup EXIT

fail() {
    echo "::error::$*" >&2
    exit 1
}

# Replaces the `KEY=` line of the env file, or appends one. Values here never
# need escaping: they are hex, base64 or plain names.
set_env() {
    local key="$1" value="$2"

    if grep -q "^${key}=" "$workdir/.env"; then
        local rest
        rest="$(grep -v "^${key}=" "$workdir/.env")"
        printf '%s\n%s=%s\n' "$rest" "$key" "$value" > "$workdir/.env"
    else
        printf '%s=%s\n' "$key" "$value" >> "$workdir/.env"
    fi
}

# 1. The recipe's Dockerfile: the first dockerfile fence after the step that
#    says to write solutions/Dockerfile, without the MDX indentation.
awk '
    found == 0 && index($0, "Write solutions/Dockerfile") { found = 1; next }
    found == 1 && /^ *```dockerfile/ { found = 2; next }
    found == 2 && /^ *```[ \t]*$/ { exit }
    found == 2 { sub(/^    /, ""); print }
' "$root/docs/site/self-hosting/docker-compose.mdx" > "$workdir/Dockerfile"

grep -q '^FROM ' "$workdir/Dockerfile" || fail "no Dockerfile found after 'Write solutions/Dockerfile' in docs/site/self-hosting/docker-compose.mdx"

# 2. The overlay deliberately has no `repositories`: Composer resolves the
#    package from Packagist, the channel an operator uses.
printf '{"require": {"%s": "%s"}}\n' "$package" "$package_version" > "$workdir/composer.overlay.json"

# 3. The derived images. `--builder default` is the engine's own builder: the
#    job's buildx builder (docker-container driver, from docker/setup-buildx-action)
#    cannot see images loaded with `load: true`, so `FROM <registry>/core` would be
#    pulled from Docker Hub. The default builder reads the engine's image store
#    (and loads its result there). Never --pull, for the same reason.
for target in core web; do
    docker buildx build --builder default \
        --secret id=composer_auth,env=COMPOSER_AUTH \
        --build-arg "REGISTRY=$registry" --build-arg "CORE_VERSION=$version" \
        --target "$target" -t "fapost-solution-check/$target:latest" "$workdir"
done

# 4. A clean environment: the production example with generated secrets.
cp "$root/.env.production.example" "$workdir/.env"
set_env APP_KEY "base64:$(openssl rand -base64 32)"
set_env APP_URL "http://localhost:$port"
set_env TENANCY_BASE_DOMAIN localhost
set_env TENANCY_RESOLUTION single
set_env TENANT_SLUG app
set_env DB_PASSWORD "$(openssl rand -hex 24)"
set_env REDIS_PASSWORD "$(openssl rand -hex 24)"
set_env APP_DOMAIN localhost
set_env REGISTRY fapost-solution-check
set_env APP_VERSION latest
set_env HTTP_BIND 127.0.0.1
set_env HTTP_PORT "$port"

# The containers read the same file (compose.yaml: env_file: ${ENV_FILE:-.env}).
export ENV_FILE="$workdir/.env"

# 5. Start it. The derived images are local, so Compose does not pull them;
#    postgres and redis come in through depends_on.
started=1
compose up -d app web

# Ready when nginx gets an answer from PHP-FPM: the entrypoint starts PHP-FPM only
# after it has warmed the caches, so nothing below races `config:cache`. Before
# the first tenant exists the site answers 500, which counts as an answer; 000
# and 502 to 504 mean web or PHP-FPM is not up yet.
attempts=90
until code="$(curl -sS -o /dev/null -w '%{http_code}' "http://127.0.0.1:$port/" 2>/dev/null || true)" \
    && [ -n "$code" ] && [ "$code" != 000 ] && [ "${code#50[234]}" = "$code" ]; do
    attempts=$((attempts - 1))
    [ "$attempts" -gt 0 ] || fail "the stack did not become ready (last answer: ${code:-none})"
    sleep 2
done

# 6. Install, update and activate, as the self-hosting guide does. Routes of an
#    installed Solution are in the route cache the entrypoint built at boot
#    (they do not depend on activation, which the `solution` middleware checks
#    per request), so nothing needs rebuilding or restarting afterwards.
admin_email=admin@example.test
admin_password="$(openssl rand -hex 16)"
# The password goes in on standard input, as the guide does, so it is in no process list or log.
printf '%s' "$admin_password" | compose exec -T app php artisan platform:install \
    --tenant-slug=app --admin-email="$admin_email" --admin-password-file=-
compose exec -T app php artisan platform:update --no-interaction
compose exec -T app php artisan solutions:activate "$solution" --tenant=app

# 7. The console UI asset the web image serves.
scripts="$(docker run --rm --entrypoint sh fapost-solution-check/web:latest \
    -c 'cd /var/www/html/public && find solutions -type f -name "*.js"')"
[ -n "$scripts" ] || fail "the web image carries no published console UI script under public/solutions/"

first=1
while IFS= read -r path; do
    code=000
    for _ in 1 2 3 4 5 6 7 8 9 10; do
        code="$(curl -sS -o /dev/null -w '%{http_code}' "http://127.0.0.1:$port/$path" || true)"
        [ "$code" = 200 ] && break
        [ "$first" = 1 ] || break
        sleep 2
    done
    first=0
    [ "$code" = 200 ] || fail "/$path answered $code, expected 200"
    echo "served: /$path"
done <<< "$scripts"

# 8. The console page, as the administrator sees it. In single mode the panel
#    routes are bound to the tenant's host (<slug>.<base domain>), so every
#    request names it; --resolve keeps the name in the URL, where curl's cookie
#    jar matches it. Sign in through the real form: GET it for the session and
#    XSRF cookies, then POST the credentials with the XSRF token as a header.
compose exec -T app php artisan route:list --path="apps/$solution" | grep -q "apps/$solution/home" \
    || fail "no route apps/$solution/home is registered"

panel="http://app.localhost:$port"
jar="$workdir/cookies"
web_curl() {
    curl -sS --resolve "app.localhost:$port:127.0.0.1" -b "$jar" -c "$jar" "$@"
}

code="$(web_curl -o /dev/null -w '%{http_code}' "$panel/admin/login")"
[ "$code" = 200 ] || fail "/admin/login answered $code, expected 200"

xsrf="$(awk '$6 == "XSRF-TOKEN" { print $7 }' "$jar" | tail -n 1)"
[ -n "$xsrf" ] || fail "/admin/login set no XSRF-TOKEN cookie"
# The cookie value is URL-encoded; the header carries it decoded.
xsrf="$(printf '%b' "${xsrf//%/\\x}")"

# Success redirects into the console; refused credentials redirect back to the form.
answer="$(printf '{"email":"%s","password":"%s"}' "$admin_email" "$admin_password" \
    | web_curl -o /dev/null -w '%{http_code} %{redirect_url}' -X POST "$panel/admin/login" \
        -H 'Content-Type: application/json' -H 'Accept: text/html' -H "X-XSRF-TOKEN: $xsrf" --data-binary @-)"
case "$answer" in
    *login*) fail "signing in answered '$answer', the credentials were refused" ;;
    302\ *) ;;
    *) fail "signing in answered '$answer', expected a redirect into the console" ;;
esac

# A JSON read that is not an Inertia visit passes the first-run wizard of the
# fresh tenant (EnsureTenantOnboarded); the answer is still the full page,
# whose page object names the Solution's own component (<id>::...).
page="$(web_curl -w '\n%{http_code}' -H 'Accept: application/json' "$panel/apps/$solution/home")"
code="${page##*$'\n'}"
[ "$code" = 200 ] || fail "/apps/$solution/home answered $code to the signed-in administrator, expected 200"
grep -q "${solution}::" <<< "$page" \
    || fail "/apps/$solution/home did not render a page of the $solution Solution"
echo "rendered: /apps/$solution/home"

echo "$package $package_version installed from the published channels; its console UI and page are served"
