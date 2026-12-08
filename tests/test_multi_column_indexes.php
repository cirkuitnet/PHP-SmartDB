<?php
/**
 * Multi-column index tests for SmartDatabase (XmlSchema <Indexes>, sync, read, write).
 * Run from the CLI with a MySQL user that can create and drop a scratch database:
 *   php test_multi_column_indexes.php <server> <user> <password>
 *   php test_multi_column_indexes.php --config=/path/to/config.php [--database=<existing db>]   (uses $GLOBALS["cirkuit"]["database"] or ["cirkuit"]["hq"]["database"])
 * @package Tests
 * @ignore
 */
require_once(dirname(__FILE__).'/../DbManagers/DbManager_MySQL.php');
require_once(dirname(__FILE__).'/../SmartDatabase.php');

$options = array();
$positional = array();
foreach(array_slice($argv, 1) as $arg){
	if(preg_match('/^--([a-z]+)=(.*)$/', $arg, $m)) $options[$m[1]] = $m[2];
	else $positional[] = $arg;
}
if(isset($options['config'])){
	require($options['config']);
	$dbConfig = $GLOBALS['cirkuit']['database'] ?? $GLOBALS['cirkuit']['hq']['database'];
	$server = $dbConfig['server'];
	$user = $dbConfig['username'];
	$password = $dbConfig['password'];
}
else if(count($positional) >= 3){
	list($server, $user, $password) = $positional;
}
else{
	fwrite(STDERR, "usage: php test_multi_column_indexes.php (<server> <user> <password> | --config=<path>) [--server=<host>] [--database=<existing db>]\n");
	exit(2);
}
if(isset($options['server'])) $server = $options['server'];
$existingDatabase = $options['database'] ?? null;
$tablePrefix = ($existingDatabase ? 'zz_mci_'.getmypid().'_' : '');
function T($name){
	return $GLOBALS['tablePrefix'].$name;
}

$testDbName = 'zz_smartdb_mci_test_'.getmypid();
$tmpDir = sys_get_temp_dir().'/smartdb_mci_'.getmypid();
@mkdir($tmpDir);

$passed = 0;
$failed = 0;
function check($label, $condition, $detail=''){
	global $passed, $failed;
	if($condition){ $passed++; echo "PASS  $label\n"; }
	else{ $failed++; echo "FAIL  $label".($detail !== '' ? "\n      $detail" : '')."\n"; }
}

function inventoryXml($indexesXml='', $extraFields='', $tableName=null){
	$tableName = $tableName ?? T('inventory');
	return '<?xml version="1.0" standalone="yes"?>
<CodeGenSchema xmlns="http://www.w3.org/2001/XMLSchema">
	<Class>
		<Database TableName="'.$tableName.'">
			<Field Name="aid" DataType="int" IsUnique="true" PrimaryKey="true" AutoIncrement="true" />
			<Field Name="id" DataType="int" MaxSize="20" DefaultValue="0" InputRequired="true" NonuniqueIndex="true" />
			<Field Name="cid" DataType="int" MaxSize="20" DefaultValue="0" InputRequired="true" />
			<Field Name="attrib" DataType="text" />
			<Field Name="inventory" DataType="int" DefaultValue="0" InputRequired="true" />
			'.$extraFields.'
			'.$indexesXml.'
		</Database>
	</Class>
</CodeGenSchema>';
}

function idInventoryIndexXml($columns=array('id', 'inventory'), $name='id_inventory', $type=''){
	$xml = '<Indexes><Index Name="'.$name.'"'.($type ? ' Type="'.$type.'"' : '').'>';
	foreach($columns as $column){
		if(is_array($column)) $xml .= '<Field Name="'.$column[0].'" PrefixLength="'.$column[1].'" />';
		else $xml .= '<Field Name="'.$column.'" />';
	}
	return $xml.'</Index></Indexes>';
}

function loadSchema($dbManager, $xml){
	global $tmpDir;
	static $n = 0;
	$path = $tmpDir.'/schema_'.(++$n).'.xml';
	file_put_contents($path, $xml);
	return new SmartDatabase(array('db-manager'=>$dbManager, 'xml-schema-file-path'=>$path));
}

function sync($database, $debug=false){
	return $database->SyncStructureToDatabase(false, array('backup-tables'=>false, 'debug-mode'=>$debug));
}

