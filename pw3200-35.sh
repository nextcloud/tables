#!/bin/bash
cd ~/tables-lanes/V/tables
node ../work/ready-stub.mjs & stub=$!
PLAYWRIGHT_READY_PORT=18205 BASE_URL=http://localhost:8215/index.php/ env -u ELECTRON_RUN_AS_NODE npx playwright test playwright/e2e/context.spec.ts:62 --workers=1 --output=../logs/pw3200-35-results > ../logs/pw3200-35.log 2>&1
echo "playwright exit $?"
kill $stub
