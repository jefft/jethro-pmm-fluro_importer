<?php
declare(strict_types=1);

const JETHRO_HOSTNAME='fluroimport.easyjethro.com.au';
const IMPORTED_PERSONS_CREATORID = 1; // imported Persons will have this _person as their 'creator'
const IMPORTED_PERSONS_STATUS = 1; // Imported Persons will have their status set to this (in setPeoplesCongregationsAndStatus) if they belong to a congregation (are in a congregation group). Usually 1 = Core
const ONEOFF_EVENTS_PERSON_GROUP_CATEGORY = 'One-off Events'; // A Person Group Category the importer will create (if not existing) to house groups representing one-off events.
const ARCHIVED_GROUP_MEMBERSHIP_STATUS = 'Archived'; // ID of 'Archived' group membership status. People who aren't in a group now, but were once, are added to groups with this status so that attendance stats are correct.

/**
 * Get a Jethro group name for a given Fluro team name. Normally the mapping is 1-1, but that may be overridden here, e.g. renaming 'ABC 10am' to 'ABC 10am Attendance'.
 * @param $fluroTeamTitle
 * @return string
 */
function translateFluroTeamNameToJethroGroupName($fluroTeamTitle): string
{
	return match ($fluroTeamTitle) {
		'Ash 10am' => 'ASH 10am Attendance',
		'FD 10' => 'FD 10am Attendance',
		default => $fluroTeamTitle ?? '',
	};
}

/**
 * Infer meeting time from event track title.
 * @param string $eventTrackTitle E.g., "ASH 10am Service"
 * @return string E.g., "ash_1000"
 * @throws Exception
 */
function inferMeetingTime(string $eventTrackTitle): string
{
	// Strip trailing " Service"
	$eventTrackTitle = preg_replace('/ Service$/', '', $eventTrackTitle);

	// Extract time: look for \d+(?::\d+)?(?:am|pm)?i
	if (preg_match('/(\d{1,2})(?::(\d{2}))?(am|pm)?/i', $eventTrackTitle, $matches)) {
		$hour = (int)$matches[1];
		$min = isset($matches[2]) ? (int)$matches[2] : 0;
		$ampm = strtolower($matches[3] ?? '');

		if ($ampm === 'pm' && $hour < 12) {
			$hour += 12;
		} elseif ($ampm === 'am' && $hour === 12) {
			$hour = 0;
		}

		$time = sprintf('%02d%02d', $hour, $min);

		// Prefix: extract prefix like ASH -> ash
		$prefix = strtolower(preg_replace('/\s*\d+.*$/', '', $eventTrackTitle));

		return trim($prefix.'_'.$time);
	}

	// Special cases
	if ($eventTrackTitle == "Mobile Community Pantry") return "mcp_1030";

	// Default if no time found
	throw new RuntimeException("Could not infer a meeting time for congregation '$eventTrackTitle'. Please special-case it in the code");
}

function translateFluroTrackNameToJethroCongregationName(string $eventTrackTitle): string
{
	return match ($eventTrackTitle) {
		"CCIW 5:30pm" => 'ASH 5:30pm',
		default => preg_replace('/ Service$/', '', $eventTrackTitle),
	};
}


// CLI import script for Fluro data into Jethro
// Throws exceptions instead of dying on errors for better stack traces

include_once 'fluroobjects.php';
if (php_sapi_name() !== 'cli') {
	throw new RuntimeException("This script must be run from the command line\n");
}

// Bootstrap Jethro environment
$_SERVER['HTTP_HOST'] = JETHRO_HOSTNAME;
define('JETHRO_ROOT', dirname(dirname(__FILE__)));
set_include_path(get_include_path().PATH_SEPARATOR.JETHRO_ROOT);
require_once JETHRO_ROOT.'/conf.php';
define('DB_MODE', 'private');

require_once JETHRO_ROOT.'/include/general.php';
require_once JETHRO_ROOT.'/include/init.php';
require_once JETHRO_ROOT.'/include/user_system.class.php';
$GLOBALS['user_system'] = new User_System();
$GLOBALS['user_system']->setCLIScript();

require_once JETHRO_ROOT.'/include/system_controller.class.php';
$GLOBALS['system'] = System_Controller::get();

// Instantiate StaticFluroData object
$fluroData = new StaticFluroData('flurodata/importable');

// Global array for team to congregation mapping
$GLOBALS['congregationForTeam'] = array();

// Global array for definition to group category mapping
$GLOBALS['categoryForDefinition'] = array();

require_once 'db_objects/family.class.php';
require_once 'db_objects/person.class.php';
require_once 'db_objects/congregation.class.php';
require_once 'db_objects/age_bracket.class.php';
require_once 'db_objects/service_component.class.php';

// Main execution
echo "Starting Fluro importer...\n";
function setErrorHander()
{
	set_error_handler(function ($errno, $errstr, $errfile, $errline) {
		if (error_reporting() & $errno) {
			throw new ErrorException($errstr, 0, $errno, $errfile, $errline);
		}
	});

}

/**
 * Create extref table if it doesn't exist.
 * @throws Exception
 */
function createExtrefTable(): void
{
	echo "Creating extref table...\n";

	// Create extref table with proper indexes
	$sql = "CREATE TABLE IF NOT EXISTS extref (
		id INT(11) NOT NULL,
		table_name VARCHAR(50) NOT NULL,
		externalid CHAR(255) NOT NULL,
		UNIQUE KEY unique_id_table (table_name, id),
		UNIQUE KEY unique_externalid (externalid),
		KEY idx_table_name (table_name),
		KEY idx_externalid (externalid)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Fluro import artifact: records which table rows were created from Fluro (externalid)'";

	$res = $GLOBALS['db']->query($sql);
	if (!$res) throw new RuntimeException("ERROR: Failed to create extref table\n");

	echo "Extref table created.\n";
}

/**
 * Create an extref row for a created Jethro record.
 * @param string $tableName The Jethro table name (e.g., 'family', '_person')
 * @param int $id The ID of the record in the Jethro table
 * @param string $externalId The external ID from Fluro
 */
function createExtrefRow(string $tableName, int $id, string $externalId): void
{
	assertExtrefRowDoesNotAlreadyExist($tableName, $id, $externalId);

	$sql = "INSERT INTO extref (table_name, id, externalid) VALUES ("
		.$GLOBALS['db']->quote($tableName).", "
		.$id.", "
		.$GLOBALS['db']->quote($externalId).")";

	$GLOBALS['db']->query($sql); // Ignore errors if duplicate
}

/**
 * @param string $tableName The Jethro table name (e.g., 'family', '_person')
 * @param int $id The ID of the record in the Jethro table
 * @param string $externalId The external ID from Fluro
 * @throws Exception
 */
function assertExtrefRowDoesNotAlreadyExist(string $tableName, int $id, string $externalId): void
{
	$stmt = $GLOBALS['db']->prepare("select * from extref where table_name = ? and externalid = ?");
	$stmt->execute([$tableName, $externalId]);
	$row = $stmt->fetch();
	if ($row) {
		throw new RuntimeException("ERROR: Fluro object identified as externalId '$externalId' was already mapped to Jethro $tableName {$row['id']}, and cannot also be mapped to $id");
	}
}

/**
 * Create 'Date of Birth' custom field if it doesn't exist.
 * @return int Custom field ID
 * @throws Exception
 */
function getDateOfBirthCustomField(): int
{
	static $dobCustomFieldId;
	if (!$dobCustomFieldId) {
		$existing = $GLOBALS['system']->getDBObjectData('custom_field', ['name' => 'Date of Birth']);
		if (!empty($existing)) {
			echo "'Date of Birth' custom field exists with ID $dobCustomFieldId\n";
			$dobCustomFieldId = key($existing);
		} else {
			$dobCustomFieldId = createDateOfBirthCustomField();
		}
	}
	return $dobCustomFieldId;
}

/**
 * @throws Exception
 */
function createDateOfBirthCustomField(): int
{
	// SQL from CLAUDE.md, but without ID to auto-assign
	$sql = "INSERT INTO custom_field (name, `rank`, type, allow_multiple, show_add_family, searchable, heading_before, divider_before, params, tooltip)
            VALUES ('Date of Birth', 0, 'date', '', '1', '', '', '', 'a:5:{s:10:\"allow_note\";b:0;s:16:\"allow_blank_year\";b:1;s:5:\"regex\";s:0:\"\";s:8:\"template\";s:0:\"\";s:11:\"allow_other\";b:0;}', '')";
	$res = $GLOBALS['db']->query($sql);
	if (!$res) throw new RuntimeException("ERROR: Failed to create DOB custom field\n");

	$id = (int)$GLOBALS['db']->lastInsertId();
	createExtrefRow('custom_field', $id, 'hardcoded:dateofbirth');
	echo "'Date of Birth' custom field created with ID $id\n";
	return $id;
}

