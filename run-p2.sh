#!/bin/bash
cd ~/tables-lanes/V
./checks.sh feat/noid/scheme-pages-and-widgets 6304c3b9
cd tables
L=~/tables-lanes/V/logs/p3201
npm run lint > $L-lint.log 2>&1; echo "npm lint exit $?"; tail -6 $L-lint.log
npm run stylelint > $L-stylelint.log 2>&1; echo "stylelint exit $?"
npm run typescript:check > $L-ts.log 2>&1; echo "ts exit $?"
npm run build > $L-build.log 2>&1; echo "build exit $?"
env -u ELECTRON_RUN_AS_NODE npx cypress run --component --spec cypress/component/ImportContextSchemePreview.cy.js > $L-cypress.log 2>&1; echo "cypress exit $?"; grep -E 'Tests:|Passing:|Failing:|✓|[0-9]+\) ' $L-cypress.log | head -20
echo ALLDONE
