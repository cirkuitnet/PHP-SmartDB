<?php
/**
 * Multi-column index tests that need no database: XML load/write, validation, serialization,
 * inheritance, and the sync plan run against a stub DbManager that returns canned SHOW output.
 *   php test_multi_column_indexes_offline.php
 * @package Tests
 * @ignore
 */
error_reporting(E_ALL & ~E_DEPRECATED);
require_once(dirname(__FILE__).'/../SmartDatabase.php');

$passed = 0;
$failed = 0;
function check($label, $condition, $detail=''){
	global $passed, $failed;
	if($condition){ $passed++; echo "PASS  $label\n"; }
	else{ $failed++; echo "FAIL  $label".($detail !== '' ? "\n      $detail" : '')."\n"; }
}

class StubDbManager {
	public $tables = array();
	public $queries = array();
	private $_rows = array();
	private $_numRows = 0;

	public function GetServerVersion(){ return '8.4.5'; }
	public function GetServerType(){ return 'mysql'; }
	public function GetDatabaseName(){ return 'stub'; }

	public function Query($sql, $options=null){
		$this->queries[] = $sql;
		$this->_rows = array();
		$this->_numRows = 0;
		if(preg_match("/^show table status like '(.+)'$/i", $sql, $m)){
			$this->_numRows = isset($this->tables[$m[1]]) ? 1 : 0;
		}
		else if(preg_match('/^SHOW INDEX FROM `(.+)`$/', $sql, $m)){
			$this->_rows = $this->tables[$m[1]]['indexes'];
		}
		else if(preg_match('/^SHOW FULL FIELDS FROM `(.+)`$/', $sql, $m)){
			$this->_rows = $this->tables[$m[1]]['fields'];
		}
		return true;
	}
	public function FetchAssocList(){ return $this->_rows; }
	public function NumRows(){ return $this->_numRows; }
}

function field($name, $type, $null, $key='', $default=null, $extra=''){
	return array('Field'=>$name, 'Type'=>$type, 'Collation'=>null, 'Null'=>$null, 'Key'=>$key, 'Default'=>$default, 'Extra'=>$extra, 'Privileges'=>'select,insert,update,references', 'Comment'=>'');
}
function indexRow($keyName, $seq, $column, $nonUnique, $subPart=null, $type='BTREE'){
	return array('Key_name'=>$keyName, 'Seq_in_index'=>$seq, 'Column_name'=>$column, 'Non_unique'=>$nonUnique, 'Sub_part'=>$subPart, 'Index_type'=>$type);
}

function inventoryXml($indexesXml=''){
	return '<?xml version="1.0" standalone="yes"?>
<CodeGenSchema xmlns="http://www.w3.org/2001/XMLSchema">
	<Class>
		<Database TableName="inventory">
			<Field Name="aid" DataType="int" IsUnique="true" PrimaryKey="true" AutoIncrement="true" />
			<Field Name="id" DataType="int" MaxSize="20" DefaultValue="0" InputRequired="true" NonuniqueIndex="true" />
			<Field Name="cid" DataType="int" MaxSize="20" DefaultValue="0" InputRequired="true" />
			<Field Name="attrib" DataType="text" />
			<Field Name="inventory" DataType="int" DefaultValue="0" InputRequired="true" />
			'.$indexesXml.'
		</Database>
	</Class>
</CodeGenSchema>';
}
const ID_INVENTORY_XML = '<Indexes><Index Name="id_inventory"><Field Name="id" /><Field Name="inventory" /></Index></Indexes>';

$tmpDir = sys_get_temp_dir().'/smartdb_mci_offline_'.getmypid();
@mkdir($tmpDir);
function loadSchema($xml, $dbManager=null){
	global $tmpDir;
	static $n = 0;
	$path = $tmpDir.'/schema_'.(++$n).'.xml';
	file_put_contents($path, $xml);
	return new SmartDatabase(array('db-manager'=>$dbManager, 'xml-schema-file-path'=>$path));
}