/**
 * @throws Exception
 */
function getOneoffEventsPersonGroupCategory(): int
{
	static $categoryId;
	if (!$categoryId) {
		$categoryId = getImportedGroupCategoryId('hardcoded:oneoffevents');
		if (!$categoryId) $categoryId = createOneoffEventsPersonGroupCategory();
	}
	return $categoryId;
}

/**
 * @throws Exception
 */
function createOneoffEventsPersonGroupCategory(): int
{
	$cat = new Person_Group_Category();
	$cat->setValue('name', ONEOFF_EVENTS_PERSON_GROUP_CATEGORY);

	if (!$cat->create()) {
		throw new RuntimeException("ERROR: Failed to create group category ".ONEOFF_EVENTS_PERSON_GROUP_CATEGORY."\n");
	}
	createExtrefRow('person_group_category', (int)$cat->id, 'hardcoded:oneoffevents');
	return (int)$cat->id;
}


/**
 * Import congregations from Fluro event tracks.
 * @throws Exception
 */
function importCongregations(): void
{
	global $fluroData;
	echo "Importing congregations...\n";

	$tracks = $fluroData->getEventTrackCongregations();

	foreach ($tracks as $track) {
		$trackTitle = translateFluroTrackNameToJethroCongregationName($track['title']);

		// Check if exists
		$existing = $GLOBALS['system']->getDBObjectData('congregation', ['name' => $trackTitle]);
		if (!empty($existing)) {
			echo "Congregation '$trackTitle' already exists, skipping\n";
			continue;
		}

		$cong = new Congregation();
		$cong->setValue('long_name', $trackTitle);
		$cong->setValue('name', $trackTitle);
		$cong->setValue('holds_persons', 1);
		$cong->setValue('attendance_recording_days', 127); // Sunday
		$cong->setValue('meeting_time', inferMeetingTime($track['title']));

		if (!$cong->create()) {
			throw new RuntimeException("ERROR: Failed to create congregation '$trackTitle'\n");
		}

		try {
			createExtrefRow('congregation', (int)$cong->id, $track['_id']);
		} catch (Exception $e) {
			throw new RuntimeException("Failed to create extref mapping from congregation '$trackTitle' ($cong->id) to Fluro track '{$track['_id']}': ".$e->getMessage(), 0, $e);
		}

		echo "Created congregation '$trackTitle'\n";
	}

	echo "Congregations imported.\n";
}


/**
 * Rename groups associated with congregations to follow the naming convention.
 */
function renameCongregationGroups(): void
{
	global $fluroData;
	echo "Renaming congregation groups...\n";
	$GLOBALS['db']->query("delete from _person_group JOIN congregation_group ON _person_group.id = congregation_group.groupid");

	$congregations = $GLOBALS['db']->queryAll("SELECT id, long_name FROM congregation JOIN extref USING (id) WHERE table_name='congregation'", null, null, false);

	foreach ($congregations as $congregation) {
		try {
			$groupId = getCongregationGroup($congregation['id']);
			if ($groupId) {
				// Rename the group to "{$congregation['long_name']} Attendance"
				$newName = $congregation['long_name'].' Attendance';
				$GLOBALS['db']->query('UPDATE _person_group SET name = '.$GLOBALS['db']->quote($newName).', attendance_recording_days=1 WHERE id = '.$groupId);
				echo "Renamed group $groupId to '$newName'\n";
			}
		} catch (Exception $e) {
			echo "Warning: Could not rename group for congregation {$congregation['id']}: ".$e->getMessage()."\n";
		}
	}

	echo "Congregation groups renamed.\n";
}

/**
 * Import families from Fluro.
 * @throws Exception
 */
function importFamilies(): void
{
	global $fluroData;
	echo "Importing families...\n";

	$families = $fluroData->getContent(FluroDefinition::family);

	foreach ($families as $famData) {
		importFamilyFromRecord($famData);
	}

	echo "Families imported.\n";
}

/**
 * Import a single family from a Fluro family record.
 * @param array $famData The family record data from Fluro
 * @throws Exception
 */
function importFamilyFromRecord(array $famData): void
{
	// Check if exists
	$existing = $GLOBALS['db']->queryOne("SELECT id FROM family JOIN extref USING (id) WHERE table_name='family' and externalid = ".$GLOBALS['db']->quote($famData['_id']));
	if ($existing) {
//		echo "Family '{$famData['title']}' already exists, skipping\n";
		return;
	}

	$fam = new Family();
	$fam->setValue('family_name', $famData['title']);
	if (isset($famData['address'])) {
		$fam->setValue('address_street', $famData['address']['addressLine1'] ?? '');
		$fam->setValue('address_suburb', $famData['address']['suburb'] ?? '');
		$fam->setValue('address_state', cleanupAddressState($famData['address']['state'] ?? ''));
		$fam->setValue('address_postcode', $famData['address']['postalCode'] ?? '');
	}
	$fam->setValue('home_tel', isset($famData['phoneNumbers']) && is_array($famData['phoneNumbers']) ? reset($famData['phoneNumbers']) : '');
	$fam->setValue('status', getFamilyStatus($famData['status'] ?? ''));
	$fam->setValue('creator', 1);

	if (!$fam->create()) {
		throw new RuntimeException("ERROR: Failed to create family '{$famData['title']}'\n");
	}
	try {
		createExtrefRow('family', (int)$fam->id, $famData['_id']);
	} catch (Exception $e) {
		throw new RuntimeException("Failed to create extref row for family '{$famData['title']}': ".$famData['_id'], 0, $e);
	}
	echo "Created family '{$famData['title']}'\n";
}

/**
 * Calculate age from DOB or age field.
 * @param array $personData
 * @return int|null Age in years or null
 */
function calculateAge(array $personData): ?int
{
	if (!empty($personData['dob'])) {
		try {
			$dob = new DateTime($personData['dob']);
			$now = new DateTime();
			return $now->diff($dob)->y;
		} catch (Exception) {
			// Ignore
		}
	}
	return isset($personData['age']) && is_numeric($personData['age']) ? (int)$personData['age'] : null;
}

/**
 * Get age bracket ID based on age.
 * @param int|null $age
 * @return int Age bracket ID
 */
function getAgeBracketId(?int $age): int
{
	static $ageBracketIds = null;
	static $defaultId = null;

	// Cache age bracket mappings on first call
	if ($ageBracketIds === null) {
		$defaultId = $GLOBALS['db']->queryOne("SELECT id FROM age_bracket WHERE is_default = 1 LIMIT 1");
		$ageBracketIds = array(
			'Adult' => $GLOBALS['db']->queryOne("SELECT id FROM age_bracket WHERE label = 'Adult'"),
			'High school' => $GLOBALS['db']->queryOne("SELECT id FROM age_bracket WHERE label = 'High school'"),
			'Primary school' => $GLOBALS['db']->queryOne("SELECT id FROM age_bracket WHERE label = 'Primary school'"),
			'Infants school' => $GLOBALS['db']->queryOne("SELECT id FROM age_bracket WHERE label = 'Infants school'"),
			'Preschool' => $GLOBALS['db']->queryOne("SELECT id FROM age_bracket WHERE label = 'Preschool'"),
			'Toddler' => $GLOBALS['db']->queryOne("SELECT id FROM age_bracket WHERE label = 'Toddler'"),
			'Baby' => $GLOBALS['db']->queryOne("SELECT id FROM age_bracket WHERE label = 'Baby'")
		);
	}

	if ($age === null) return $defaultId;
	if ($age >= 18) return $ageBracketIds['Adult'];
	if ($age >= 13) return $ageBracketIds['High school'];
	if ($age >= 5) return $ageBracketIds['Primary school'];
	if ($age >= 3) return $ageBracketIds['Infants school'];
	if ($age >= 2) return $ageBracketIds['Preschool'];
	if ($age >= 1) return $ageBracketIds['Toddler'];
	return $ageBracketIds['Baby'];
}

/**
 * Parse DOB to YYYY-MM-DD.
 * @param string $dob ISO string
 * @return string|null YYYY-MM-DD or null
 */
function parseDob(string $dob): ?string
{
	try {
		$dt = new DateTime($dob);
		return $dt->format('Y-m-d');
	} catch (Exception) {
		return null;
	}
}

/**
 * Returns a Fluro type ('date', 'string', 'reference', 'boolean') for field $fieldKey in details sheet $definitionName.
 * @param string $definitionName
 * @param string $fieldKey
 * @return string|null The field type or null
 */
