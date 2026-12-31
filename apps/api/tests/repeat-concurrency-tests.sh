#!/bin/sh
# Runs the concurrency tests ten times in a row, and stops at the first failure.
set -eu
cd "$(dirname "$0")/.."

for run in 1 2 3 4 5 6 7 8 9 10; do
    echo "Run $run of 10"
    ./vendor/bin/pest tests/Feature/IssueConcurrencyTest.php tests/Feature/PaymentConcurrencyTest.php \
        tests/Feature/AccessTokenConcurrencyTest.php tests/Feature/SubmitConcurrencyTest.php \
        tests/Feature/ValidationConcurrencyTest.php tests/Feature/CheckTinConcurrencyTest.php \
        tests/Feature/CancelConcurrencyTest.php tests/Feature/CorrectionConcurrencyTest.php \
        tests/Feature/CreditNoteConcurrencyTest.php tests/Feature/DebitNoteConcurrencyTest.php
done