function inventoryTable($extraIndexRows=array(), $cidKey=''){
	return array(
		'fields' => array(
			field('aid', 'int unsigned', 'NO', 'PRI', null, 'auto_increment'),
			field('id', 'int', 'NO', 'MUL', '0'),
			field('cid', 'int', 'NO', $cidKey, '0'),
			field('attrib', 'text', 'YES'),
			field('inventory', 'int', 'NO', '', '0'),
		),
		'indexes' => array_merge(array(
			indexRow('PRIMARY', 1, 'aid', 0),
			indexRow('id', 1, 'id', 1),
		), $extraIndexRows)
	);
}

function planSql($xml, $table){
	$stub = new StubDbManager();
	$stub->tables['inventory'] = $table;
	$db = loadSchema($xml, $stub);
	$messages = $db->SyncStructureToDatabase(false, array('backup-tables'=>false, 'debug-mode'=>true));
	preg_match_all('/>>> SQL: (.*?)<br>/', $messages, $m);
	$alters = array_values(array_filter($m[1], function($sql){ return stripos($sql, 'ALTER TABLE') === 0; }));
	return array($alters, $messages);
}

function realSync($xml, $table){
	$stub = new StubDbManager();
	$stub->tables['inventory'] = $table;
	$db = loadSchema($xml, $stub);
	$messages = $db->SyncStructureToDatabase(false, array('backup-tables'=>false));
	return array($stub->queries, $messages);
}

