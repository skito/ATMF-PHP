#!/bin/sh
# Run the tests on every supported PHP version at the same time
cd "$(dirname "$0")" || exit 1

versions="80 81 82 83 84 85"
results=$(mktemp -d) || exit 1
trap 'rm -rf "$results"' EXIT

for version in $versions; do
    (
        docker compose run --rm -T "php$version" > "$results/$version" 2>&1
        echo $? > "$results/$version.status"
    ) &
done
wait

status=0
for version in $versions; do
    echo "=== php$version"
    cat "$results/$version"
    [ "$(cat "$results/$version.status")" = 0 ] || status=1
done

exit $status
