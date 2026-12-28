#!/bin/bash
cd ~/tables-lanes/V
L=~/tables-lanes/V/logs/n
for pair in "feat/noid/app-menu-api feat/noid/grid-pages-api" "feat/noid/app-menu-export-import feat/noid/app-menu-api"; do
	set -- $pair
	(cd tables && git checkout -q $1); docker exec tables-v-nextcloud apache2ctl graceful >/dev/null 2>&1; docker exec tables-v-sqlite-nextcloud apache2ctl graceful >/dev/null 2>&1
	./checks.sh $1 $2
done
for b in fix/noid/import-context-node-mapping feat/noid/scheme-pages-and-widgets fix/noid/scheme-import-unknown-uuid fix/noid/entity-addtype-names; do
	cd ~/tables-lanes/V/tables; git checkout -q $b; docker exec tables-v-nextcloud apache2ctl graceful >/dev/null 2>&1
	l=$L/$(basename $b)-pg.log
	echo "== $b $(git rev-parse --short HEAD)"
	docker exec -u www-data -w /var/www/html/custom_apps/tables/tests/unit tables-v-nextcloud php ../../vendor/bin/phpunit -c phpunit.xml --no-coverage > $l 2>&1
	echo "pg: $(grep -E '^OK|^Tests:|^ERRORS|^FAILURES' $l | tr '\n' ' ')"
done
echo ALLDONE