try{
	// XML load / validation
	$db = loadSchema(inventoryXml(ID_INVENTORY_XML));
	$indexes = $db->GetTable('inventory')->GetIndexes();
	check('load: id_inventory parsed', isset($indexes['id_inventory']) && $indexes['id_inventory']['Type'] === 'NONUNIQUE' && count($indexes['id_inventory']['Columns']) === 2, print_r($indexes, true));
	check('load: table without <Indexes> has none', loadSchema(inventoryXml())->GetTable('inventory')->GetIndexes() === array());

	$threw = false;
	try{ loadSchema(inventoryXml('<Indexes><Index Name="x"><Field Name="id" /></Index></Indexes>')); } catch(Exception $e){ $threw = true; }
	check('xsd: single-column <Index> rejected', $threw);
	$threw = false;
	try{ loadSchema(inventoryXml('<Indexes><Index Name="bad-name"><Field Name="id" /><Field Name="cid" /></Index></Indexes>')); } catch(Exception $e){ $threw = true; }
	check('xsd: invalid index name rejected', $threw);
	$threw = false;
	try{ loadSchema(inventoryXml('<Indexes><Index Name="PRIMARY"><Field Name="id" /><Field Name="cid" /></Index></Indexes>')); } catch(Exception $e){ $threw = true; }
	check('load: PRIMARY as index name rejected', $threw);
	$threw = false;
	try{ loadSchema(inventoryXml('<Indexes><Index Name="x" Type="FULLTEXT"><Field Name="id" /><Field Name="cid" /></Index></Indexes>')); } catch(Exception $e){ $threw = true; }
	check('xsd: FULLTEXT type rejected', $threw);

	// write / round trip
	$writeSource = str_replace('</CodeGenSchema>', '<Class><Database TableName="plain"><Field Name="x" DataType="int" /></Database></Class></CodeGenSchema>', inventoryXml('<Indexes><Index Name="cid_attrib" Type="UNIQUE"><Field Name="cid" /><Field Name="attrib" PrefixLength="20" /></Index></Indexes>'));
	$xml = loadSchema($writeSource)->WriteXmlSchema();
	check('write: <Indexes> emitted', strpos($xml, '<Index Name="cid_attrib" Type="UNIQUE">') !== false && strpos($xml, '<Field Name="attrib" PrefixLength="20" />') !== false, $xml);
	check('write: no <Indexes> for a table without any', substr_count($xml, '<Indexes>') === 1, $xml);
	$reloaded = loadSchema($xml)->GetTable('inventory')->GetIndexes();
	check('write: round trip keeps type and prefix', ($reloaded['cid_attrib']['Type'] ?? '') === 'UNIQUE' && ($reloaded['cid_attrib']['Columns'][1]['PrefixLength'] ?? null) === 20, print_r($reloaded, true));

	// serialization
	$copy = unserialize(serialize($db));
	check('serialize: indexes survive', count($copy->GetTable('inventory')->GetIndexes()) === 1);
	check('serialize: version bumped', SmartDatabase::Version === "1.50");

	// inheritance
	$inherit = loadSchema('<?xml version="1.0" standalone="yes"?>
<CodeGenSchema xmlns="http://www.w3.org/2001/XMLSchema">
	<Class><Database TableName="base_stock" IsAbstract="true">
		<Field Name="pid" DataType="int" InputRequired="true" />
		<Field Name="qty" DataType="int" DefaultValue="0" InputRequired="true" />
		<Indexes><Index Name="pid_qty"><Field Name="pid" /><Field Name="qty" /></Index></Indexes>
	</Database></Class>
	<Class><Database TableName="child_stock" InheritsTableNames="base_stock">
		<Field Name="rowid" DataType="int" PrimaryKey="true" AutoIncrement="true" />
		<Indexes><Index Name="pid_rowid"><Field Name="pid" /><Field Name="rowid" /></Index></Indexes>
	</Database></Class>
</CodeGenSchema>');
	$childIndexes = $inherit->GetTable('child_stock')->GetIndexes();
	check('inherit: child gets parent index and keeps its own', isset($childIndexes['pid_qty']) && isset($childIndexes['pid_rowid']), print_r($childIndexes, true));

	// CREATE TABLE
	$stub = new StubDbManager();
	$messages = loadSchema(inventoryXml(ID_INVENTORY_XML), $stub)->SyncStructureToDatabase(false, array('backup-tables'=>false));
	$create = implode("\n", array_filter($stub->queries, function($q){ return stripos($q, 'CREATE TABLE') === 0; }));
	check('create: composite KEY in CREATE TABLE', strpos($create, ",KEY `id_inventory` (`id`,`inventory`)") !== false && strpos($create, ",KEY `id` (`id`)") !== false, $create);

	// sync validation
	$threw = false;
	try{ planSql(inventoryXml('<Indexes><Index Name="x"><Field Name="id" /><Field Name="nope" /></Index></Indexes>'), inventoryTable()); }
	catch(Exception $e){ $threw = strpos($e->getMessage(), 'nope') !== false; }
	check('sync: unknown column throws', $threw);
	$threw = false;
	try{ planSql(inventoryXml('<Indexes><Index Name="id"><Field Name="id" /><Field Name="inventory" /></Index></Indexes>'), inventoryTable()); }
	catch(Exception $e){ $threw = strpos($e->getMessage(), 'same name as column') !== false; }
	check('sync: name clash with an indexed column throws', $threw);
	list($alters) = planSql(inventoryXml('<Indexes><Index Name="cid"><Field Name="cid" /><Field Name="inventory" /></Index></Indexes>'), inventoryTable());
	check('sync: name matching an unindexed column is allowed', count($alters) === 1 && strpos($alters[0], 'ADD INDEX `cid` (`cid`,`inventory`)') !== false, implode("\n      ", $alters));

	// baseline: unchanged table, no composites
	list($alters) = planSql(inventoryXml(), inventoryTable());
	check('baseline: matching table plans no ALTER', count($alters) === 0, implode("\n      ", $alters));

	// add declared composite
	list($alters, $messages) = planSql(inventoryXml(ID_INVENTORY_XML), inventoryTable());
	check('add: one ADD INDEX planned', count($alters) === 1 && $alters[0] === 'ALTER TABLE `inventory` ADD INDEX `id_inventory` (`id`,`inventory`)', implode("\n      ", $alters));
	check('add: lock_wait_timeout set and restored', strpos($messages, 'SET SESSION lock_wait_timeout = 10') !== false && strpos($messages, 'SET SESSION lock_wait_timeout = @smartdb_lock_wait_timeout') !== false);
	check('add: no table backup for an index-only change', strpos($messages, 'Backing up table') === false && strpos($messages, 'CREATE TABLE `backup_') === false);

	// existing matching composite
	$withComposite = inventoryTable(array(indexRow('id_inventory', 1, 'id', 1), indexRow('id_inventory', 2, 'inventory', 1)));
	list($alters) = planSql(inventoryXml(ID_INVENTORY_XML), $withComposite);
	check('match: no ALTER when composite already matches', count($alters) === 0, implode("\n      ", $alters));

	// the bug this fixes: schema without <Indexes> used to DROP id_inventory
	list($alters, $messages) = planSql(inventoryXml(), $withComposite);
	check('undeclared: composite is not dropped', count($alters) === 0, implode("\n      ", $alters));
	check('undeclared: sync reports keeping it', strpos($messages, 'is not in the new structure. Keeping it.') !== false);

	// rows in reverse Seq order still parse correctly
	$reversed = inventoryTable(array(indexRow('id_inventory', 2, 'inventory', 1), indexRow('id_inventory', 1, 'id', 1)));
	list($alters) = planSql(inventoryXml(ID_INVENTORY_XML), $reversed);
	check('match: column order taken from Seq_in_index', count($alters) === 0, implode("\n      ", $alters));

	// composite whose lead column has no own index: MySQL reports Key=MUL for cid
	$leadNoOwn = inventoryTable(array(indexRow('cid_attrib', 1, 'cid', 1), indexRow('cid_attrib', 2, 'attrib', 1, 20)), 'MUL');
	list($alters, $messages) = planSql(inventoryXml(), $leadNoOwn);
	check('lead column: no ALTER and no DROP INDEX ``', count($alters) === 0, implode("\n      ", $alters));
	check('lead column: cid not reported as changed', strpos($messages, "Field '<b>cid</b>'") === false, $messages);

	// changed definition replaced in one statement
	list($alters) = planSql(inventoryXml('<Indexes><Index Name="id_inventory"><Field Name="id" /><Field Name="inventory" /><Field Name="cid" /></Index></Indexes>'), $withComposite);
	check('change: single DROP + ADD statement', count($alters) === 1 && $alters[0] === 'ALTER TABLE `inventory` DROP INDEX `id_inventory`, ADD INDEX `id_inventory` (`id`,`inventory`,`cid`)', implode("\n      ", $alters));
	list($alters) = planSql(inventoryXml('<Indexes><Index Name="id_inventory" Type="UNIQUE"><Field Name="id" /><Field Name="inventory" /></Index></Indexes>'), $withComposite);
	check('change: type change replaced', count($alters) === 1 && strpos($alters[0], 'ADD UNIQUE `id_inventory`') !== false, implode("\n      ", $alters));
	list($alters) = planSql(inventoryXml('<Indexes><Index Name="cid_attrib"><Field Name="cid" /><Field Name="attrib" PrefixLength="30" /></Index></Indexes>'), $leadNoOwn);
	check('change: prefix length change replaced', count($alters) === 1 && strpos($alters[0], '`attrib`(30)') !== false, implode("\n      ", $alters));

	// name already used by a single-column index that the sync keeps
	$singleNamedLikeComposite = inventoryTable();
	$singleNamedLikeComposite['indexes'][1]['Key_name'] = 'id_inventory';
	list($alters, $messages) = planSql(inventoryXml(ID_INVENTORY_XML), $singleNamedLikeComposite);
	check('collision: skipped with a warning', count($alters) === 0 && strpos($messages, "can't be added because a single-column index with that name already exists") !== false, implode("\n      ", $alters));

	// a column with two single-column indexes still gets its duplicate dropped (existing behavior)
	$dupSingle = inventoryTable(array(indexRow('id_2', 1, 'id', 1)));
	list($alters) = planSql(inventoryXml(), $dupSingle);
	check('existing behavior: duplicate single-column index still dropped', count($alters) === 1 && $alters[0] === 'ALTER TABLE `inventory` DROP INDEX `id_2`', implode("\n      ", $alters));

	// composite PRIMARY keys are left to the existing primary key logic
	$compositePk = array(
		'fields' => array(field('a', 'int unsigned', 'NO', 'PRI'), field('b', 'int unsigned', 'NO', 'PRI')),
		'indexes' => array(indexRow('PRIMARY', 1, 'a', 0), indexRow('PRIMARY', 2, 'b', 0)),
	);
	$stub = new StubDbManager();
	$stub->tables['pk_test'] = $compositePk;
	$messages = loadSchema('<?xml version="1.0" standalone="yes"?>
<CodeGenSchema xmlns="http://www.w3.org/2001/XMLSchema"><Class><Database TableName="pk_test">
	<Field Name="a" DataType="int" PrimaryKey="true" InputRequired="true" />
	<Field Name="b" DataType="int" PrimaryKey="true" InputRequired="true" />
</Database></Class></CodeGenSchema>', $stub)->SyncStructureToDatabase(false, array('backup-tables'=>false, 'debug-mode'=>true));
	check('composite primary key: not treated as a multi-column index', strpos($messages, 'Keeping it.') === false && strpos($messages, 'ALTER TABLE') === false, $messages);

	// failed ALTER is reported and the session timeout is still restored
	$failing = new class extends StubDbManager {
		public function Query($sql, $options=null){
			parent::Query($sql, $options);
			if(stripos($sql, 'ADD INDEX `id_inventory`') !== false) throw new Exception('Lock wait timeout exceeded; try restarting transaction');
			return true;
		}
	};
	$failing->tables['inventory'] = inventoryTable();
	$messages = loadSchema(inventoryXml(ID_INVENTORY_XML), $failing)->SyncStructureToDatabase(false, array('backup-tables'=>false));
	$last = end($failing->queries);
	check('failure: warning reported, sync continues', strpos($messages, "Index 'id_inventory' was not changed: Lock wait timeout exceeded") !== false);
	check('failure: lock_wait_timeout restored afterwards', $last === 'SET SESSION lock_wait_timeout = @smartdb_lock_wait_timeout', $last);

	// create=false skips adding
	$stub = new StubDbManager();
	$stub->tables['inventory'] = inventoryTable();
	$messages = loadSchema(inventoryXml(ID_INVENTORY_XML), $stub)->SyncStructureToDatabase(false, array('backup-tables'=>false, 'create'=>false));
	check('options: create=false adds nothing', count(array_filter($stub->queries, function($q){ return stripos($q, 'ALTER') === 0; })) === 0);

	// delete=false skips replacing a changed index
	$stub = new StubDbManager();
	$stub->tables['inventory'] = $withComposite;
	loadSchema(inventoryXml('<Indexes><Index Name="id_inventory"><Field Name="id" /><Field Name="cid" /></Index></Indexes>'), $stub)->SyncStructureToDatabase(false, array('backup-tables'=>false, 'delete'=>false));
	check('options: delete=false leaves a changed index alone', count(array_filter($stub->queries, function($q){ return stripos($q, 'ALTER') === 0; })) === 0);

	$planFor = function($xml, $tableName, $table){
		$stub = new StubDbManager();
		$stub->tables[$tableName] = $table;
		$messages = loadSchema($xml, $stub)->SyncStructureToDatabase(false, array('backup-tables'=>false, 'debug-mode'=>true));
		preg_match_all('/>>> SQL: (.*?)<br>/', $messages, $m);
		return array(array_values(array_filter($m[1], function($sql){ return stripos($sql, 'ALTER TABLE') === 0; })), $messages);
	};
	$wrap = function($tableName, $fieldsXml, $indexesXml=''){
		return '<?xml version="1.0" standalone="yes"?><CodeGenSchema xmlns="http://www.w3.org/2001/XMLSchema"><Class><Database TableName="'.$tableName.'">'.$fieldsXml.$indexesXml.'</Database></Class></CodeGenSchema>';
	};
	$noAddOrDrop = function($alters){
		foreach($alters as $sql){
			if(preg_match('/ ADD (INDEX|UNIQUE|FULLTEXT)|DROP (INDEX|PRIMARY)/i', $sql)) return false;
		}
		return true;
	};

	// compatibility: a hand-made composite still satisfies per-column declarations, as it did before
	list($alters) = $planFor($wrap('articles', '<Field Name="id" DataType="int" PrimaryKey="true" AutoIncrement="true" /><Field Name="title" DataType="varchar" MaxSize="255" FulltextIndex="true" /><Field Name="body" DataType="text" FulltextIndex="true" />'), 'articles', array(
		'fields' => array(field('id', 'int unsigned', 'NO', 'PRI', null, 'auto_increment'), field('title', 'varchar(255)', 'YES', 'MUL'), field('body', 'text', 'YES')),
		'indexes' => array(indexRow('PRIMARY', 1, 'id', 0), indexRow('ft', 1, 'title', 1, null, 'FULLTEXT'), indexRow('ft', 2, 'body', 1, null, 'FULLTEXT')),
	));
	check('compat: FULLTEXT composite satisfies per-column FulltextIndex (no ADD/DROP)', $noAddOrDrop($alters), implode("\n      ", $alters));

	$inventoryFieldsAllIndexed = '<Field Name="aid" DataType="int" IsUnique="true" PrimaryKey="true" AutoIncrement="true" /><Field Name="id" DataType="int" MaxSize="20" DefaultValue="0" InputRequired="true" NonuniqueIndex="true" /><Field Name="cid" DataType="int" MaxSize="20" DefaultValue="0" InputRequired="true" /><Field Name="attrib" DataType="text" /><Field Name="inventory" DataType="int" DefaultValue="0" InputRequired="true" NonuniqueIndex="true" />';
	list($alters) = $planFor($wrap('inventory', $inventoryFieldsAllIndexed), 'inventory', $withComposite);
	check('compat: NONUNIQUE composite satisfies a declared per-column index (no ADD INDEX(inventory))', $noAddOrDrop($alters), implode("\n      ", $alters));

	list($alters) = $planFor($wrap('pairs', '<Field Name="id" DataType="int" PrimaryKey="true" AutoIncrement="true" /><Field Name="a" DataType="int" InputRequired="true" IsUnique="true" /><Field Name="b" DataType="int" InputRequired="true" IsUnique="true" />'), 'pairs', array(
		'fields' => array(field('id', 'int unsigned', 'NO', 'PRI', null, 'auto_increment'), field('a', 'int', 'NO', 'MUL'), field('b', 'int', 'NO')),
		'indexes' => array(indexRow('PRIMARY', 1, 'id', 0), indexRow('a_b', 1, 'a', 0), indexRow('a_b', 2, 'b', 0)),
	));
	check('compat: UNIQUE composite satisfies per-column IsUnique (no ADD UNIQUE)', $noAddOrDrop($alters), implode("\n      ", $alters));

	// table without a PRIMARY KEY: MySQL reports a NOT NULL UNIQUE composite's columns as PRI
	list($alters, $messages) = $planFor($wrap('nopk', '<Field Name="a" DataType="int" InputRequired="true" /><Field Name="b" DataType="int" InputRequired="true" />', '<Indexes><Index Name="a_b" Type="UNIQUE"><Field Name="a" /><Field Name="b" /></Index></Indexes>'), 'nopk', array(
		'fields' => array(field('a', 'int', 'NO', 'PRI'), field('b', 'int', 'NO', 'PRI')),
		'indexes' => array(indexRow('a_b', 1, 'a', 0), indexRow('a_b', 2, 'b', 0)),
	));
	check('no PRIMARY: promoted UNIQUE composite does not trigger DROP PRIMARY KEY', count($alters) === 0, implode("\n      ", $alters));

	// prefix covering the whole varchar is reported by MySQL as Sub_part NULL
	list($alters) = $planFor($wrap('codes', '<Field Name="id" DataType="int" PrimaryKey="true" AutoIncrement="true" /><Field Name="cid" DataType="int" InputRequired="true" /><Field Name="code" DataType="varchar" MaxSize="50" InputRequired="true" />', '<Indexes><Index Name="cid_code"><Field Name="cid" /><Field Name="code" PrefixLength="50" /></Index></Indexes>'), 'codes', array(
		'fields' => array(field('id', 'int unsigned', 'NO', 'PRI', null, 'auto_increment'), field('cid', 'int', 'NO', 'MUL'), field('code', 'varchar(50)', 'NO')),
		'indexes' => array(indexRow('PRIMARY', 1, 'id', 0), indexRow('cid_code', 1, 'cid', 1), indexRow('cid_code', 2, 'code', 1)),
	));
	check('prefix: full-length varchar prefix does not loop', count($alters) === 0, implode("\n      ", $alters));

	// MySQL 8 functional key part (Column_name NULL)
	$functional = inventoryTable(array(indexRow('fn_idx', 1, null, 1), indexRow('fn_idx', 2, 'cid', 1)));
	list($alters) = planSql(inventoryXml(), $functional);
	check('functional key part: kept, no error', count($alters) === 0, implode("\n      ", $alters));

	// a composite that is being replaced no longer covers per-column declarations
	list($alters) = $planFor($wrap('pairs', '<Field Name="id" DataType="int" PrimaryKey="true" AutoIncrement="true" /><Field Name="a" DataType="int" InputRequired="true" IsUnique="true" /><Field Name="b" DataType="int" InputRequired="true" IsUnique="true" />', '<Indexes><Index Name="a_b"><Field Name="a" /><Field Name="b" /></Index></Indexes>'), 'pairs', array(
		'fields' => array(field('id', 'int unsigned', 'NO', 'PRI', null, 'auto_increment'), field('a', 'int', 'NO', 'MUL'), field('b', 'int', 'NO')),
		'indexes' => array(indexRow('PRIMARY', 1, 'id', 0), indexRow('a_b', 1, 'a', 0), indexRow('a_b', 2, 'b', 0)),
	));
	$joined = implode("\n", $alters);
	check('replace: per-column UNIQUE indexes added when the covering composite changes type', strpos($joined, 'ADD UNIQUE (`a`)') !== false && strpos($joined, 'ADD UNIQUE (`b`)') !== false && strpos($joined, 'DROP INDEX `a_b`, ADD INDEX `a_b`') !== false, $joined);

	// a composite with a different prefix does not satisfy a per-column declaration
	list($alters) = $planFor($wrap('named', '<Field Name="id" DataType="int" PrimaryKey="true" AutoIncrement="true" /><Field Name="name" DataType="varchar" MaxSize="100" NonuniqueIndex="true" IndexPrefixLength="50" /><Field Name="category" DataType="int" InputRequired="true" />'), 'named', array(
		'fields' => array(field('id', 'int unsigned', 'NO', 'PRI', null, 'auto_increment'), field('name', 'varchar(100)', 'YES', 'MUL'), field('category', 'int', 'NO')),
		'indexes' => array(indexRow('PRIMARY', 1, 'id', 0), indexRow('name_cat', 1, 'name', 1, 10), indexRow('name_cat', 2, 'category', 1)),
	));
	$joined = implode("\n", $alters);
	check('prefix compat: mismatched prefix adds a single-column index, composite kept', strpos($joined, 'ADD INDEX (`name`(50))') !== false && strpos($joined, 'DROP INDEX') === false, $joined);

	// index names are case-insensitive in MySQL
	$caseTable = new SmartTable('case_test');
	$caseTable->AddIndex('Idx', array('a', 'b'));
	$caseTable->AddIndex('idx', array('a', 'c'));
	$caseIndexes = $caseTable->GetIndexes();
	check('case: same name in another case replaces', array_keys($caseIndexes) === array('idx') && $caseIndexes['idx']['Columns'][1]['Name'] === 'c', print_r($caseIndexes, true));
	check('case: replaceExisting=false keeps the original', $caseTable->AddIndex('IDX', array('x', 'y'), 'NONUNIQUE', false) === false && array_keys($caseTable->GetIndexes()) === array('idx'));

	// ReadDb parsing
	require_once(dirname(__FILE__).'/../ReadDb/ReadDb_MySQL.php');
	$parsed = ReadDb_MySQL::ParseMultiColumnIndexes(array_merge($leadNoOwn['indexes'], array(indexRow('ft', 1, 'attrib', 1, null, 'FULLTEXT'), indexRow('ft', 2, 'cid', 1, null, 'FULLTEXT'))));
	check('readdb: composites parsed, PRIMARY and single-column skipped', array_keys($parsed) === array('cid_attrib', 'ft'), print_r($parsed, true));
	check('readdb: prefix and FULLTEXT type kept', $parsed['cid_attrib']['Columns'][1]['PrefixLength'] === 20 && $parsed['ft']['Type'] === 'FULLTEXT', print_r($parsed, true));
}
catch(Throwable $e){
	$failed++;
	echo "FAIL  unexpected exception: ".$e->getMessage()."\n".$e->getTraceAsString()."\n";
}
finally{
	array_map('unlink', glob($tmpDir.'/*.xml'));
	@rmdir($tmpDir);
}

echo "\n$passed passed, $failed failed\n";
exit($failed ? 1 : 0);