function getFluroFieldType(string $definitionName, string $fieldKey): ?string
{
	global $fluroData;
	static $fieldTypes = null;

	if ($fieldTypes === null) {
		$jq = '[.definitions[] | .definitionName as $dn | .fields[] | .key as $key | .type as $type | ._id as $id | [$dn + ":" + $key, $type]] | map({key: .[0], value: .[1]}) | from_entries';
		$jsonStr = $fluroData->jqQuery($jq, $fluroData->getTypeDefinition(FluroDefinition::contactdetail));
//		$command = "cat fluroimporter/flurodata/defined/contactdetail.json | jq '[.definitions[] | .definitionName as \$dn | .fields[] | .key as \$key | .type as \$type | ._id as \$id | [\$dn + \":\" + \$key, \$type]] | map({key: .[0], value: .[1]}) | from_entries'";
//		exec($command, $output, $returnCode);
//		if ($returnCode !== 0) {
//			return null;
//		}
		$fieldTypes = json_decode($jsonStr, true);
		if ($fieldTypes === null) {
			return null;
		}
	}

	return $fieldTypes["$definitionName:$fieldKey"] ?? null;
}

/**
 * Interpret gender for Jethro.
 * @param string $gender
 * @return string
 */
function getGender(string $gender): string
{
	return ($gender === 'unknown') ? '' : $gender;
}

/**
 * Apply address state mappings for Australian states.
 * @param string $input State name to clean up
 * @return string|null Cleaned up state code or null
 */
function cleanupAddressState(string $input): ?string
{
	// Uppercase the input first
	$input = strtoupper($input);

	$replacementStates = array(
		"AUSTRALIA" => '',
		"NEW SOUTH WALES" => "NSW",
		"CO" => "",
		"NY" => "NT",
		"SYDNEY" => "NSW",
		"SIDNEY" => "NSW",
		"VICTORIA" => "VIC",
		"QUEENSLAND" => "QLD"
	);

	return $replacementStates[$input] ?? $input;
}

/**
 * Set phone numbers from Fluro person data into Jethro person object.
 * @param Person $person The Person object to populate
 * @param array $personData The Fluro person data containing phoneNumbers array
 */
function setPhoneNumbers(Person $person, array $personData): void
{
	// Handle phone numbers - Fluro may have multiple phoneNumbers
	if (!empty($personData['phoneNumbers']) && is_array($personData['phoneNumbers'])) {
		foreach ($personData['phoneNumbers'] as $phoneNum) {
			if (!empty($phoneNum)) {
				// Convert internationalized Australian mobile numbers (11 digits starting with 614) to local format
				if (strlen($phoneNum) === 11 && str_starts_with($phoneNum, '614')) {
					$phoneNum = '0'.substr($phoneNum, 3);
				}

				if (is_valid_phone_number($phoneNum, $person->fields['mobile_tel']['formats'])) {
					$person->setValue('mobile_tel', $phoneNum);
				} elseif (is_valid_phone_number($phoneNum, $person->fields['work_tel']['formats'])) {
					$person->setValue('work_tel', $phoneNum);
				} else {
					$first = $personData['firstName'] ?? '';
					$last = hard_trim($personData['lastName']) ?? '<unset>';
					echo("ERROR: Phone number '$phoneNum' does not match mobile or work format for person '$first $last'\n");
				}
			}
		}
	}
}

/**
 * Get archived person status ID.
 * @return int
 */
function getArchivedPersonStatusId()
{
	static $id = null;
	if ($id === null) {
		$id = $GLOBALS['db']->queryOne("SELECT id FROM person_status WHERE label = 'Archived'");
		if (!$id) throw new RuntimeException("ERROR: There is no 'Archived' person status defined\n");
	}
	return $id;
}

/**
 * Get contact person status ID.
 * @return int
 */
function getContactId(): int
{
	static $id = null;
	if ($id === null) {
		$id = $GLOBALS['db']->queryOne("SELECT id FROM person_status WHERE label = 'Contact'");
		if (!$id) throw new RuntimeException("ERROR: There is no 'Contact' person status defined\n");
	}
	return $id;
}

/**
 * Get family status from Fluro status.
 * @param string $fluroStatus Fluro family status ('active', 'archived')
 * @return string Jethro family status ('current', 'archived')
 */
function getFamilyStatus(string $fluroStatus): string
{
	return $fluroStatus === 'active' ? 'current' : 'archived';
}


/**
 * Get imported group category ID by definition name.
 * @param string $definitionName
 * @return int|null Category ID or false if not found
 */
function getImportedGroupCategoryId(string $definitionName): int|false
{
	return $GLOBALS['db']->queryOne("SELECT id FROM person_group_category JOIN extref USING (id) WHERE table_name='person_group_category' AND externalid = ".$GLOBALS['db']->quote($definitionName));
}

/**
 * Create custom fields from Fluro contactdetail definitions.
 */
function createCustomFields(): void
{
	global $fluroData;
	echo "Creating custom fields...\n";

	$json = $fluroData->getTypeDefinition(FluroDefinition::contactdetail);
	$definitions = json_decode($json, true);
	if ($definitions === null || !isset($definitions['definitions'])) {
		throw new RuntimeException("ERROR: Invalid contactdetail.json or missing definitions\n");
	}

	foreach ($definitions['definitions'] as $definition) {
		$customFieldGroupHeading = $definition['title'] ?? '';
		$customFieldGroupDefinition = $definition['definitionName'] ?? '';

		if (isset($definition['fields']) && is_array($definition['fields'])) {
			foreach ($definition['fields'] as $index => $field) {
				$fieldName = $field['title'] ?? '';
				$fieldKey = $field['key'] ?? '';
				if (!$fieldName) continue;

				// Map types
				$fieldType = $field['type'] ?? '';
				$mappedType = match ($fieldType) {
					'date' => 'date',
					'boolean' => 'select',
					default => 'text',
				};

				// Check if exists
				$existing = $GLOBALS['system']->getDBObjectData('custom_field', ['name' => $fieldName]);
				if (!empty($existing)) {
					echo "Custom field '$fieldName' already exists, skipping\n";
					continue;
				}

				// Create custom field
				require_once 'db_objects/custom_field.class.php';
				$cf = new Custom_Field();
				$cf->setValue('name', $fieldName);
				$cf->setValue('type', $mappedType);
				$cf->setValue('show_add_family', 1); // or appropriate
				$cf->setValue('searchable', 1); // optional
				if ($customFieldGroupHeading) {
					$cf->setValue('heading_before', $customFieldGroupHeading);
					$customFieldGroupHeading = null; // set to null as instructed
				}

				$fieldId = null;
				$cf->create();
				$fieldId = (int)$cf->id; // Assuming getId() method exists

				// Create extref row for this custom field
				createExtrefRow('custom_field', $fieldId, "$customFieldGroupDefinition:$fieldKey");

				echo "Created custom field '$fieldName'\n";

				// If boolean, create 'Yes' and 'No' options
				if ($fieldType == 'boolean' && $fieldId) {
					require_once 'db_objects/custom_field_option.class.php';
					$yes = new Custom_Field_Option();
					$yes->setValue('fieldid', $fieldId);
					$yes->setValue('value', 'Yes');
					$yes->create();

					$no = new Custom_Field_Option();
					$no->setValue('fieldid', $fieldId);
					$no->setValue('value', 'No');
					$no->create();

					echo "Added 'Yes' and 'No' options to boolean field '$fieldName'\n";
				}
			}
		}
	}

	echo "Custom fields created.\n";
}

/**
 * Fluro 'teams' map to Jethro groups, and each team object has a type - either the base 'Group / Team', or a subdefinition thereof ("Congregation Group", "Kids Groups", "Serving Team", "Mailing List" etc). This function goes through the available subdefinitions and creates a group category for each.
 */
function importGroupCategories(): void
{
	global $fluroData;
	echo "Importing group categories...\n";

	$json = $fluroData->getTypeDefinition(FluroDefinition::team);
	$teams = json_decode($json, true);
	if ($teams === null || !isset($teams['definitions'])) {
		throw new RuntimeException("ERROR: Invalid team.json or missing definitions\n");
	}

	$GLOBALS['system']->includeDBClass('person_group_category');

	foreach ($teams['definitions'] as $fluroDefinition) {
		$title = $fluroDefinition['title'] ?? '';
		if (empty($title)) continue;

		if (personGroupCategoryAlreadyImported($fluroDefinition)) continue;

		$cat = new Person_Group_Category();
		$cat->setValue('name', $title);

		if (!$cat->create()) {
			throw new RuntimeException("ERROR: Failed to create group category '$title'\n");
		}
		try {
			createExtrefRow('person_group_category', (int)$cat->id, 'definition:'.$fluroDefinition['definitionName'] ?? '');
		} catch (Exception $e) {
			throw new RuntimeException("Failed to create extref row mapping person_group_category '$title' ($cat->id) to : ".$fluroDefinition['definitionName'], 0, $e);
		}

		echo "Created group category '$title'\n";
	}
	echo "Group categories imported.\n";
}