function currentIndexes($dbManager, $table){
	$dbManager->Query('SHOW INDEX FROM `'.$table.'`');
	$rows = $dbManager->FetchAssocList();
	usort($rows, function($a, $b){
		return strcmp($a['Key_name'], $b['Key_name']) ?: ((int)$a['Seq_in_index'] <=> (int)$b['Seq_in_index']);
	});
	$indexes = array();
	foreach($rows as $row){
		$col = $row['Column_name'].($row['Sub_part'] ? '('.$row['Sub_part'].')' : '');
		$indexes[$row['Key_name']] = (isset($indexes[$row['Key_name']]) ? $indexes[$row['Key_name']].',' : ($row['Non_unique'] ? '' : 'UNIQUE:')).$col;
	}
	ksort($indexes);
	return $indexes;
}

function syncSql($messages){
	preg_match_all('/&gt;&gt;&gt; SQL: (.*?)<br>|>>> SQL: (.*?)<br>/', $messages, $m);
	return array_values(array_filter(array_merge($m[1], $m[2])));
}

function alterStatements($messages){
	return array_values(array_filter(syncSql($messages), function($sql){ return stripos($sql, 'ALTER TABLE') === 0; }));
}

$dbManager = new DbManager_MySQL($server, $user, $password, null);
if($existingDatabase){
	$dbManager->SetDatabaseName($existingDatabase, array('force-select-db'=>true));
}
else{
	try{
		$dbManager->Query("CREATE DATABASE `$testDbName`", array('skip-select-db'=>true));
	}
	catch(Exception $e){
		fwrite(STDERR, "Could not create scratch database (use --database=<existing db> to test with prefixed scratch tables instead): ".$e->getMessage()."\n");
		exit(2);
	}
	$dbManager->SetDatabaseName($testDbName, array('force-select-db'=>true));
}

