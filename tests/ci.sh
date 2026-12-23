#!/bin/sh
# Lint the engine, run the tests and the test app examples. Runs inside the PHP containers.

status=0

for file in atmf/*.php atmf/*/*.php tests/*.php tests/app/*.php; do
    output=$(php -l "$file" 2>&1) || { echo "$output"; status=1; }
done

php tests/run.php || status=1

for locale in en-US bg-BG; do
    php tests/app/index.php "$locale" || status=1
done

exit $status
