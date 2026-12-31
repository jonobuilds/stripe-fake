#!/usr/bin/env bash
# Tries the Docker image as a user would, with an application in another container: tests/Docker/test.sh <image>
# Needs Docker with Compose, curl, jq and an installed vendor folder.
set -euo pipefail

export IMAGE=${1:?Give the image to test.}
cd "$(dirname "$0")"
server=http://localhost:12111
folder=$(mktemp -d)
# Shows what the containers said when a step fails.
trap 'code=$?; [ $code = 0 ] || docker compose logs; docker compose down --timeout 5 > /dev/null 2>&1; rm -rf "$folder"; exit $code' EXIT

fail() { echo "FAILED: $1" >&2; exit 1; }
ask() { curl -sS --fail-with-body --max-time 30 -u "sk_test_one:" "$@"; }

# Starts the application only once the server is healthy, so the server cannot know the name of the application at first.
docker compose up --detach --wait --wait-timeout 60 --quiet-pull
docker compose logs stripe-fake | grep -q 'cannot find app. It looks again' || fail 'the server did not start before the application'

echo 'A webhook reaches the application, which asks the server about it by its name'
ask "$server/v1/customers" -d email=ada@example.com > /dev/null
ask "$server/_fake/webhooks" | jq -e '.webhooks | length == 1 and .[0].delivered' > /dev/null || fail 'the webhook did not arrive'
docker compose exec -T app cat /tmp/received | jq -e 'select(.type == "customer.created") | .found == "ada@example.com"' > /dev/null || fail 'the application did not find the customer'

echo 'A page opens in a browser on this computer'
page=$(ask "$server/v1/checkout/sessions" -d mode=payment -d success_url=https://example.com/thanks -d 'line_items[0][quantity]=1' -d 'line_items[0][price_data][currency]=gbp' -d 'line_items[0][price_data][unit_amount]=1200' -d 'line_items[0][price_data][product_data][name]=Tea' | jq -r .url)
[[ $page = "$server"/c/pay/* ]] || fail "the page is at $page"
curl -sSf "$page" | grep -q 'Pay £12.00' || fail 'the page does not show the price'

echo 'A file of 5 MB, which another container finds by the name of the server'
head -c 5000000 /dev/urandom > "$folder/receipt.png"
file=$(ask "$server/v1/files" -F purpose=dispute_evidence -F "file=@$folder/receipt.png" | jq -r .id)
url=$(docker compose exec -T app php -r 'echo json_decode(file_get_contents("http://stripe-fake:12111/v1/files/'"$file"'", context: stream_context_create(["http" => ["header" => "Authorization: Bearer sk_test_one"]])))->url;')
[[ $url = http://stripe-fake:12111/v1/files/* ]] || fail "the file is at $url"
ask "$server/v1/files/$file/contents" | cmp - "$folder/receipt.png" || fail 'the file came back different'

echo 'The SQL of Sigma'
ask "$server/_fake" -d '[["runScheduledQuery", "Customers", "select email from customers"]]' > /dev/null
result=$(ask "$server/v1/sigma/scheduled_query_runs" | jq -r '.data[0].file.id')
ask "$server/v1/files/$result/contents" | grep -q ada@example.com || fail 'the query found nobody'

echo 'It runs without rights, and stops at once'
[ "$(docker inspect --format '{{.Config.User}}' "$IMAGE")" = 65534:65534 ] || fail 'it runs as root'
SECONDS=0
docker compose stop --timeout 20 stripe-fake
[ "$SECONDS" -lt 10 ] || fail "it took $SECONDS seconds to stop"
echo 'All good.'
