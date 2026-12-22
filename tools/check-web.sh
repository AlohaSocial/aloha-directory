#!/bin/sh
# Checks how the web server delivers the static files: compression, caching and security headers.
#   tools/check-web.sh http://localhost:8080
# The document root must hold lists/v1/servers.json (more than 1 KB), media/test.webp,
# assets/site.css and index.html, as after app:tick --site. CI creates small ones.
set -eu
base=${1:?usage: check-web.sh <base URL>}
failed=0
curl -sS -o /dev/null "$base/" # stops here when nothing answers

# expect <description> <path> <expected header line, a regular expression> [absent]
expect() {
    headers=$(curl -sS -o /dev/null -D - -H 'Accept-Encoding: gzip' -H 'Via: 1.1 cdn' "$base$2" | tr -d '\r')
    if printf '%s\n' "$headers" | grep -qiE "$3"; then found=yes; else found=no; fi
    if [ "$found" = "${4:-yes}" ]; then
        echo "ok      $1"
    else
        echo "FAILED  $1: $2, wanted ($([ "${4:-yes}" = yes ] && echo present || echo absent)): $3"
        printf '%s\n' "$headers"
        failed=1
    fi
}

expect 'a list is found'                        /lists/v1/servers.json '^HTTP/[0-9.]+ 200'
expect 'a list is compressed, also behind a CDN' /lists/v1/servers.json '^content-encoding: gzip'
expect 'caches keep both forms of a list'       /lists/v1/servers.json '^vary:.*accept-encoding'
expect 'a list is cached for five minutes'      /lists/v1/servers.json '^cache-control: public, max-age=300,'
expect 'a list can be read by web apps'         /lists/v1/servers.json '^access-control-allow-origin: \*'
expect 'a missing list is an error'             /lists/v1/missing.json '^HTTP/[0-9.]+ 404'
expect 'a missing list is not cached'           /lists/v1/missing.json '^cache-control: no-store'
expect 'an image is cached for good'            /media/test.webp '^cache-control: public, max-age=31536000, immutable'
expect 'an image is not compressed again'       /media/test.webp '^content-encoding: gzip' no
expect 'a missing image is an error'            /media/missing.webp '^HTTP/[0-9.]+ 404'
expect 'a missing image is not cached'          /media/missing.webp '^cache-control: no-store'
expect 'a missing asset is not cached'          /assets/missing.css '^cache-control: no-store'
expect 'a page has a short lifetime'            / '^cache-control: public, max-age=60'
for path in / /lists/v1/servers.json /media/test.webp /assets/site.css /lists/v1/missing.json; do
    expect "$path has the content policy"       "$path" "^content-security-policy: default-src 'none'"
    expect "$path enforces HTTPS"               "$path" '^strict-transport-security: max-age='
    expect "$path has nosniff"                  "$path" '^x-content-type-options: nosniff'
done

# Apps ask with the ETag they have; an unchanged list must not be sent again.
etag=$(curl -sS -o /dev/null -D - -H 'Accept-Encoding: gzip' "$base/lists/v1/servers.json" | tr -d '\r' | sed -n 's/^[Ee][Tt][Aa][Gg]: //p')
status=$(curl -sS -o /dev/null -w '%{http_code}' -H 'Accept-Encoding: gzip' -H "If-None-Match: $etag" "$base/lists/v1/servers.json")
if [ -n "$etag" ] && [ "$status" = 304 ]; then echo 'ok      an unchanged list is not sent again'; else echo "FAILED  an unchanged list is sent again (ETag $etag, status $status)"; failed=1; fi
exit $failed