/**
 * @param array $fluroDefinition
 * @return mixed
 */
function personGroupCategoryAlreadyImported(array $fluroDefinition): mixed
{
	// Check if this group was imported in the past. It may have since been deleted (we don't care) so we LEFT JOIN _person_group.
	$existing = $GLOBALS['db']->queryRow("SELECT externalid, person_group_category.id, name FROM extref LEFT JOIN person_group_category USING (id) WHERE table_name='person_group_category' AND externalid = ".$GLOBALS['db']->quote('definition:'.$fluroDefinition['definitionName'] ?? ''));
	if ($existing) echo "Group Category '{$fluroDefinition['title']}' already imported".
		($existing['name'] ? '' : ' (although since deleted)').
		", skipping\n";
	return $existing;
}


/**
 * Create group membership status options from Fluro team assignments.
 */
function createGroupMembershipStatusOptions(): void
{
	global $fluroData;
	echo "Creating group membership status options...\n";

	$teams = $fluroData->getContent(FluroDefinition::team);

	$titles = array();
	foreach ($teams as $team) {
		if (isset($team['assignments']) && is_array($team['assignments'])) {
			foreach ($team['assignments'] as $assignment) {
				$title = $assignment['title'] ?? '';
				if ($title) {
					$titles[$title] = true;
				}
			}
		}
	}

	$rank = 1;
	foreach (array_keys($titles) as $title) {
		$existing = $GLOBALS['db']->queryOne("SELECT id FROM person_group_membership_status WHERE label = ".$GLOBALS['db']->quote($title));
		if (!$existing) {
			$sql = "INSERT INTO person_group_membership_status (label, rank, is_default) VALUES ("
				.$GLOBALS['db']->quote($title).", $rank, 0)";
			$res = $GLOBALS['db']->query($sql);
			if (!$res) throw new RuntimeException("ERROR: Failed to create membership status '$title'\n");
			echo "Created membership status '$title'\n";
		}
		$rank++;
	}

	echo "Group membership status options created.\n";
}

/**
 * Import groups from Fluro teams.
 */
function importGroups(): void
{
	global $fluroData;
	echo "Importing groups...\n";

	$teams = $fluroData->getContent(FluroDefinition::team);

	$GLOBALS['system']->includeDBClass('person_group');

	foreach ($teams as $teamData) {
		importGroupFromTeamRecord($teamData);
	}

	echo "Groups imported.\n";
}

/**
 * Import a single group from a Fluro team record.
 * @param array $teamData The team record data from Fluro
 */
function importGroupFromTeamRecord(array $teamData): void
{
	$title = translateFluroTeamNameToJethroGroupName($teamData['title']);
	if (empty($title)) return;


	if (groupAlreadyImported($teamData['_id'])) return;

	$definition = $teamData['definition'] ?? '';
	$categoryId = getImportedGroupCategoryId($definition);
	$status = $teamData['status'] ?? '';

	$group = new Person_Group();
	$group->setValue('name', $title);
	if ($categoryId) {
		$group->setValue('categoryid', $categoryId);
	}
	$group->setValue('is_archived', $status === 'archived' ? 1 : 0);

	if (!$group->create()) {
		throw new RuntimeException("ERROR: Failed to create group '$title'\n");
	}

	createExtrefRow('_person_group', (int)$group->id, $teamData['_id']);
	echo "Created group '$title'\n";
}

/**
 * @param $id
 * @return mixed
 */
function groupAlreadyImported($id): mixed
{
	// Check if this group was imported in the past. It may have since been deleted (we don't care) so we LEFT JOIN _person_group.
	$existing = $GLOBALS['db']->queryRow("SELECT externalid, _person_group.id, _person_group.name FROM extref LEFT JOIN _person_group USING (id) WHERE table_name='_person_group' AND externalid = ".$GLOBALS['db']->quote($id));
	if ($existing) echo "Group '{$existing['name']}' already imported, skipping\n";
	return $existing;
}

/**
 * Import people from Fluro.
 * @throws Exception
 */
function importPeople(): void
{
	global $fluroData;
	echo "Importing people...\n";

	$contacts = $fluroData->getContent(FluroDefinition::contact);

	foreach ($contacts as $personData) {
		importPersonFromContactRecord($personData);
	}

	echo "People imported.\n";
}

/**
 * Import a single person from a Fluro contact record.
 * @param array $personData The person contact record data from Fluro
 * @throws Exception
 */
function importPersonFromContactRecord(array $personData): void
{
	$first = $personData['firstName'] ?? '';
	$last = hard_trim($personData['lastName']) ?? '<unset>';

	if (empty($first) || empty($last)) {
		echo "Skipping: missing name\n";
		return;
	}

	// Check if exists
	$existing = $GLOBALS['db']->queryOne("SELECT id FROM _person JOIN extref USING (id) WHERE table_name='_person' and externalid = ".$GLOBALS['db']->quote($personData['_id']));
	if ($existing) {
//		echo "Person '$first $last' already exists, skipping\n";
		return;
	}

	// Family ID - create individual family for people without families

	$famId = null;
	if ($personData['family']['_id'] ?? null !== null) {
		// Person has a family in Fluro - find existing imported family
		$familyIdRef = $personData['family']['_id'];
		$fam = $GLOBALS['db']->queryOne("SELECT id FROM family JOIN extref USING (id) WHERE table_name='family' and externalid = ".$GLOBALS['db']->quote($familyIdRef));
		if ($fam) $famId = $fam; else
			echo "Warning: Person '$first $last' {$personData["_id"]} claims to belong to family $familyIdRef, but no such
			 family exists. This is 'normal'. We will create a blank Family for this person.\n";
	}

	if (!$famId) {
		// Person doesn't have a family - create a stub family just for them.
		$famId = createStubFamilyForFamilylessPerson($last, $personData['status'], $personData['_id']);
	}

	$person = new Person();
	$person->setValue('first_name', $first);
	$person->setValue('last_name', $last);
	$person->setValue('gender', getGender($personData['gender'] ?? ''));
	$person->setValue('age_bracketid', getAgeBracketId(calculateAge($personData)));
	$person->setValue('familyid', $famId);
	$person->setValue('email', !empty($personData['emails']) ? $personData['emails'][0] : '');

	setPhoneNumbers($person, $personData);
	$person->setValue('creator', IMPORTED_PERSONS_CREATORID);
	// Set status to 'Contact' or 'Archived' initially. Later in setPeoplesCongregationsAndStatus() we
	$personJethroStatus = ($personData['status'] ?? '') === 'active' ? getContactId() : getArchivedPersonStatusId();
	$person->setValue('status', $personJethroStatus);

	// Fluro ID custom field
	$dobCF = getDateOfBirthCustomField();
	$fields = Person::getCustomFields();
	$fluroFieldId = null;
	foreach ($fields as $fid => $fdata) {
		if (strtolower(trim($fdata['name'])) == 'fluro id') {
			$fluroFieldId = $fid;
			break;
		}
	}
	if ($fluroFieldId) {
		$person->setCustomValue($fluroFieldId, $personData['_id']);
	}

	// DOB custom field
	$dob = parseDob($personData['dob'] ?? '');
	if ($dob) {
		$person->setCustomValue($dobCF, $dob);
	}

	if (!$person->create()) {
		throw new RuntimeException("ERROR: Failed to create person '$first $last'\n");
	}

	createExtrefRow('_person', (int)$person->id, $personData['_id']);
	echo "Created person '$first $last'\n";
}

/**
 * @throws Exception
 */
function createStubFamilyForFamilylessPerson(string $lastName, mixed $personStatus, mixed $personId)
{
	$fam = new Family();
	$fam->setValue('family_name', $lastName); // Use last name as family name
	$fam->setValue('status', getFamilyStatus($personStatus));
	$fam->setValue('creator', 1);

	if (!$fam->create()) {
		throw new RuntimeException("ERROR: Failed to create individual family for person '$lastName'\n");
	}

	createExtrefRow('family', (int)$fam->id, 'stubfamilyfor:'.$personId); // Use person ID as external ID for created family
	$famId = $fam->id;
	echo "Created individual family '$lastName'($famId) for person without family\n";
	return $famId;
}

