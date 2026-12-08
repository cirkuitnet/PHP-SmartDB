<?
/*!
 * PHP SmartDb
 * http://www.phpsmartdb.com/
 *
 * Copyright 2011, Cirkuit Networks
 * Dual licensed under the MIT or GPL Version 2 licenses.
 * http://www.phpsmartdb.com/license
 */
require_once(dirname(__FILE__).'/../ReadDb/ReadDb_MySQL.php');
/**
 * This class will update a database to match a given db structure schema (described below)
 */
/**
 * This class will update a database to match a given db structure schema (described below)
 *
 * -- db structure layout guide --
 * ``` php
 * array(
 * 	"<table name>"=>array(
 * 		"<column name>"=>array(
 * 			"Field"=>"<column name>",
 * 			"Type"=>"<column type>",
 * 			"Null"=>"<YES|NO>",
 * 			"Key"=>"<PRI|UNI|MUL|empty>", //note: PRI=Primary Key, UNI=Unique index, MUL=multiple... seems to mean the same as UNI though
 * 			"Default"=>"<default value|empty>",
 * 			"Extra"=>"<auto_increment|DEFAULT_GENERATED|empty>",
 * 			"Collation"=>"<utf8_general_ci|utf8mb4_unicode_ci|utf8mb4_general_ci|latin1_swedish_ci|empty>", //other collations can easily be added if needed
 * 			"IndexType"=>"<UNIQUE|NONUNIQUE|FULLTEXT|empty>", //UNIQUE when Key=PRI,UNI, or MUL. MUL could also mean NONUNIQUE. FULLTEXT for fulltext index
 * 		),
 * 		...(more columns)...
 * 		"__indexes"=>array( //optional multi-column indexes
 * 			"<index name>"=>array("Type"=>"<NONUNIQUE|UNIQUE>", "Columns"=>array(array("Name"=>"<column name>", "PrefixLength"=>"<int|null>"), ...)),
 * 		),
 * 	),
 * 	...(more tables)...
 * )
 * ```
 *
 * --- EXAMPLE ---
 * ``` php
 * function getDbStructure(){
 * 	return array(
 * 		"Template"=>array(
 * 			"TemplateId"=>array(
 * 				"Field"=>"TemplateId",
 * 				"Type"=>"int(1) unsigned",
 * 				"Null"=>"NO",
 * 				"Key"=>"PRI",
 * 				"Default"=>"",
 * 				"Extra"=>"auto_increment",
 *				"Collation"=>"",
 *				"IndexType"=>"UNIQUE",
 * 			),
 * 			"Name"=>array(
 * 				"Field"=>"Name",
 * 				"Type"=>"varchar(255)",
 * 				"Null"=>"NO",
 * 				"Key"=>"UNI",
 * 				"Default"=>"",
 * 				"Extra"=>"",
 *				"Collation"=>"",
 *				"IndexType=>"",
 * 			),
 * 			"Html"=>array(
 * 				"Field"=>"Html",
 * 				"Type"=>"text",
 * 				"Null"=>"YES",
 * 				"Key"=>"",
 * 				"Default"=>"",
 * 				"Extra"=>"",
 *				"Collation"=>"utf8_general_ci",
 *				"IndexType"=>"FULLTEXT", //i.e. fulltext index on this column
 * 			),
 * 			"__sqlCreateTable"=>"
 * 				CREATE TABLE `Template` (
 *  					 `TemplateId` int(1) UNSIGNED NOT NULL AUTO_INCREMENT
 * 					,`Name` varchar(255) NOT NULL UNIQUE
 * 					,`Html` text NULL
 * 					,PRIMARY KEY (`TemplateId`)
 * 				);
 * 			"
 * 		)
 * );
 * ```
 * @package SmartDatabase
 */
class SyncDb_MySQL {

	private $_dbManager;

	private $_tablesBackedUp;
	private $_tablesCreated;

	private $_keysToAdd;
	private $_indexesToAdd;
	private $_fulltextToAdd;
	private $_keysToDrop;
	private $_indexesToDrop;
	private $_fieldsToUpdate;
	private $_autoIncrementFields;

	private $_lastSyncResults;
	private $_lastSyncResultsMessage = "";

	private function Initialize(){
		$this->_tablesBackedUp = array();
		$this->_tablesCreated = array();
		$this->_keysToAdd = array();
		$this->_indexesToAdd = array();
		$this->_fulltextToAdd = array();
		$this->_keysToDrop = array();
		$this->_indexesToDrop = array();
		$this->_fieldsToUpdate = array();
		$this->_lastSyncResults = array();
		$this->_autoIncrementFields = array();
	}

	//options... all booleans
	private $_backupTables;
	private $_doInsert;
	private $_doUpdate;
	private $_doDelete;
	private $_debugMode;

	// Hold an instance of the class
	private static $instance;

	//only allow the singleton to access this class
	private function __construct(){
	}