try{
	// 1. Fresh table gets the composite index from CREATE TABLE
	$db = loadSchema($dbManager, inventoryXml(idInventoryIndexXml()));
	sync($db);
	$idx = currentIndexes($dbManager, T('inventory'));
	check('create table: id_inventory created', ($idx['id_inventory'] ?? null) === 'id,inventory', print_r($idx, true));
	check('create table: single-column id index kept', ($idx['id'] ?? null) === 'id', print_r($idx, true));
	check('create table: no index on inventory or cid', !isset($idx['inventory']) && !isset($idx['cid']), print_r($idx, true));

	// 2. Re-sync with same schema is a no-op
	$messages = sync($db, true);
	check('re-sync: no ALTER statements', count(alterStatements($messages)) === 0, implode("\n      ", alterStatements($messages)));

	// 3. Existing table without the composite gets it added
	$dbManager->Query('DROP TABLE `'.T('inventory').'`');
	sync(loadSchema($dbManager, inventoryXml()));
	$idx = currentIndexes($dbManager, T('inventory'));
	check('existing table: starts without id_inventory', !isset($idx['id_inventory']), print_r($idx, true));
	$db = loadSchema($dbManager, inventoryXml(idInventoryIndexXml()));
	$debugMessages = sync($db, true);
	$alters = alterStatements($debugMessages);
	check('existing table: debug mode plans one ADD INDEX', count($alters) === 1 && strpos($alters[0], 'ADD INDEX `id_inventory` (`id`,`inventory`)') !== false, implode("\n      ", $alters));
	check('existing table: debug mode sets and restores lock_wait_timeout', strpos($debugMessages, 'SET SESSION lock_wait_timeout = 10') !== false && strpos($debugMessages, 'SET SESSION lock_wait_timeout = @smartdb_lock_wait_timeout') !== false);
	sync($db);
	$idx = currentIndexes($dbManager, T('inventory'));
	check('existing table: id_inventory added', ($idx['id_inventory'] ?? null) === 'id,inventory', print_r($idx, true));
	$messages = sync($db, true);
	check('existing table: second sync is a no-op', count(alterStatements($messages)) === 0, implode("\n      ", alterStatements($messages)));

	// 4. A schema without <Indexes> keeps an existing composite index (old code dropped it)
	$noIndexDb = loadSchema($dbManager, inventoryXml());
	$messages = sync($noIndexDb, true);
	check('undeclared composite: no ALTER planned', count(alterStatements($messages)) === 0, implode("\n      ", alterStatements($messages)));
	check('undeclared composite: sync says it is kept', strpos($messages, "Index '<b>id_inventory</b>'") !== false && strpos($messages, 'Keeping it.') !== false);
	sync($noIndexDb);
	$idx = currentIndexes($dbManager, T('inventory'));
	check('undeclared composite: still exists after real sync', ($idx['id_inventory'] ?? null) === 'id,inventory', print_r($idx, true));
	check('undeclared composite: id single index untouched', ($idx['id'] ?? null) === 'id', print_r($idx, true));

	// 5. Hand-added composite whose lead column has no own index, plus a prefix on a text column
	$dbManager->Query('ALTER TABLE `'.T('inventory').'` ADD INDEX `cid_attrib` (`cid`, `attrib`(20))');
	$messages = sync($noIndexDb, true);
	check('lead column without own index: no ALTER planned', count(alterStatements($messages)) === 0, implode("\n      ", alterStatements($messages)));
	check('lead column without own index: cid not reported as changed', strpos($messages, "Field '<b>cid</b>'") === false, $messages);

	// 6. Changed definition is replaced in a single ALTER
	$changedDb = loadSchema($dbManager, inventoryXml(idInventoryIndexXml(array('id', 'inventory', 'cid'))));
	$alters = alterStatements(sync($changedDb, true));
	check('changed definition: one combined DROP + ADD', count($alters) === 1 && strpos($alters[0], 'DROP INDEX `id_inventory`, ADD INDEX `id_inventory` (`id`,`inventory`,`cid`)') !== false, implode("\n      ", $alters));
	sync($changedDb);
	$idx = currentIndexes($dbManager, T('inventory'));
	check('changed definition: applied', ($idx['id_inventory'] ?? null) === 'id,inventory,cid', print_r($idx, true));

	// 7. Prefix length and UNIQUE type round trip
	$prefixDb = loadSchema($dbManager, inventoryXml('<Indexes><Index Name="id_inventory"><Field Name="id" /><Field Name="inventory" /></Index><Index Name="cid_attrib"><Field Name="cid" /><Field Name="attrib" PrefixLength="20" /></Index><Index Name="aid_id" Type="UNIQUE"><Field Name="aid" /><Field Name="id" /></Index></Indexes>'));
	sync($prefixDb);
	$idx = currentIndexes($dbManager, T('inventory'));
	check('prefix: cid_attrib unchanged', ($idx['cid_attrib'] ?? null) === 'cid,attrib(20)', print_r($idx, true));
	check('unique: aid_id created as UNIQUE', ($idx['aid_id'] ?? null) === 'UNIQUE:aid,id', print_r($idx, true));
	check('prefix/unique: re-sync is a no-op', count(alterStatements(sync($prefixDb, true))) === 0);

	// 8. Read the database back and write XML
	$readDb = new SmartDatabase(array('db-manager'=>$dbManager));
	$readDb->ReadDatabaseStructure(array('table'=>T('inventory')));
	$readIndexes = $readDb->GetTable(T('inventory'))->GetIndexes();
	check('read: three multi-column indexes found', count($readIndexes) === 3, print_r($readIndexes, true));
	check('read: inventory column not marked as indexed', !$readDb->GetTable(T('inventory'))->GetColumn('inventory')->NonuniqueIndex);
	check('read: id column keeps its own index', (bool)$readDb->GetTable(T('inventory'))->GetColumn('id')->NonuniqueIndex);
	$writtenXml = $readDb->WriteXmlSchema();
	check('write: <Indexes> block emitted', strpos($writtenXml, '<Index Name="cid_attrib">') !== false && strpos($writtenXml, '<Field Name="attrib" PrefixLength="20" />') !== false && strpos($writtenXml, '<Index Name="aid_id" Type="UNIQUE">') !== false, $writtenXml);
	$reloaded = loadSchema($dbManager, str_replace(array('DataType="int unsigned"', ' Collation="utf8mb4_0900_ai_ci"'), array('DataType="int"', ''), $writtenXml));
	check('write: written XML validates and reloads', count($reloaded->GetTable(T('inventory'))->GetIndexes()) === 3);
	check('write: reloaded schema syncs as a no-op', count(alterStatements(sync($reloaded, true))) === 0, implode("\n      ", alterStatements(sync($reloaded, true))));

	// 9. Serialization keeps indexes
	$unserialized = unserialize(serialize($prefixDb));
	check('serialize: indexes survive', count($unserialized->GetTable(T('inventory'))->GetIndexes()) === 3);

	// 10. Inheritance from an abstract table
	$inheritXml = '<?xml version="1.0" standalone="yes"?>
<CodeGenSchema xmlns="http://www.w3.org/2001/XMLSchema">
	<Class><Database TableName="'.T('base_stock').'" IsAbstract="true">
		<Field Name="pid" DataType="int" InputRequired="true" />
		<Field Name="qty" DataType="int" DefaultValue="0" InputRequired="true" />
		<Indexes><Index Name="pid_qty"><Field Name="pid" /><Field Name="qty" /></Index></Indexes>
	</Database></Class>
	<Class><Database TableName="'.T('child_stock').'" InheritsTableNames="'.T('base_stock').'">
		<Field Name="rowid" DataType="int" PrimaryKey="true" AutoIncrement="true" />
	</Database></Class>
</CodeGenSchema>';
	sync(loadSchema($dbManager, $inheritXml));
	$idx = currentIndexes($dbManager, T('child_stock'));
	check('inherit: child table gets pid_qty', ($idx['pid_qty'] ?? null) === 'pid,qty', print_r($idx, true));

	$wrap = function($tableName, $fieldsXml, $indexesXml=''){
		return '<?xml version="1.0" standalone="yes"?><CodeGenSchema xmlns="http://www.w3.org/2001/XMLSchema"><Class><Database TableName="'.$tableName.'">'.$fieldsXml.$indexesXml.'</Database></Class></CodeGenSchema>';
	};
	$noAddOrDrop = function($alters){
		foreach($alters as $sql){
			if(preg_match('/ ADD (INDEX|UNIQUE|FULLTEXT)|ADD (UNIQUE|INDEX|FULLTEXT) *\(|DROP (INDEX|PRIMARY)/i', $sql)) return false;
		}
		return true;
	};

	// 10b. Hand-made composites still satisfy per-column declarations, as they did before
	$dbManager->Query('CREATE TABLE `'.T('articles').'` (`id` int unsigned NOT NULL AUTO_INCREMENT, `title` varchar(255) NULL, `body` text NULL, PRIMARY KEY (`id`), FULLTEXT KEY `ft` (`title`, `body`))');
	$alters = alterStatements(sync(loadSchema($dbManager, $wrap(T('articles'), '<Field Name="id" DataType="int" PrimaryKey="true" AutoIncrement="true" /><Field Name="title" DataType="varchar" MaxSize="255" FulltextIndex="true" /><Field Name="body" DataType="text" FulltextIndex="true" />')), true));
	check('compat: FULLTEXT composite satisfies per-column FulltextIndex', $noAddOrDrop($alters), implode("\n      ", $alters));

	$dbManager->Query('CREATE TABLE `'.T('pairs').'` (`id` int unsigned NOT NULL AUTO_INCREMENT, `a` int NOT NULL, `b` int NOT NULL, PRIMARY KEY (`id`), UNIQUE KEY `a_b` (`a`, `b`))');
	$alters = alterStatements(sync(loadSchema($dbManager, $wrap(T('pairs'), '<Field Name="id" DataType="int" PrimaryKey="true" AutoIncrement="true" /><Field Name="a" DataType="int" InputRequired="true" IsUnique="true" /><Field Name="b" DataType="int" InputRequired="true" IsUnique="true" />')), true));
	check('compat: UNIQUE composite satisfies per-column IsUnique', $noAddOrDrop($alters), implode("\n      ", $alters));

	// 10c. Table with no PRIMARY KEY: MySQL reports a NOT NULL UNIQUE composite's columns as PRI
	$dbManager->Query('CREATE TABLE `'.T('nopk').'` (`a` int NOT NULL, `b` int NOT NULL, UNIQUE KEY `a_b` (`a`, `b`))');
	$dbManager->Query('SHOW FULL FIELDS FROM `'.T('nopk').'`');
	$nopkKeys = array_column($dbManager->FetchAssocList(), 'Key', 'Field');
	echo "INFO  nopk SHOW FULL FIELDS Key values: ".json_encode($nopkKeys)."\n";
	$nopkDb = loadSchema($dbManager, $wrap(T('nopk'), '<Field Name="a" DataType="int" InputRequired="true" /><Field Name="b" DataType="int" InputRequired="true" />', '<Indexes><Index Name="a_b" Type="UNIQUE"><Field Name="a" /><Field Name="b" /></Index></Indexes>'));
	$alters = alterStatements(sync($nopkDb, true));
	check('no PRIMARY: no ALTER planned', count($alters) === 0, implode("\n      ", $alters));
	$threw = false;
	try{ sync($nopkDb); } catch(Exception $e){ $threw = $e->getMessage(); }
	check('no PRIMARY: real sync does not throw', $threw === false, (string)$threw);

	// 10d. A prefix covering a whole varchar is stored by MySQL as no prefix
	$dbManager->Query('CREATE TABLE `'.T('codes').'` (`id` int unsigned NOT NULL AUTO_INCREMENT, `cid` int NOT NULL, `code` varchar(50) NOT NULL, PRIMARY KEY (`id`), KEY `cid_code` (`cid`, `code`(50)))');
	$idx = currentIndexes($dbManager, T('codes'));
	echo "INFO  codes indexes after CREATE with code(50): ".json_encode($idx)."\n";
	$codesDb = loadSchema($dbManager, $wrap(T('codes'), '<Field Name="id" DataType="int" PrimaryKey="true" AutoIncrement="true" /><Field Name="cid" DataType="int" InputRequired="true" /><Field Name="code" DataType="varchar" MaxSize="50" InputRequired="true" />', '<Indexes><Index Name="cid_code"><Field Name="cid" /><Field Name="code" PrefixLength="50" /></Index></Indexes>'));
	$alters = alterStatements(sync($codesDb, true));
	check('prefix: full-length varchar prefix plans no ALTER', count($alters) === 0, implode("\n      ", $alters));

	// 10e. Replacing an index whose old columns are deleted in the same sync (MySQL drops the index with the columns)
	$dbManager->Query('CREATE TABLE `'.T('moved').'` (`id` int unsigned NOT NULL AUTO_INCREMENT, `a` int NOT NULL, `b` int NOT NULL, `c` int NOT NULL, `d` int NOT NULL, PRIMARY KEY (`id`), KEY `idx` (`a`, `b`))');
	$messages = sync(loadSchema($dbManager, $wrap(T('moved'), '<Field Name="id" DataType="int" PrimaryKey="true" AutoIncrement="true" /><Field Name="c" DataType="int" InputRequired="true" /><Field Name="d" DataType="int" InputRequired="true" />', '<Indexes><Index Name="idx"><Field Name="c" /><Field Name="d" /></Index></Indexes>')));
	$idx = currentIndexes($dbManager, T('moved'));
	check('replace after column delete: idx rebuilt on (c,d)', ($idx['idx'] ?? null) === 'c,d', print_r($idx, true));
	check('replace after column delete: no warning', strpos($messages, 'was not changed') === false, $messages);

	// 10f. Reading a table with a composite FULLTEXT keeps the per-column FULLTEXT flags (as before)
	$ftDb = new SmartDatabase(array('db-manager'=>$dbManager));
	$ftDb->ReadDatabaseStructure(array('table'=>T('articles')));
	check('read: composite FULLTEXT columns still flagged FulltextIndex', $ftDb->GetTable(T('articles'))->GetColumn('title')->FulltextIndex && $ftDb->GetTable(T('articles'))->GetColumn('body')->FulltextIndex);

	// 11. Validation errors
	$threw = false;
	try{ sync(loadSchema($dbManager, inventoryXml(idInventoryIndexXml(array('id', 'missing_col'))))); }
	catch(Exception $e){ $threw = strpos($e->getMessage(), "missing_col") !== false; }
	check('validate: unknown column throws', $threw);

	$threw = false;
	try{ sync(loadSchema($dbManager, inventoryXml(idInventoryIndexXml(array('id', 'inventory'), 'id')))); }
	catch(Exception $e){ $threw = strpos($e->getMessage(), "same name as column") !== false; }
	check('validate: name clash with indexed column throws', $threw);

	$threw = false;
	try{ loadSchema($dbManager, inventoryXml(idInventoryIndexXml(array('id')))); }
	catch(Exception $e){ $threw = true; }
	check('validate: single-column <Index> rejected by XSD', $threw);

	$threw = false;
	try{ loadSchema($dbManager, inventoryXml(idInventoryIndexXml(array('id', 'inventory'), 'PRIMARY'))); }
	catch(Exception $e){ $threw = true; }
	check('validate: PRIMARY as index name rejected', $threw);

	// 12. Existing schema files still load and produce the same sync structure for tables without <Indexes>
	$legacyDb = loadSchema($dbManager, inventoryXml());
	check('legacy: table without <Indexes> has none', $legacyDb->GetTable(T('inventory'))->GetIndexes() === array());
}
catch(Exception $e){
	$failed++;
	echo "FAIL  unexpected exception: ".$e->getMessage()."\n".$e->getTraceAsString()."\n";
}
finally{
	if($existingDatabase){
		foreach(array('inventory', 'child_stock', 'articles', 'pairs', 'nopk', 'codes', 'moved') as $scratchTable){
			$dbManager->Query('DROP TABLE IF EXISTS `'.T($scratchTable).'`');
		}
	}
	else{
		$dbManager->Query("DROP DATABASE IF EXISTS `$testDbName`", array('skip-select-db'=>true));
	}
	array_map('unlink', glob($tmpDir.'/*.xml'));
	@rmdir($tmpDir);
}

echo "\n$passed passed, $failed failed\n";
exit($failed ? 1 : 0);