/**
 * Import people custom field values from Fluro contactdetail.json
 */
function importCustomFieldValues(): void
{
	global $fluroData;
	echo "Importing people custom field values...\n";

	$contactDetails = $fluroData->getContent(FluroDefinition::contactdetail);

	foreach ($contactDetails as $contactDetail) {
		$detailDefinition = $contactDetail['definition'] ?? '';
		$personExternalId = $contactDetail['contact']['_id'];
		$personId = getPersonWithExternalId($personExternalId ?? '');
		if (!$personId) {
			echo "WARNING: No person found for externalid ".($contactDetail['contact']['_id'] ?? '')."\n";
			continue;
		}

		// Loop through data key-value pairs
		if (isset($contactDetail['data']) && is_array($contactDetail['data'])) {
			foreach ($contactDetail['data'] as $k => $v) {
				if (!$v) {
					// It is quite normal for particular fields ('wwccVerifiedBy', 'attachments' etc) to be empty/null.
//					echo "WARNING: Person $personExternalId $k custom field has no value";
					continue;
				}
				$externalid = $detailDefinition.':'.$k;
				$result = $GLOBALS['db']->queryRow("SELECT id, externalid FROM custom_field JOIN extref USING (id) WHERE table_name='custom_field' AND externalid = ".$GLOBALS['db']->quote($externalid));
				if (!$result) {
					if ($k != "realms")
						echo "WARNING: {$contactDetail['title']} contactdetail {$contactDetail['_id']} has data attribute '$k' that doesn't map to a known custom field. See https://app.fluro.io/list/contactdetail/$detailDefinition/{$contactDetail['_id']}/edit or  jq expression 'map(select(.definition==\"$detailDefinition\" and .contact._id==\"$personExternalId\"))[].data.$k'\n";
					continue;
				}
				$fieldId = $result['id'];
				$fieldExternalid = $result['externalid'];

				// Extract definitionName and fieldKey from the externalid format "definitionName:fieldKey"
				list($definitionName, $fieldKey) = explode(':', $fieldExternalid, 2) + [null, null];
				$fieldType = getFluroFieldType($definitionName, $fieldKey);

				// If we can't get type from Fluro, fall back to Jethro field type
				if (!$fieldType) {
					$fieldType = $GLOBALS['db']->queryOne("SELECT `type` FROM custom_field WHERE id = $fieldId");
				}

				// If still no type, skip
				if (!$fieldType) {
					echo "WARNING: Could not determine type for field $fieldId\n";
					continue;
				}

				// Check if value already exists
				$existing = $GLOBALS['db']->queryOne("SELECT id FROM custom_field_value WHERE fieldid = $fieldId AND personid = $personId");

				if ($fieldType == 'boolean') {
					$valueOptionId = $GLOBALS['db']->queryOne("SELECT id FROM custom_field_option WHERE fieldid = $fieldId AND `value` = ".$GLOBALS['db']->quote($v));
					if (!$valueOptionId) {
						echo "WARNING: No option found for field $fieldId value $v\n";
						continue;
					}
					if ($existing) {
						// Update
						$GLOBALS['db']->query("UPDATE custom_field_value SET value_optionid = $valueOptionId WHERE id = $existing");
					} else {
						// Insert
						$GLOBALS['db']->query("INSERT INTO custom_field_value (fieldid, personid, value_optionid) VALUES ($fieldId, $personId, $valueOptionId)");
					}
				} elseif ($fieldType == 'date') {
					if (is_array($v))
						echo "Array!";
					$valueDate = parseDob($v);
					if (!$valueDate) continue;
					if ($existing) {
						// Update
						$GLOBALS['db']->query("UPDATE custom_field_value SET value_date = ".$GLOBALS['db']->quote($valueDate)." WHERE id = $existing");
					} else {
						// Insert
						$GLOBALS['db']->query("INSERT INTO custom_field_value (fieldid, personid, value_date) VALUES ($fieldId, $personId, ".$GLOBALS['db']->quote($valueDate).")");
					}
				} elseif ($fieldType == 'reference') {
					$valueText = getPersonNames($v);
					if (empty($valueText)) {
						echo "WARNING: No referenced persons found for field $fieldId\n";
						continue;
					}
					if ($existing) {
						// Update
						$GLOBALS['db']->query("UPDATE custom_field_value SET value_text = ".$GLOBALS['db']->quote($valueText)." WHERE id = $existing");
					} else {
						// Insert
						$GLOBALS['db']->query("INSERT INTO custom_field_value (fieldid, personid, value_text) VALUES ($fieldId, $personId, ".$GLOBALS['db']->quote($valueText).")");
					}
				} elseif ($fieldType == 'string') {
					$valueText = is_array($v) ? implode(',', $v) : $v;
					if ($existing) {
						// Update
						$GLOBALS['db']->query("UPDATE custom_field_value SET value_text = ".$GLOBALS['db']->quote($valueText)." WHERE id = $existing");
					} else {
						// Insert
						$GLOBALS['db']->query("INSERT INTO custom_field_value (fieldid, personid, value_text) VALUES ($fieldId, $personId, ".$GLOBALS['db']->quote($valueText).")");
					}
				} else { // others
					echo "WARNING: Unsupported field type $fieldType for field $fieldId\n";
				}

				echo "Creating custom field $externalid $fieldId for person $personExternalId, value '".($valueText ?? $valueDate ?? $valueOptionId ?? 'null')."'\n";
			}
		}
	}

	echo "People custom fields imported.\n";
}

/**
 * Update family names for imported families based on member last names.
 */
function updateImportedFamilyNamesFromMembers(): void
{
	echo "Updating imported family names based on member last names...\n";

	$families = $GLOBALS['db']->queryAll("SELECT id, family_name FROM family JOIN extref USING (id) WHERE table_name='family'", null, null, true);
	foreach ($families as $familyId => $fname) {
//		$fname = $fam['family_name'];
		if (!is_numeric($fname) || intval($fname) != $fname) {
			continue; // Not an integer-like
		}

		$distinctCount = $GLOBALS['db']->queryOne("SELECT COUNT(DISTINCT p.last_name) FROM _person p WHERE p.familyid = ".(int)$familyId);
		if ($distinctCount == 1) {
			$uniqueLastName = $GLOBALS['db']->queryOne("SELECT DISTINCT p.last_name FROM _person p WHERE p.familyid = ".(int)$familyId);
			$res = $GLOBALS['db']->query("UPDATE family SET family_name = ".$GLOBALS['db']->quote($uniqueLastName)." WHERE id = ".(int)$familyId);
			if ($res) {
				echo "Updated family $familyId name to '$uniqueLastName'\n";
			} else {
				echo "Failed to update family $familyId\n";
			}
		}
	}

	echo "Family names updated.\n";
}

/**
 * Get the group id for a congregation.
 * @param int $congregationId
 * @return int Group ID
 * @throws Exception
 */
function getCongregationGroup(int $congregationId): int
{
	global $fluroData;
	$externalId = $GLOBALS['db']->queryOne("SELECT externalid FROM congregation JOIN extref USING (id) WHERE table_name='congregation' and id = $congregationId");
	if (!$externalId) {
		throw new RuntimeException("ERROR: No externalid for congregation $congregationId\n");
	}

	$tracks = $fluroData->getContent(FluroDefinition::eventtrack);

	$congregationEventTrack = null;
	foreach ($tracks as $track) {
		if ($track['_id'] === $externalId) {
			$congregationEventTrack = $track;
			break;
		}
	}
	if (!$congregationEventTrack) {
		throw new RuntimeException("ERROR: No event track found for externalid $externalId\n");
	}

	$defaultExpectedTeams = $congregationEventTrack['defaultExpectTeams'] ?? [];
	if (empty($defaultExpectedTeams)) {
		throw new RuntimeException("ERROR: No defaultExpectTeams for congregation $congregationId event track $externalId\n");
	}

	foreach ($defaultExpectedTeams as $team) {
		if (($team['_type'] ?? '') === 'team') {
			$groupExternalId = $team['_id'];
			$groupId = $GLOBALS['db']->queryOne("SELECT id FROM _person_group JOIN extref USING (id) WHERE table_name='_person_group' and externalid = ".$GLOBALS['db']->quote($groupExternalId));
			if (!$groupId) {
				throw new RuntimeException("ERROR: No group found for externalid $groupExternalId\n");
			}
			return $groupId;
		}
	}

	throw new RuntimeException("ERROR: No team found in defaultExpectTeams\n");
}

/**
 * Populate congregation for people by iterating through congregations,
 * calling getCongregationGroup() for each, then iterating through
 * persons in those groups and setting congregation and status.
 *
 * Note that if a person is a member of more than one congregation group, they are assigned a congregation essentially at random (the last one wins). There's not much we can do about this.
 *
 * This function can only be called after populateGroups().)
 */