	// The singleton method
	public static function Instance()
	{
		if (!isset(self::$instance)) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	public function DoSync($dbManager, $newDbStructure, $backupTables=true, $doInsert=true, $doUpdate=true, $doDelete=true, $debugMode=false){
		$this->_dbManager = $dbManager;
		$this->_backupTables = $backupTables;
		$this->_doInsert = $doInsert;
		$this->_doUpdate = $doUpdate;
		$this->_doDelete = $doDelete;
		$this->_debugMode = $debugMode;
		$this->_lastSyncResultsMessage = "";
		$this->Initialize();

		foreach($newDbStructure as $tableName=>$newFields){ //for each table
			$this->_dbManager->Query("show table status like '$tableName'");
			if ($this->_dbManager->NumRows() == 0) { //table does not exist
				$this->Message("Table '<b>$tableName</b>' does not exist.");
				$this->CreateTable($tableName, $newFields);
			}
			else { //table exists
				$this->Message("Table '<b>$tableName</b>' exists. Comparing all fields and properties...");

				//lookup indexes on this table ("SHOW FULL FIELDS" doesnt provide all of this)
				$dbManager->Query('SHOW INDEX FROM `'.$tableName.'`');
				$indexRows = $dbManager->FetchAssocList();

				$currentMultiColumnIndexes = ReadDb_MySQL::ParseMultiColumnIndexes($indexRows);
				$declaredIndexesByLower = array();
				foreach(($newFields['__indexes'] ?? array()) as $declaredIndexName=>$declaredIndex){
					$declaredIndexesByLower[strtolower($declaredIndexName)] = $declaredIndex;
				}
				$multiColumnLeadColumns = array();
				$multiColumnAllMembers = array();
				$multiColumnMembers = array();
				foreach($currentMultiColumnIndexes as $currentIndexName=>$currentMultiColumnIndex){
					$multiColumnLeadColumns[strtolower((string)$currentMultiColumnIndex['Columns'][0]['Name'])] = true;
					foreach($currentMultiColumnIndex['Columns'] as $memberColumn){
						$multiColumnAllMembers[strtolower((string)$memberColumn['Name'])] = true;
					}
					$declaredIndex =$declaredIndexesByLower[strtolower($currentIndexName)] ?? null;
					if($declaredIndex !== null && !$this->MultiColumnIndexMatches($currentMultiColumnIndex, $declaredIndex)) continue;
					foreach($currentMultiColumnIndex['Columns'] as $memberColumn){
						$multiColumnMembers[strtolower((string)$memberColumn['Name'])][] = array(
							'IndexName' => $currentIndexName,
							'Type' => $currentMultiColumnIndex['Type'],
							'PrefixLength' => (int)$memberColumn['PrefixLength']
						);
					}
				}
				$hasPrimaryIndex = false;
				foreach($indexRows as $indexRow){
					if($indexRow['Key_name'] === 'PRIMARY'){
						$hasPrimaryIndex = true;
						break;
					}
				}

				//get indexes by columnname
				$indexesFinal = array();
				foreach($indexRows as $indexRow){
					if(isset($currentMultiColumnIndexes[$indexRow['Key_name']])) continue;
					$fieldName = $indexRow['Column_name']; //get column for this index

					//force index type to FULLTEXT or UNIQUE. if not fulltext, assume it's a unique
					if($indexRow['Index_type'] !== "FULLTEXT"){
						//Index_type == BTREE
						if($indexRow['Non_unique']){
							$indexRow['Index_type'] = "NONUNIQUE";
						}
						else{
							$indexRow['Index_type'] = "UNIQUE";
						}
					}

					//if an index exists for this column already, remove it
					$setIndex = true;
					if(!empty($indexesFinal[$fieldName])){
						//an index exists already
						$thisIndexName = $indexRow['Key_name']; //ie PRIMARY, 'id', whatever. references the index
						$oldIndexName = $indexesFinal[$fieldName]['IndexName']; //ie PRIMARY, 'id', whatever. references the index

						if($thisIndexName !== "PRIMARY"){
							//this index is not our PRIMARY index, so let's remove it
							$this->_indexesToDrop[$tableName][$fieldName][] = $thisIndexName;
							$setIndex = false; //dont use this index
						}
						else {
							//this index may be our PRIMARY index, so let's remove the OLD index
							$this->_indexesToDrop[$tableName][$fieldName][] = $oldIndexName;
						}
					}

					if($setIndex){
						$indexesFinal[$fieldName]['IndexName'] = $indexRow['Key_name']; //ie PRIMARY, 'id', whatever. references the index
						$indexesFinal[$fieldName]['IndexType'] = $indexRow['Index_type']; //ie FULLTEXT, UNIQUE, or NONUNIQUE
						$indexesFinal[$fieldName]['IndexPrefixLength'] = $indexRow['Sub_part']; //ie NULL or <int> of index prefix length (size of characters to index, needed for text/blob columns)
					}
				}

				//get regular column properties of the table
				$this->_dbManager->Query("SHOW FULL FIELDS FROM `$tableName`");
				$result = $this->_dbManager->FetchAssocList();

				//first- delete fields and 'track' updates, removal of keys, and removal of indexes
				$fieldsDeleted=0;
				$currentFields = [];
				foreach ($result as $currentField) { //for each field in this table
					$fieldName = $currentField['Field'];
					$currentFields[$fieldName] = $currentField;

					//convert hex to ascii for comparison of default binary column data
					if($currentField['Default'] && (strpos($currentField['Type'],'binary')===0)){
						if( (strpos($currentField['Default'],'0x')===0) && ctype_xdigit( ltrim($currentField['Default'],"0x") )){ //verify we have a hex valus
							$currentField['Default'] = chr( hexdec($currentField['Default']) ); //convert the hex value to a character
						}
					}

					$fieldNameLower = strtolower($fieldName);
					if(!isset($indexesFinal[$fieldName]) && !empty($newFields[$fieldName]['IndexType']) && $newFields[$fieldName]['Key'] !== 'PRI'){
						foreach(($multiColumnMembers[$fieldNameLower] ?? array()) as $member){
							if($member['Type'] !== $newFields[$fieldName]['IndexType'] || $member['PrefixLength'] !== (int)$newFields[$fieldName]['IndexPrefixLength']) continue;
							$indexesFinal[$fieldName] = array(
								'IndexName' => $member['IndexName'],
								'IndexType' => $newFields[$fieldName]['IndexType'],
								'IndexPrefixLength' => $newFields[$fieldName]['IndexPrefixLength']
							);
							break;
						}
					}
					$isPromotedPrimary = (!$hasPrimaryIndex && $currentField['Key'] === 'PRI' && isset($multiColumnAllMembers[$fieldNameLower]));
					if((isset($multiColumnLeadColumns[$fieldNameLower]) && $currentField['Key'] !== 'PRI') || $isPromotedPrimary){
						$currentField['Key'] = (($indexesFinal[$fieldName]['IndexType'] ?? null) === "FULLTEXT" ? "MUL" : "");
					}

					//set indexes. "IndexType" is not provided in the $currentField assoc ("SHOW FULL FIELDS FROM `$tableName`" doesn't provide this)
					$indexType = $indexesFinal[$fieldName]['IndexType'] ?? null;
					if($indexType){ //see if indexType is set
						$currentField['IndexType'] = $indexType;
						$currentField['IndexName'] = $indexesFinal[$fieldName]['IndexName'];
						$currentField['IndexPrefixLength'] = $indexesFinal[$fieldName]['IndexPrefixLength'];

						//if key is not yet set, we need it for non-fulltext indexes.
						if(!$currentField['Key'] && $indexType !== "FULLTEXT"){
							if($indexType == 'UNIQUE') $currentField['Key'] = "UNI"; //unique
							else $currentField['Key'] = "MUL"; //nonunique
						}
					}
					else{
						$currentField['IndexType'] = ""; //need this field for sync
						//$currentField['IndexName'] = ""; //dont need this for sync
						$currentField['IndexPrefixLength'] = "";
					}

					if(!isset($newFields[$fieldName])){
						$this->Message(" ---- Field '<b>$fieldName</b>' does not exist in new structure.");
						$fieldsDeleted += $this->DeleteField($tableName, $fieldName); //delete rows in current db table that are not in new db structure
					}
					else {
						//Message(" ---- Field '<b>".$fieldName."</b>' exists. Comparing properties...");
						$this->CheckForFieldUpdates($tableName, $currentField, $newFields[$fieldName]);
						$newDbStructure[$tableName][$fieldName]['verified']=true; //mark field as found in current db table
					}
					
					//track auto_increment columns as these are really picky in how they need adjusted with indexes
					if( stripos($currentField['Extra'], 'auto_increment') !== false ){
						$this->_autoIncrementFields[$tableName][$fieldName] = $currentField;
					}
				}
				$this->_lastSyncResults[$tableName]['deleted']=$fieldsDeleted;

				list($multiColumnIndexesToDrop, $multiColumnIndexesToAdd) = $this->PlanMultiColumnIndexes($tableName, $indexRows, $currentMultiColumnIndexes, $newFields['__indexes'] ?? array());

				//1: drop keys and indexes, EXCLUDING auto_increment columns
				//NOTE: mysql will error if there is an auto_increment column without an index defined
				$this->DropAllKeys($tableName, false);
				
				//2: update fields that already exist. exclude auto_increment in this iteration as the auto_increment column *must* have a key which comes below. then we update the column to auto_increment after key is created
				//also, if primary key is being modified, it needs to remain "NOT NULL" until primary key definition is removed
				if(!empty($this->_fieldsToUpdate[$tableName])) {
					foreach($this->_fieldsToUpdate[$tableName] as $fieldName=>$newField){
						if($currentFields[$fieldName]["Key"] === 'PRI') $newField['Null'] = 'NO';  //All parts of a PRIMARY KEY must be NOT NULL. this is temporary so we can remove 'auto_increment', then we'll add null back later after primary key index is removed
						$this->UpdateField($tableName, $newField, false);
					}
				}
				
				//3: now drop remaining keys and indexes THAT ARE auto_increment columns
				//NOTE: mysql will error if there is an auto_increment column without an index defined
				$this->DropAllKeys($tableName, true);

				//4: then add indexes on fields that already exist
				if(!empty($this->_indexesToAdd[$tableName])){
					foreach($this->_indexesToAdd[$tableName] as $indexName=>$indexProperties){
						$indexType = $indexProperties['indexType'];
						$indexPrefixLength = $indexProperties['indexPrefixLength'] ?? null;
						$unique = ($indexType == "UNIQUE"); //indexType can be UNIQUE or NONUNIQUE
						$this->AddIndex($tableName, $indexName, $unique, $indexPrefixLength);
					}
				}

				//	add fulltext indexes on fields that already exist
				if(!empty($this->_fulltextToAdd[$tableName])){
					foreach($this->_fulltextToAdd[$tableName] as $fieldName=>$indexName){
						$this->AddFulltextIndex($tableName, $indexName);
					}
				}

				//	add new keys on fields that already exist
				if(!empty($this->_keysToAdd[$tableName])){
					foreach($this->_keysToAdd[$tableName] as $fieldName=>$keyName){
						$this->AddPrimaryKey($tableName, $keyName);
					}
				}
							
				//5: update fields that already exist to their final structure (includes auto-increment)
				$fieldsUpdated=0;
				if(!empty($this->_fieldsToUpdate[$tableName])){
					foreach($this->_fieldsToUpdate[$tableName] as $fieldName=>$newField){
						$fieldsUpdated += $this->UpdateField($tableName, $newField, true);
					}
				}

				$this->_lastSyncResults[$tableName]['updated']=$fieldsUpdated;

				//6: insert new fields (including keys and indexes on those fields)
				$this->InsertNewFields($newDbStructure, $tableName);

				//7: multi-column indexes
				foreach($multiColumnIndexesToAdd as $indexName=>$index){
					$this->AddMultiColumnIndex($tableName, $indexName, $index, $multiColumnIndexesToDrop[$indexName] ?? null);
				}
			}
		}

		$this->BuildResults();

		return $this->_lastSyncResultsMessage;
	}
	
	//drop keys and indexes, EXCLUDING auto_increment columns
	//NOTE: mysql will error if there is an auto_increment column without an index defined
	private function DropAllKeys($tableName, $onlyAutoIncrementColumns){
		if( !empty($this->_keysToDrop[$tableName]) || !empty($this->_indexesToDrop[$tableName]) ){
			//drop indexes
			if(!empty($this->_indexesToDrop[$tableName])){
				foreach($this->_indexesToDrop[$tableName] as $fieldName=>$indexNamesArr){
					$isAutoIncrementColumn = !empty($this->_autoIncrementFields[$tableName][$fieldName]);
					if( ($onlyAutoIncrementColumns && $isAutoIncrementColumn) || (!$onlyAutoIncrementColumns && !$isAutoIncrementColumn) ){
						foreach($indexNamesArr as $indexName){
							$this->DropIndex($tableName, $indexName);
						}
					}
				}
			}

			//drop keys
			if(!empty($this->_keysToDrop[$tableName])){
				foreach($this->_keysToDrop[$tableName] as $fieldName){
					$isAutoIncrementColumn = !empty($this->_autoIncrementFields[$tableName][$fieldName]);
					if( ($onlyAutoIncrementColumns && $isAutoIncrementColumn) || (!$onlyAutoIncrementColumns && !$isAutoIncrementColumn) ){
						$this->DropPrimaryKey($tableName); //should only be one
					}
				}
			}
		}
	}

	private function BuildResults(){
		$this->Message();
		$this->Message(" **** TABLE SYNC RESULTS **** ");
		foreach($this->_lastSyncResults as $tableName=>$statuses){
			$this->Message("'<b>$tableName</b>': <b>".$statuses['inserted']."</b> fields inserted - <b>".$statuses['updated']."</b> fields updated - <b>".$statuses['deleted']."</b> fields deleted");
		}
		foreach($this->_tablesCreated as $tableName){
			$this->Message("'<b>$tableName</b>' created.");
		}
	}

	//inserts any fields in $newDbStructure that do not have the ['verified'] flag set
	private function InsertNewFields($newDbStructure, $tableName){
		if(array_search((string)$tableName, (array)$this->_tablesCreated)!==false) return; //table was created by us now. no need to check it
		$numFieldsInserted = 0;
		foreach($newDbStructure[$tableName] as $fieldName=>$properties){
			if(strcmp($fieldName,"__sqlCreateTable")==0 || strcmp($fieldName,"__indexes")==0) continue; //skip this entry
			if(!isset($properties['verified'])){ //if verified flag is not set, field doesnt exist in db
				$this->Message(" ---- Field '<b>$fieldName</b>' does not exist in database.");
				$numFieldsInserted += $this->InsertField($tableName, $properties);
			}
		}
		$this->_lastSyncResults[$tableName]['inserted']=$numFieldsInserted;
	}


	//compares the two fields, adding the fields to $this->_fieldsToUpdate[], $this->_indexesToDrop[], and/or $this->_keysToDrop[] if necessary
	private function CheckForFieldUpdates($tableName, $currentField, $newField){
		//print_r($currentField);
		//print_r($newField);

		$fieldName = $currentField['Field'];
		$updateField = false;
		$dropIndex = false;
		$dropPrimaryKey = false;
		$addIndex = false;
		$indexType = null;
		$indexPrefixLength = null;
		$addFulltextIndex = false;
		$addPrimaryKey = false;

		//go through all properties to see what (if anything) needs updated
		foreach ($currentField as $property=>$val) {
			switch ($property){
				//properties to ignore
				case "Privileges":
				case "Comment":
				case "IndexName":
					break;

				//Collation is a special case. Ignore it always unless it's set in the new structure
				case "Collation":
					if($newField["Collation"] && strcmp($currentField["Collation"], $newField["Collation"])!=0) {
						$this->Message(" ---- Field '<b>$fieldName</b>' :: Property '<b>$property</b>' difference. Current: '<b>".($currentField[$property]!==""?$currentField[$property]:"(not set)")."</b>', New: '<b>".($newField[$property]!==""?$newField[$property]:"(not set)")."</b>'");

						//Collation only applies to string types: "CHAR, VARCHAR, the TEXT types, ENUM, and SET data types"
						if(!$this->IsValidCollation($newField['Type'])){
							//data type does not suppport collations
							$this->Message(" ------ <i><b>WARNING:</b> COLLATION is only valid for data types: CHAR, VARCHAR, TEXT, ENUM, and SET. <b>SKIPPING COLLATION!</b></i>");
							break;
						}
						else{ //valid collation
							$updateField=true;
						}
					}
					break;

				//check for index type changes (ie fulltext)
				case "IndexType":
					if($currentField["IndexType"] != $newField["IndexType"] || $currentField['IndexPrefixLength'] != $newField["IndexPrefixLength"]){
						$this->Message(" ---- Field '<b>$fieldName</b>' :: Property '<b>$property</b>' difference. Current: '<b>"
							. ($currentField[$property] !== "" ? $currentField[$property] : "(not set)") . " - IndexPrefixLength: ".($currentField['IndexPrefixLength'] ? $currentField['IndexPrefixLength'] : "(not set)")
							. "</b>', New: '<b>"
							. ($newField[$property] !== "" ? $newField[$property] : "(not set)") . " - IndexPrefixLength: ".($newField['IndexPrefixLength'] ? $newField['IndexPrefixLength'] : "(not set)")
							. "</b>'");
						$updateField=true;

						$indexPrefixLength = $newField["IndexPrefixLength"];
						if($currentField["IndexType"] === $newField["IndexType"]){ //if index types are the same, only index prefix length changed
							if($newField["IndexType"]==="FULLTEXT"){
								//IndexPrefixLength not supported on fulltext indexes - https://dev.mysql.com/doc/refman/8.4/en/column-indexes.html
							}
							else {
								$dropIndex = true;
								$addIndex = true;
								$indexType = $newField["IndexType"];
							}
						}
						else{ //index types are different
							if($currentField["IndexType"]==="FULLTEXT" && $newField["IndexType"]!=="FULLTEXT")
								$dropIndex = true;
							else if($currentField["IndexType"]!=="FULLTEXT" && $newField["IndexType"]==="FULLTEXT")
								$addFulltextIndex = true;

							if($currentField["IndexType"]==="UNIQUE" && $newField["IndexType"]!=="UNIQUE")
								$dropIndex = true;
							else if($currentField["IndexType"]!=="UNIQUE" && $newField["IndexType"]==="UNIQUE")
							{ $addIndex = true; $indexType = "UNIQUE"; }

							if($currentField["IndexType"]==="NONUNIQUE" && $newField["IndexType"]!=="NONUNIQUE")
								$dropIndex = true;
							else if($currentField["IndexType"]!=="NONUNIQUE" && $newField["IndexType"]==="NONUNIQUE")
							{ $addIndex = true; $indexType = "NONUNIQUE"; }
						}
						
						if($currentField['Key'] == 'PRI'){
							$dropIndex = false; //we drop primary keys elsewhere
						}
						if($newField['Key'] == 'PRI'){
							$addIndex = false; //we drop primary keys elsewhere
						}
					}
					break;

				default:
					if (strcmp($currentField[$property], $newField[$property])!=0) {
						//"Key" special case where MUL==UNI
						if($property=="Key" && $currentField[$property]=="MUL" && $newField[$property]=="UNI") break;
						
						//"Extra" has special case in MySQL v8+ for date/time columns with CURRENT_TIMESTAMP set. this DEFAULT_GENERATED flag gets added too. just skip it for now as it causes unnecessary syncs that do nothing
						if($property=="Extra" && $currentField[$property]=="DEFAULT_GENERATED") break;

						$this->Message(" ---- Field '<b>$fieldName</b>' :: Property '<b>$property</b>' difference. Current: '<b>".($currentField[$property]!==""?$currentField[$property]:"(not set)")."</b>', New: '<b>".($newField[$property]!==""?$newField[$property]:"(not set)")."</b>'");
						$updateField=true;

						//check for primary/unique key changes
						if($property=="Key"){ //remove primary key
							if($currentField[$property]=="PRI" && $newField[$property]!="PRI")
								$dropPrimaryKey = true;
							if(($currentField[$property]=="UNI" || $currentField[$property]=="MUL") && $newField[$property]!="UNI" && $newField["IndexType"]!=="FULLTEXT")
								$dropIndex = true;
							if($currentField[$property]!="PRI" && $newField[$property]=="PRI")
								$addPrimaryKey = true;
							if(($currentField[$property]!="UNI" && $currentField[$property]!="MUL") && $newField[$property]=="UNI" && $newField["IndexType"]!=="FULLTEXT")
							{ $addIndex = true; $indexType = "UNIQUE"; }
							if(($currentField[$property]!="UNI" && $currentField[$property]!="MUL") && $newField[$property]=="MUL" && $newField["IndexType"]!=="FULLTEXT")
							{ $addIndex = true; $indexType = "NONUNIQUE"; }
						}


					}

			} //end switch
		} //end foreach

		if($updateField){ //regular update
			$this->_fieldsToUpdate[$tableName][$fieldName] = $newField;
		}
		if($dropIndex){ //remove unique or fulltext index
			$this->_indexesToDrop[$tableName][$fieldName][] = $currentField['IndexName'];
		}
		if($dropPrimaryKey){ //remove primary key
			$this->_keysToDrop[$tableName][$fieldName] = $fieldName;
		}
		if($addIndex){ //add unique index
			$this->_indexesToAdd[$tableName][$fieldName] = [
				'indexType' => $indexType,
				'indexPrefixLength' => $indexPrefixLength
			];
		}
		if($addFulltextIndex){ //add fulltext index
			$this->_fulltextToAdd[$tableName][$fieldName] = $fieldName;
		}
		if($addPrimaryKey){ //add primary key
			$this->_keysToAdd[$tableName][$fieldName] = $fieldName;
		}
	}

	/************* SQL ***************/
	private function BackupTable($tableName){
		if($this->_backupTables == false ) {
			$this->Message(" -------- <i>Skipping backing up table</i>");
			return 0;
		}
		$backupTableName = "backup_".$tableName."_".date('Ymd_His');
		$this->Message("-------- <i>Backing up table '$tableName' to '$backupTableName'...</i>");

		$this->Query("CREATE TABLE `$backupTableName` LIKE `$tableName`"); //copy structure with keys and indexes
		$this->Query("INSERT `$backupTableName` SELECT * FROM `$tableName`"); //copy data

		return 1;
	}

	private function AddPrimaryKey($tableName, $fieldName){
		if($this->_doInsert == false ) {
			$this->Message(" -------- <i>Skipping adding primary key</i>");
			return 0;
		}
		$this->BackupTableIfNeeded($tableName);
		$this->Message(" -------- <i>Adding Primary Key '$fieldName' on Table '$tableName'</i>");
		$this->Query("ALTER TABLE `$tableName` ADD PRIMARY KEY (`$fieldName`)");
		return 1;
	}

	private function AddIndex($tableName, $fieldName, $unique, $prefixLength=null){
		if($this->_doInsert == false ) {
			$this->Message(" -------- <i>Skipping adding index</i>");
			return 0;
		}
		$this->BackupTableIfNeeded($tableName);
		$this->Message(" -------- <i>Adding Index '$fieldName' on Table '$tableName'</i>");

		if($unique) $indexType = "UNIQUE";
		else $indexType = "INDEX"; //non-unique index

		$this->Query("ALTER TABLE `$tableName` ADD $indexType (`$fieldName`".( $prefixLength ? "($prefixLength)" : "").")");
		return 1;
	}

	private function AddFulltextIndex($tableName, $fieldName){
		if($this->_doInsert == false ) {
			$this->Message(" -------- <i>Skipping adding fulltext index</i>");
			return 0;
		}
		$this->BackupTableIfNeeded($tableName);
		$this->Message(" -------- <i>Adding Fulltext Index '$fieldName' on Table '$tableName'</i>");
		$this->Query("ALTER TABLE `$tableName` ADD FULLTEXT (`$fieldName`)");
		return 1;
	}

	private function DropPrimaryKey($tableName){
		if($this->_doDelete == false ) {
			$this->Message(" -------- <i>Skipping droping primary key</i>");
			return 0;
		}
		$this->BackupTableIfNeeded($tableName);
		$this->Message(" -------- <i>Dropping Primary Key on Table '$tableName'</i>");
		$this->Query("ALTER TABLE `$tableName` DROP PRIMARY KEY");
		return 1;
	}

	private function DropIndex($tableName, $fieldName){
		if($this->_doDelete == false ) {
			$this->Message(" -------- <i>Skipping dropping index</i>");
			return 0;
		}
		$this->BackupTableIfNeeded($tableName);
		$this->Message(" -------- <i>Dropping Index '$fieldName' on Table '$tableName'</i>");
		$this->Query("ALTER TABLE `$tableName` DROP INDEX `$fieldName`");
		return 1;
	}

	private function DropFulltextIndex($tableName, $fieldName){
		$this->DropIndex($tableName, $fieldName);
	}

	const MULTI_COLUMN_INDEX_LOCK_WAIT_TIMEOUT = 10;

	private function PlanMultiColumnIndexes($tableName, $indexRows, $currentIndexes, $newIndexes){
		$toDrop = array();
		$toAdd = array();

		$currentNamesByLower = array();
		foreach($currentIndexes as $indexName=>$index){
			$currentNamesByLower[strtolower($indexName)] = $indexName;
		}
		$allIndexNamesLower = array();
		foreach($indexRows as $indexRow){
			$allIndexNamesLower[strtolower($indexRow['Key_name'])] = true;
		}
		$queuedForDropLower = array();
		foreach(($this->_indexesToDrop[$tableName] ?? array()) as $indexNamesArr){
			foreach($indexNamesArr as $queuedName){
				$queuedForDropLower[strtolower((string)$queuedName)] = true;
			}
		}

		$newNamesLower = array();
		foreach($newIndexes as $indexName=>$newIndex){
			$lowerName = strtolower($indexName);
			$newNamesLower[$lowerName] = true;
			$currentName = $currentNamesByLower[$lowerName] ?? null;
			if($currentName !== null){
				if($this->MultiColumnIndexMatches($currentIndexes[$currentName], $newIndex)) continue;
				$this->Message(" ---- Index '<b>$indexName</b>' difference. Current: '<b>".$this->DescribeMultiColumnIndex($currentIndexes[$currentName])."</b>', New: '<b>".$this->DescribeMultiColumnIndex($newIndex)."</b>'");
				if($this->_doDelete == false || $this->_doInsert == false){
					$this->Message(" -------- <i>Skipping changing index</i>");
					continue;
				}
				$toDrop[$indexName] = $currentName;
				$toAdd[$indexName] = $newIndex;
			}
			else if(isset($allIndexNamesLower[$lowerName]) && !isset($queuedForDropLower[$lowerName])){
				$this->Message(" ---- <i><b>WARNING:</b> Index '<b>$indexName</b>' can't be added because a single-column index with that name already exists. <b>SKIPPING!</b></i>");
			}
			else{
				$this->Message(" ---- Index '<b>$indexName</b>' (".$this->DescribeMultiColumnIndex($newIndex).") does not exist in database.");
				$toAdd[$indexName] = $newIndex;
			}
		}

		foreach($currentIndexes as $indexName=>$currentIndex){
			if(!isset($newNamesLower[strtolower($indexName)])){
				$this->Message(" ---- Index '<b>$indexName</b>' (".$this->DescribeMultiColumnIndex($currentIndex).") is not in the new structure. Keeping it.");
			}
		}

		return array($toDrop, $toAdd);
	}

	private function MultiColumnIndexMatches($currentIndex, $newIndex){
		if($currentIndex['Type'] !== $newIndex['Type']) return false;
		if(count($currentIndex['Columns']) !== count($newIndex['Columns'])) return false;
		foreach($newIndex['Columns'] as $i=>$newColumn){
			$currentColumn = $currentIndex['Columns'][$i];
			if(strcasecmp((string)$currentColumn['Name'], (string)$newColumn['Name']) !== 0) return false;
			if((int)($currentColumn['PrefixLength'] ?? 0) !== (int)($newColumn['PrefixLength'] ?? 0)) return false;
		}
		return true;
	}

	private function DescribeMultiColumnIndex($index){
		$columns = array();
		foreach($index['Columns'] as $column){
			$columns[] = $column['Name'].(!empty($column['PrefixLength']) ? "(".(int)$column['PrefixLength'].")" : "");
		}
		return $index['Type']." (".implode(", ", $columns).")";
	}

	private function AddMultiColumnIndex($tableName, $indexName, $index, $replaceIndexName=null){
		if($this->_doInsert == false ) {
			$this->Message(" -------- <i>Skipping adding index</i>");
			return 0;
		}
		$columnsSql = array();
		foreach($index['Columns'] as $column){
			$columnsSql[] = "`".$column['Name']."`".(!empty($column['PrefixLength']) ? "(".(int)$column['PrefixLength'].")" : "");
		}
		$addSql = "ADD ".($index['Type'] === "UNIQUE" ? "UNIQUE" : "INDEX")." `$indexName` (".implode(",", $columnsSql).")";

		if($replaceIndexName !== null && !$this->_debugMode){
			$this->_dbManager->Query('SHOW INDEX FROM `'.$tableName.'`');
			$replaceIndexStillExists = false;
			foreach($this->_dbManager->FetchAssocList() as $indexRow){
				if(strcasecmp($indexRow['Key_name'], $replaceIndexName) === 0){
					$replaceIndexStillExists = true;
					break;
				}
			}
			if(!$replaceIndexStillExists) $replaceIndexName = null;
		}

		if($replaceIndexName !== null){
			$this->Message(" -------- <i>Replacing Index '$replaceIndexName' with '$indexName' on Table '$tableName'</i>");
			$sql = "ALTER TABLE `$tableName` DROP INDEX `$replaceIndexName`, $addSql";
		}
		else{
			$this->Message(" -------- <i>Adding Index '$indexName' on Table '$tableName'</i>");
			$sql = "ALTER TABLE `$tableName` $addSql";
		}

		$this->Query("SET @smartdb_lock_wait_timeout = @@SESSION.lock_wait_timeout");
		$this->Query("SET SESSION lock_wait_timeout = ".self::MULTI_COLUMN_INDEX_LOCK_WAIT_TIMEOUT);
		$added = 1;
		try{
			$this->Query($sql);
		}
		catch(Exception $e){
			$this->Message(" -------- <i><b>WARNING:</b> Index '$indexName' was not changed: ".htmlspecialchars($e->getMessage())."</i>");
			$added = 0;
		}
		$this->Query("SET SESSION lock_wait_timeout = @smartdb_lock_wait_timeout");
		return $added;
	}

	private function CreateTable($tableName, $fields){
		if($this->_doInsert == false ) {
			$this->Message(" -------- <i>Skipping creating table</i>");
			return 0;
		}
		$this->Message(" -------- <i>Creating Table '$tableName'</i>");
		$this->Query($fields['__sqlCreateTable']);
		$this->_tablesCreated[] = $tableName;
		return 1;
	}

	private function InsertField($tableName, $newDbField){
		if($this->_doInsert == false ) {
			$this->Message(" -------- <i>Skipping inserting field</i>");
			return 0;
		}
		$this->BackupTableIfNeeded($tableName);
		$this->Message(" -------- <i>Inserting '".$newDbField['Field']."'".($newDbField['Key']=="PRI"?" as Primary Key":"")."</i>");
		$null = ($newDbField['Null']=="YES"?"NULL":"NOT NULL");

		//compile default value for CURRENT_TIMESTAMP
		$default = "";
		if($newDbField['Default']!=""){
			$dataTypeLower = strtolower($newDbField['Type']);
			if( strpos($dataTypeLower,'enum')!==0 && strpos($dataTypeLower,'set')!==0 && (strpos($dataTypeLower,'text')!==false || strpos($dataTypeLower,'blob')!==false) ){
				// blob/text types cant have default values in mysql. make sure it's not an enum/set though that may contain the text 'text' or 'blob'
				$this->Message(" ---------- <i><b>WARNING:</b> '".$newDbField['Field']."' is type '".$newDbField['Type']." which does not support default values. <b>Default value '".$newDbField['Default']."' ignored.</b></i>");
				$default = "";
			}
			else if( ($dataTypeLower == 'timestamp' || $dataTypeLower == 'datetime') && stripos($newDbField['Default'], 'CURRENT_TIMESTAMP')!==false ){ //note this covers CURRENT_TIMESTAMP or current_timestamp() for mariadb
				//no quotes around default value for CURRENT_TIMESTAMP or current_timestamp()
				$default = "DEFAULT {$newDbField['Default']}";
			}
			else{
				//quote default value
				$default = "DEFAULT '{$newDbField['Default']}'";
			}
		}

		$unique = ($newDbField['Key']=="UNI"?"UNIQUE":"");
		$primary = ($newDbField['Key']=="PRI"?", ADD PRIMARY KEY ({$newDbField['Field']})":"");
		$this->Query("ALTER TABLE `$tableName` ADD `{$newDbField['Field']}` {$newDbField['Type']} $null $default {$newDbField['Extra']} $unique $primary");
		return 1;
	}

	private function DeleteField($tableName, $fieldName){
		if($this->_doDelete == false ) {
			$this->Message(" -------- <i>Skipping deleting field</i>");
			return 0;
		}
		$this->BackupTableIfNeeded($tableName);
		$this->Message(" -------- <i>Deleting '$fieldName'</i>");
		$this->Query("ALTER TABLE `$tableName` DROP `$fieldName`");
		return 1;
	}

	//does not update indexes/primary keys. use AddPrimaryKey and AddIndex for that...
	private function UpdateField($tableName, $newDbField, $includeAutoIncrement=true){
		if($this->_doUpdate == false ) {
			if($includeAutoIncrement) $this->Message(" -------- <i>Skipping updating field</i>");
			return 0;
		}
		$this->BackupTableIfNeeded($tableName);
		if($includeAutoIncrement) $this->Message(" -------- <i>Updating '".$newDbField['Field']."'</i>");

		$collation = $this->GetCollationSql($newDbField);
		$null = ($newDbField['Null']=="YES"?"NULL":"NOT NULL");

		//compile default value
		$default = "";
		if($newDbField['Default']!=""){
			$dataTypeLower = strtolower($newDbField['Type']);
			if( strpos($dataTypeLower,'enum')!==0 && strpos($dataTypeLower,'set')!==0 && (strpos($dataTypeLower,'text')!==false || strpos($dataTypeLower,'blob')!==false) ){
				// blob/text types cant have default values in mysql
				$this->Message(" ---------- <i><b>WARNING:</b> '".$newDbField['Field']."' is type '".$newDbField['Type']." which does not support default values. <b>Default value ignored!</b></i>");
				$default = "";
			}
			else if( ($dataTypeLower == 'timestamp' || $dataTypeLower == 'datetime') && strtoupper($newDbField['Default']) == 'CURRENT_TIMESTAMP'){
				//no quotes around default value for CURRENT_TIMESTAMP or current_timestamp()
				$default = "DEFAULT {$newDbField['Default']}";
			}
			else{
				//quote default value
				$default = "DEFAULT '{$newDbField['Default']}'";
			}
		}

		$auto_increment = ($includeAutoIncrement ? $newDbField['Extra'] : '');

		$this->Query("ALTER TABLE `$tableName` CHANGE `{$newDbField['Field']}` `{$newDbField['Field']}` {$newDbField['Type']} $collation $null $default $auto_increment");
		return 1;
	}

	//Collation only applies to string types: "CHAR, VARCHAR, the TEXT types, ENUM, and SET data types"
	//returns TRUE if collation is valid for the given data type, false if not
	//reference: http://dev.mysql.com/doc/refman/5.0/en/string-type-overview.html
	private function IsValidCollation($dataType){
		$dataTypeLower = strtolower($dataType);
		if( strpos($dataTypeLower,"char")!==false	   //char and varchar
			|| strpos($dataTypeLower,"text")!==false	//tinytext, text, mediumtext, and longtext
			|| strpos($dataTypeLower,"enum")!==false	//enum
			|| strpos($dataTypeLower,"set")!==false ){  //set
			return true; //valid
		}
		return false; //not valid
	}

	private function GetCollationSql($dbField){
		if(!$dbField["Collation"]) return '';
		if(!$this->IsValidCollation($dbField['Type'])) return ''; //Collation only applies to string types: "CHAR, VARCHAR, the TEXT types, ENUM, and SET data types"

		//forced character set
		//reference: http://dev.mysql.com/doc/refman/5.0/en/charset-charsets.html
		switch($dbField["Collation"]){
			case "utf8_general_ci":
				return "CHARACTER SET utf8 COLLATE utf8_general_ci";

			case "utf8mb4_unicode_ci":
				return "CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci";
			
			case "utf8mb4_general_ci":
				return "CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci";

			case "latin1_swedish_ci":
				return "CHARACTER SET latin1 COLLATE latin1_swedish_ci";

			//no need for more yet. also may need to add a collation option
			default:
				throw new Exception("Unsupported Collation '".$dbField["Collation"]."' set for column: '".$dbField['Field']."'");
		}
	}

	/************* UTIL ***************/
	private function BackupTableIfNeeded($tableName){
		if(array_search($tableName,$this->_tablesBackedUp)===false){ //table not yet backed up
			$this->BackupTable($tableName, $tableName);
			array_push($this->_tablesBackedUp, $tableName);
		}
	}
	private function Query($sql){
		if($this->_debugMode){ $this->Message(">>> SQL: $sql"); }
		else{ $this->_dbManager->Query($sql); }
	}
	private function Message($str=""){
		//echo $str."<br>\n";
		$this->_lastSyncResultsMessage .= $str."<br>\n";
	}
}
