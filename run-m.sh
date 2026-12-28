#!/bin/bash
cd ~/tables-lanes/V
for pair in "feat/noid/app-menu-api feat/noid/grid-pages-api" "feat/noid/app-menu-export-import feat/noid/app-menu-api"; do
	set -- $pair
	./checks.sh $1 $2
	label=$(echo "$1" | tr / _)
	(cd tables && COMPOSER_PROCESS_TIMEOUT=0 composer run lint > ../logs/$label-lint.log 2>&1 && echo "lint: clean" || echo "lint: FINDINGS")
done
cd tables && git checkout -q feat/noid/app-menu-export-import
echo ALLDONE