function setPeoplesCongregationsAndStatus(): void
{
	echo "Setting people's congregations and status...\n";

	// Get all imported congregations
	$congregations = $GLOBALS['db']->queryAll("SELECT id FROM congregation JOIN extref USING (id) WHERE table_name='congregation'", null, null, false);

	foreach ($congregations as $congregation) {
		$congregationId = $congregation['id'];

		try {
			$groupId = getCongregationGroup($congregationId);
		} catch (Exception $e) {
			echo "Warning: Could not get congregation group for congregation $congregationId: ".$e->getMessage()."\n";
			continue;
		}

		// Combine SELECT personid with UPDATE _person in a single query
		$result = $GLOBALS['db']->query("UPDATE _person SET congregationid = $congregationId, status = 1 WHERE id IN (SELECT personid FROM person_group_membership WHERE groupid = $groupId)");
		if (!$result) {
			echo "Warning: Failed to update congregation and status for group $groupId\n";
		}
	}
	// Some people aren't in a congregation group right now

	echo "Person congregations and status populated.\n";
}

/**
 * Resolve the Jethro person group IDs for a Fluro event track.
 * @param string $eventTrackId
 * @return int[]
 * @throws Exception
 */
function getGroupsForEventTrack(string $eventTrackId): array
{
	global $fluroData;
	static $eventTracks = null;

	if ($eventTracks === null) {
		$eventTracks = $fluroData->getContent(FluroDefinition::eventtrack);
	}

	foreach ($eventTracks as $track) {
		if (($track['_id'] ?? '') === $eventTrackId) {
			$defaultTeams = $track['defaultExpectTeams'] ?? [];
			$teamEntries = array_filter($defaultTeams, fn($node) => ($node['_type'] ?? '') === 'team');
			if (empty($teamEntries)) {
				throw new RuntimeException("ERROR: Event track $eventTrackId has no default teams");
			}

			/** @var int[] $groupIds
			 */
			$groupIds = [];
			foreach ($teamEntries as $teamEntry) {
				$teamId = $teamEntry['_id'] ?? '';
				if (!$teamId) {
					throw new RuntimeException("ERROR: Event track $eventTrackId has a team entry missing _id");
				}

				$extrefRow = $GLOBALS['db']->queryRow(
					"SELECT externalid, _person_group.id FROM extref LEFT JOIN _person_group USING (id) WHERE table_name='_person_group' AND externalid = ".$GLOBALS['db']->quote($teamId)
				);
				if (!$extrefRow) {
					throw new RuntimeException("ERROR: No _person_group was ever imported for team $teamId for eventtrack $eventTrackId");
				}
				if (!$extrefRow['id']) {
					echo "It appears the group for team $teamId was manually deleted after import. Skipping.\n";
					continue;
				}
				$groupIds[] = (int)$extrefRow['id'];
			}

			return $groupIds;
		}
	}

	throw new RuntimeException("ERROR: Event track $eventTrackId not found");
}

/**
 * Import songs from Fluro as service components.
 * @throws Exception
 */
function importSongs(): void
{
	global $fluroData;

	echo "Importing songs...\n";

	$songs = $fluroData->getContent(FluroDefinition::song);

	foreach ($songs as $song) {
		if ($song['status'] !== 'active') {
			continue;
		}

		// Check if exists
		$songExtRef = $song['_id'];
		$rec = $GLOBALS['db']->queryAll("SELECT externalid, service_component.id FROM extref LEFT JOIN service_component USING (id) WHERE table_name='service_component' and externalid = ".$GLOBALS['db']->quote($songExtRef));
		if ($rec) {
			$existingSongId = $rec[0]['id'];
			if ($existingSongId)
				echo "Song '{$song['title']}' was already imported as $existingSongId, skipping\n";
			else
				echo "Song '{$song['title']}' was already imported, and subsequently deleted. Skipping\n";
			continue;
		}

		// Create new service component
		$component = new Service_Component();
		$component->setValue('title', $song['title']);
		$component->setValue('categoryid', 1); // Songs category

		// CCLI number
		$ccli = $song['data']['ccli'] ?? $song['data']['songselect']['SongNumber'] ?? null;
		if ($ccli) {
			$component->setValue('ccli_number', (int)$ccli);
		}

		// Personnel (writers)
		if (!empty($song['data']['writers']) && is_array($song['data']['writers'])) {
			$component->setValue('personnel', implode(', ', $song['data']['writers']));
		}

		// Credits (artist)
		if (!empty($song['data']['artist'])) {
			$component->setValue('credits', $song['data']['artist']);
		}

		// Comments (key, bpm, themes)
		$comments = [];
		if (!empty($song['data']['key'])) {
			$comments[] = 'Key: '.$song['data']['key'];
		}
		if (!empty($song['data']['bpm'])) {
			$comments[] = 'BPM: '.$song['data']['bpm'];
		}
		if (!empty($song['data']['themes']) && is_array($song['data']['themes'])) {
			$comments[] = 'Themes: '.implode(', ', $song['data']['themes']);
		}
		$component->setValue('comments', implode('; ', $comments));

		// Content HTML (lyrics)
		if (!empty($song['data']['lyrics']) && is_array($song['data']['lyrics'])) {
			$content = '';
			foreach ($song['data']['lyrics'] as $lyricPart) {
				$title = htmlspecialchars($lyricPart['title'] ?? '');
				$words = $lyricPart['words'] ?? '';
				// Handle both string and array formats for words
				if (is_array($words)) {
					$words = implode("\n", $words);
				}
				$words = nl2br(htmlspecialchars($words));
				if ($title) {
					$content .= "<h4>$title</h4>\n";
				}
				$content .= "<p>$words</p>\n";
			}
			$component->setValue('content_html', trim($content));
		}

		// Default required fields
		$component->setValue('length_mins', 3); // Default for songs category
		$component->setValue('show_in_handout', 'full');
		$component->setValue('show_on_slide', 1); // Default is Yes for songs category

		// Associate with all congregations (so they appear in the component library)
		// Get all congregation IDs
		$congregationIds = $GLOBALS['db']->queryCol("SELECT id FROM congregation");
		$component->values['congregationids'] = $congregationIds;

		if (!$component->create()) {
			throw new RuntimeException("ERROR: Failed to create song service component '{$song['title']}'\n");
		}

		createExtrefRow('service_component', (int)$component->id, $songExtRef);

		echo "Created song '{$song['title']}'\n";
	}

	echo "Songs imported.\n";
}

function getEventTracks(): array
{
	global $fluroData;
	$events = $fluroData->getContent(FluroDefinition::eventtrack);
	return array_map(function ($event) {
		return $event['_id'] ?? '';
	}, $events);
}

/**
 * Import attendance records from Fluro event guest lists.
 * @throws Exception
 */
function importAttendances(): void
{
	global $fluroData;
	echo "Importing Fluro attendance guest lists...\n";

//	$GLOBALS['db']->query("DELETE FROM person_group_headcount where date<'2025-11-30'");
//	$GLOBALS['db']->query("DELETE FROM attendance_record where date<'2025-11-30'");


	$realEventTracks = getEventTracks();
	$events = $fluroData->getEventsWithAttendees();
	foreach ($events as $event) {
		$eventId = $event['_id'] ?? '';
		$trackId = $event['track']['_id'] ?? '';
		/** @var int[] $groupIds */
		$groupIds = null;
		if ($trackId) {
			// Repeating events will be part of a 'track', and the track's 'defaultExpectTeams' is the closest Fluro comes to a "group whom people attend", that we record attendances against.
			if (!in_array($trackId, $realEventTracks)) {
				echo "Skipping event $eventId, which refers to non-existent event track $trackId\n";
				continue;
			}

			$groupIds = getGroupsForEventTrack($trackId);
			echo "Got groups ".implode(',', $groupIds)." for event track $trackId\n";
			if (empty($groupIds)) {
				echo "WARNING: We have attendances for track $trackId which we can't import, because the track or the track's associated group was deleted in Fluro\n";
				continue;
			}
		} else {
			// One-off events not part of a 'track' still need to be recorded against a group, so we create one on the fly
			$groupIds[] = createGroupImpliedByTracklessEvent($event);
		}

		$eventDate = $event['startDate'] ?? '';
		if (!$eventDate) {
			throw new RuntimeException("Event $eventId missing startDate");
		}

//			try {
		$localDate = formatYMD($eventDate);
//			} catch (Exception $e) {
//				throw new RuntimeException("Event $eventId has invalid startDate '$eventDate'");
//			}

		// On the Fluro event 'Reporting & Metrics' tab, it shows headcount if recorded, stats 'checkin' otherwise, so we use one or the other
		if (array_key_exists('headcount', $event) && array_key_exists('average', $event['headcount']) && (int)$event['headcount']['average'] != 0) {
			$headcount = (int)$event['headcount']['average'];
			recordHeadcount($groupIds, $localDate, $headcount);
		} elseif
		(isset($event['stats']['checkin'])) {
			$headcount = (int)$event['stats']['checkin'];
			recordHeadcount($groupIds, $localDate, $headcount);
		}
		$attendees = $event['attendees'] ?? [];
		if (!is_array($attendees) || empty($attendees)) {
			continue;
		}

		foreach ($attendees as $externalId) {
			if (!$externalId) {
				continue;
			}

			$personId = getPersonWithExternalId($externalId);
			if (!$personId) {
				echo "Warning: No person found for externalid $externalId on event $eventId. Perhaps this person is in an excluded realm.\n";
				continue;
			}

			$hasMembership = false;
			foreach ($groupIds as $groupId) {
				// Prefer recording attendance only for groups where membership is established.
				if (!isPersonInGroup($personId, $groupId)) {
					continue;
				}

				insertAttendanceRecord($personId, $groupId, $localDate);
				$hasMembership = true;
			}

			if (!$hasMembership) {
				// When no membership exists, still write an attendance row for every relevant group.
				foreach ($groupIds as $groupId) {
					echo "WARNING: Person $personId attended event $eventId, but is not a member of any of the associated groups. Recording attendance in group $groupId anyway\n";
					insertAttendanceRecord($personId, $groupId, $localDate);
				}
			}
		}
	}

	echo "Attendance records imported.\n";
}

