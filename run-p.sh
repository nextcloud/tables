#!/bin/bash
cd ~/tables-lanes/V
B=6304c3b9
./checks.sh fix/noid/import-context-node-mapping $B
./checks.sh fix/noid/scheme-import-unknown-uuid $B
./checks.sh fix/noid/entity-addtype-names $B
./checks.sh feat/noid/scheme-pages-and-widgets $B
cd tables
L=~/tables-lanes/V/logs/p3201
npm run lint > $L-lint.log 2>&1; echo "npm lint exit $?"; tail -5 $L-lint.log
npm run stylelint > $L-stylelint.log 2>&1; echo "stylelint exit $?"
npm run typescript:check > $L-ts.log 2>&1; echo "ts exit $?"
npm run build > $L-build.log 2>&1; echo "build exit $?"
env -u ELECTRON_RUN_AS_NODE npx cypress run --component --spec cypress/component/ImportContextSchemePreview.cy.js > $L-cypress.log 2>&1; echo "cypress exit $?"; grep -E 'Tests:|Passing:|Failing:|✓|[0-9]+\) ' $L-cypress.log | head -20
echo ALLDONE
