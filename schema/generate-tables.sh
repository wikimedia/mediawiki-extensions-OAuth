#!/bin/bash
DIR="$( cd "$( dirname "${BASH_SOURCE[0]}" )" >/dev/null 2>&1 && pwd )"
ENGINES='mysql sqlite postgres'
SCHEMA_CHANGES=`ls "$DIR"/abstractSchemaChanges/*.json | xargs -n1 basename`

for engine in $ENGINES; do
	php "$DIR/../../../maintenance/run.php" generateSchemaSql.php --json "$DIR/tables.json" --type $engine --sql "$DIR/$engine/tables-generated.sql"
	for change in $SCHEMA_CHANGES; do
		php "$DIR/../../../maintenance/run.php" generateSchemaChangeSql.php --json "$DIR/abstractSchemaChanges/$change" --type $engine --sql "$DIR/$engine/${change%.json}.sql"
	done
done