/**
 * Format a UTC timestamp as YYYY-mm-dd in the local timezone.
 * @param $date
 * @return string
 * @throws DateInvalidTimeZoneException
 * @throws DateMalformedStringException
 */
function formatYMD($date): string
{
	$dt = new DateTime($date, new DateTimeZone('UTC'));
	$dt->setTimezone(new DateTimeZone(date_default_timezone_get()));
	return $dt->format('Y-m-d');
}

/**
 * For one-off events not part of a 'track', create a dedicated group populated with attendees, and record the attendances.
 * @throws Exception
 */
function createGroupImpliedByTracklessEvent(mixed $event): int
{
	$title = $event['title'];
	$status = $event['status'] ?? '';
	$virtualExternalIdForCreatedGroup = 'impliedbyevent:'.$event['title']; // We don't use id here because multi-day real events like "Winter Basecamp 2023", will have a Fluro 'event' for each day. We don't want a group per day.

	$existing = $GLOBALS['db']->queryRow("SELECT externalid, _person_group.id FROM extref LEFT JOIN _person_group USING (id) WHERE table_name='_person_group' AND externalid = ".$GLOBALS['db']->quote($virtualExternalIdForCreatedGroup));
	if ($existing) {
		if ($existing['id']) {
			echo "Group '$title' already exists, skipping\n";
			return (int)$existing['id'];
		} else {
			throw new RuntimeException("Group for event $title was manually deleted (dangling extref with externalid $virtualExternalIdForCreatedGroup)");
		}
	}

	$group = new Person_Group();
	$group->setValue('name', $event['title']);
	$group->setValue('categoryid', getOneoffEventsPersonGroupCategory());
	$group->setValue('is_archived', $status === 'archived' ? 1 : 0);

	if (!$group->create()) {
		throw new RuntimeException("ERROR: Failed to create group '$title'\n");
	}

	createExtrefRow('_person_group', (int)$group->id, $virtualExternalIdForCreatedGroup);
	echo "Created group '$title' to hold attendees of one-off event {$event['title']}\n";

	foreach ($event['attendees'] as $attendeeExternalId) {
		$personId = getPersonWithExternalId($attendeeExternalId);
		if (!$personId) {
			echo "Warning: event '$title' was attended by not-imported person with externalid $attendeeExternalId. Ignoring";
			continue;
		}
		addPersonToGroup((int)$group->id, $personId, 1, $event['startDate']);
	}
	return (int)$group->id;
}

/**
 * Update _person_group.attendance_recording_days from latest attendance record dates.
 * @throws Exception
 */
function setGroupAttendanceDaysOfWeek(): void
{
	echo "Setting group attendance recording days...\n";

	// This SQL generates a 'day of week' bitmask over 7 days (since last attendance) for each attended group.
	// For event groups ("Winter Basecamp 2023") this lets us view attendance over any day.
	$sql = "WITH recent_dates AS (
    SELECT groupid, MAX(`date`) AS max_date
    FROM attendance_record
    GROUP BY groupid
),
filtered_attendance AS (
    SELECT ar.groupid, ar.date
    FROM attendance_record ar
    JOIN recent_dates rd ON ar.groupid = rd.groupid
    WHERE ar.date >= DATE_SUB(rd.max_date, INTERVAL 6 DAY)
)
SELECT
    groupid,
    MAX(date) AS max_date,
    BIT_OR(1 << (DAYOFWEEK(date) - 1)) AS dow_bitmask
FROM filtered_attendance
GROUP BY groupid;
";

	$rows = $GLOBALS['db']->queryAll($sql, null, null, false);
	foreach ($rows as $row) {
		$groupId = $row['groupid'] ?? 0;
		$dowMask = $row['dow_bitmask'] ?? 0;
		if ($groupId <= 0 || $dowMask <= 0) {
			continue;
		}

		$res = $GLOBALS['db']->query("UPDATE _person_group SET attendance_recording_days = $dowMask WHERE id = $groupId");
		if (!$res) {
			throw new RuntimeException("ERROR: Failed to set attendance recording days for group $groupId");
		}
	}

	echo "Group attendance recording days updated.\n";
}

/**
 * Check if the given person already belongs to the given group.
 * @param int $personId
 * @param int $groupId
 * @return bool
 */
function isPersonInGroup(int $personId, int $groupId): bool
{
	$count = $GLOBALS['db']->queryOne("SELECT COUNT(*) FROM person_group_membership WHERE personid = ".$personId." AND groupid = ".$groupId);
	return (int)$count > 0;
}

/** Insert attendance records with consistent present/checkin defaults.
 * @throws Exception
 */
function insertAttendanceRecord(int $personId, int $groupId, string $date): void
{
	$sql = "INSERT INTO attendance_record (personid, groupid, `date`, present, checkinid) VALUES ("
		.$personId.", "
		.$groupId.", "
		.$GLOBALS['db']->quote($date).", 1, NULL)"
		." ON DUPLICATE KEY UPDATE present = 1";

	$res = $GLOBALS['db']->query($sql);
	if (!$res) {
		throw new RuntimeException("ERROR: Failed to insert attendance record for person $personId on $date");
	}
}

/** Persist a headcount for every relevant group; helpers echo status.
 * @throws Exception
 */
function recordHeadcount(array $groupIds, string $date, int $count): void
{
	if (empty($groupIds)) {
		return;
	}

	echo "Recording headcount $count for group(s) ".implode(',', $groupIds)." on $date\n";
	foreach ($groupIds as $groupId) {
		$hcSql = "REPLACE INTO person_group_headcount (date, person_groupid, number) VALUES ("
			.$GLOBALS['db']->quote($date).", "
			.(int)$groupId.", "
			.$count.")";
		if (!$GLOBALS['db']->query($hcSql)) {
			throw new RuntimeException("ERROR: Failed to save headcount for group $groupId on $date");
		}
	}
}

/**
 * Add person to group with specified membership status.
 * @param int $groupId
 * @param int $personJethroId
 * @param int $membershipStatusId
 * @param null $createdDate
 */
function addPersonToGroup(int $groupId, int $personJethroId, int $membershipStatusId = 1, $createdDate = null): void
{
	try {
		$sqlDate = $createdDate ? $GLOBALS['db']->quote(formatYMD($createdDate)) : 'now()';
	} catch (DateInvalidTimeZoneException|DateMalformedStringException) {
		$sqlDate = 'now()';
	}
	$sql = 'INSERT IGNORE INTO person_group_membership (groupid, personid, membership_status, created) VALUES ('
		.$groupId.', '
		.$personJethroId.', '
		.$membershipStatusId.', '
		.$sqlDate.')';
//	echo "SQL: $sql\n";
	if ($GLOBALS['db']->query($sql)) {
		//		echo "Added person $personJethroId to group $groupId with status $membershipStatusId\n";
	} else {
		echo "Failed to add person $personJethroId to group $groupId\n";
	}
}

/**
 * Get person ID by external ID.
 * @param string $externalId
 * @return int|false Person ID or false
 */
function getPersonWithExternalId(string $externalId): int|false
{
	return $GLOBALS['db']->queryOne("SELECT id FROM _person JOIN extref USING (id) WHERE table_name='_person' AND externalid = ".$GLOBALS['db']->quote($externalId));
}

/**
 * Get person names from an array of external IDs.
 * @param array|string $externalIds Array of external ID strings or single string
 * @return string Comma-separated list of person names
 */
function getPersonNames(array|string $externalIds): string
{
	// If it's not an array, make it one
	if (!is_array($externalIds)) {
		$externalIds = array($externalIds);
	}

	$names = array();
	foreach ($externalIds as $externalId) {
		$personId = getPersonWithExternalId($externalId);
		if ($personId) {
			$name = $GLOBALS['db']->queryOne("SELECT CONCAT(first_name, ' ', last_name) FROM _person WHERE id = ".$personId);
			if ($name) {
				$names[] = $name;
			}
		}
	}
	return implode(', ', $names);
}

/**
 * Populate groups with members from Fluro teams.
 * @throws Exception
 */
function populateGroups(): void
{
	global $fluroData;
	echo "Populating groups with members...\n";

	$teams = $fluroData->getContent(FluroDefinition::team);

	foreach ($teams as $team) {
		$title = translateFluroTeamNameToJethroGroupName($team['title']);

		$res = $GLOBALS['db']->queryRow("SELECT externalid, _person_group.id FROM extref LEFT JOIN _person_group USING (id) WHERE table_name='_person_group' and externalid = ".$GLOBALS['db']->quote($team['_id']));
		if (!$res) {
			throw new RuntimeException("ERROR: No group found for team ".$team['_id']."\n");
		}
		echo "Populating group '$title'\n";
		$groupId = $res['id'];
		if (!$groupId) {
			echo "Team '$title' was previously imported but no longer exists - probably locally deleted. Not populating";
			continue;
		}

		// Add members with roles from assignments
		if (isset($team['assignments']) && is_array($team['assignments'])) {
			foreach ($team['assignments'] as $assignment) {
				$groupMemberStatus = $assignment['title'] ?? '';
				if (empty($groupMemberStatus)) continue;

				$groupRole = $GLOBALS['db']->queryOne("SELECT id FROM person_group_membership_status WHERE label = ".$GLOBALS['db']->quote($groupMemberStatus));
				if (!$groupRole) {
					throw new RuntimeException("ERROR: No membership status found for label '$groupMemberStatus'\n");
				}

				if (isset($assignment['contacts']) && is_array($assignment['contacts'])) {
					foreach ($assignment['contacts'] as $contact) {
						$groupMemberWithRoleExternalId = $contact['_id'];
						$groupMemberWithRoleId = getPersonWithExternalId($groupMemberWithRoleExternalId);
						if (!$groupMemberWithRoleId) {
							echo "WARNING: Imported group '$title' references a contact with externalid $groupMemberWithRoleExternalId which we haven't previously imported. This is normal if the person is in an excluded realm.\n";
						} else {
							addPersonToGroup($groupId, $groupMemberWithRoleId, $groupRole);
						}
					}
				}
			}
		}

		if (isset($team['provisionalMembers']) && is_array($team['provisionalMembers'])) {
			foreach ($team['provisionalMembers'] as $member) {
				$personExternalId = $member['_id'];
				$personJethroId = getPersonWithExternalId($personExternalId);
				if (!$personJethroId) {
					echo "WARNING: Imported group references a contact with externalid $personExternalId in team {$team['_id']}. This is normal if the person is in an excluded realm\n";
					continue;
				}

				addPersonToGroup($groupId, $personJethroId);
			}
		}
	}
	echo "Groups populated.\n";
}


/**
 * If there are any Contacts that shouldn't be Contacts because, now that we've imported attendances, it is clear they did attend a congregation group, set their congregation and change their status from Contact to Core.
 * @throws Exception
 */
function assignContactsToCongregationsTheyAttend()
{
	echo "Assigning attendance-based congregations to contact records...\n";

	$sql = <<<'SQL'
SELECT DISTINCT p.id AS personid, cg.congregationid AS congregationid
FROM attendance_record ar
JOIN _person p ON ar.personid = p.id
JOIN person_status ps ON ps.id = p.status
JOIN _person_group pg ON pg.id = ar.groupid
JOIN congregation_group cg USING (groupid)
WHERE ar.groupid != 0 AND ps.label = 'Contact'
SQL;

	$rows = $GLOBALS['db']->queryAll($sql, null, null, false);

	foreach ($rows as $row) {
		$personId = $row['personid'] ?? 0;
		$congregationId = $row['congregationid'] ?? 0;
		if ($personId <= 0 || $congregationId <= 0) {
			continue;
		}

		$res = $GLOBALS['db']->query("UPDATE _person SET congregationid = $congregationId, status = ".IMPORTED_PERSONS_STATUS." WHERE id = $personId");
		if (!$res) {
			throw new RuntimeException("ERROR: Failed to assign congregation $congregationId to person $personId");
		}
	}
}


/**
 * Some people aren't in a group now, but attended that group's events. Add them to the group with group status 'Archived'
 */
function assignGroupMembershipsToHistoricalMembersWhoAttended(): void
{
	global $fluroData;
	echo "Assigning historical attendees to their groups...\n";

	$tracks = $fluroData->getEventTrackAttendees();
	foreach ($tracks as $track) {
		$teamExternalId = $track['trackteam'] ?? '';
		if (!$teamExternalId) {
			echo "Warning: event track entry missing trackteam reference\n";
			continue;
		}

		$groupId = $GLOBALS['db']->queryOne("SELECT id FROM extref WHERE table_name='_person_group' AND externalid = ".$GLOBALS['db']->quote($teamExternalId));
		if (!$groupId) {
			echo "Warning: no imported person_group found for trackteam $teamExternalId\n";
			continue;
		}

		foreach ($track['attendees'] ?? [] as $attendeeExternalId) {
			if (!$attendeeExternalId) {
				continue;
			}

			$personId = getPersonWithExternalId($attendeeExternalId);
			if (!$personId) {
				echo "Warning: attendee $attendeeExternalId has not been imported, skipping membership add\n";
				continue;
			}

			if (isPersonInGroup($personId, $groupId)) {
				continue;
			}

			echo "Person $personId ($attendeeExternalId) is IMPLIED to be member of track {$track['trackslug']}' group $groupId ($teamExternalId) by attendances\n";
			addPersonToGroup($groupId, $personId, getArchivedGroupMembershipStatus());
		}
	}
}

function getArchivedGroupMembershipStatus(): int
{
	global $id;
	if (!$id) {
		$statusId = $GLOBALS['db']->queryOne("SELECT id FROM person_group_membership_status LEFT JOIN extref USING (id) WHERE label=".$GLOBALS['db']->quote(ARCHIVED_GROUP_MEMBERSHIP_STATUS));
		if ($statusId) {
			$id = $statusId;

		} else $id = createArchivedGroupMembershipStatus();
	}
	return $id;
}

function createArchivedGroupMembershipStatus(): int
{
	$sql = "INSERT INTO person_group_membership_status (`label`, `rank`) SELECT ".$GLOBALS['db']->quote(ARCHIVED_GROUP_MEMBERSHIP_STATUS).", COALESCE(MAX(`rank`), 0) + 1 FROM person_group_membership_status; ";
	$res = $GLOBALS['db']->query($sql); // Ignore errors if duplicate
	if (!$res) throw new RuntimeException("ERROR: Failed to create ".ARCHIVED_GROUP_MEMBERSHIP_STATUS." membership status");
	$id = (int)$GLOBALS['db']->lastInsertId();
	createExtrefRow('person_group_membership_status', $id, 'hardcoded:archived_group_membership_status');
	return (int)$id;
}

/** @var JethroDB $db */
$db = $GLOBALS['db'];

setErrorHander();
function preconditions()
{
//	ONEOFF_EVENTS_PERSON_GROUP_CATEGORY
}

preconditions();
createExtrefTable();
importGroupCategories();
createCustomFields(); // Must be before importing people
importGroups();
importCongregations();
importFamilies();
importPeople();
importCustomFieldValues();
updateImportedFamilyNamesFromMembers();
createGroupMembershipStatusOptions();
populateGroups();
setPeoplesCongregationsAndStatus();
importSongs();
importAttendances();

assignGroupMembershipsToHistoricalMembersWhoAttended();
//assignContactsToCongregationsTheyAttend();
setGroupAttendanceDaysOfWeek();
echo "Import completed successfully!\n";
